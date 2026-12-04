<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device\Loan;

use FirefightingEquipment\Device\Device;
use FirefightingEquipment\Device\DeviceRuleViolationException;
use FirefightingEquipment\Device\InvalidDeviceValueException;
use FirefightingEquipment\Tenant\Tenant;

/**
 * Verleih (Phase 2, P2.5, fe_device_loans): Ansprechpartner, „Rückgabe bis“ und Kommentar zur Buchung auf
 * einen Standort mit der Aufgabe „Ausgeliehen an“. Offen ist ein Verleih, solange returned_at fehlt, die
 * Ausrüstung nicht ausgesondert ist und noch am Standort des Leihnehmers steht (hat jemand sie von Hand
 * woandershin gebucht, gilt der Verleih nicht mehr; ein neuer Verleih schließt ihn).
 */
final readonly class LoanRepository
{
    /** Bedingung „offen“ für Abfragen mit den Aliasen l (Verleih) und d (Gerät). */
    private const string OPEN = "l.returned_at IS NULL AND d.status <> 'retired' AND d.location_id = l.borrower_location_id";

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Der Standort des Leihnehmers: aktiv, Ebene 1, Aufgabe „Ausgeliehen an“; `away` = Standort für den Verleih
     * außer Haus (dort ist ein Grund Pflicht).
     *
     * @return array{id: int, name: string, away: bool}
     *
     * @throws InvalidDeviceValueException unbekannt, fremd oder ohne die Aufgabe
     */
    public function borrower(Tenant $tenant, int $locationId): array
    {
        $stmt = $this->pdo->prepare("SELECT id, name, is_away FROM fe_locations WHERE id = ? AND tenant_id = ? AND task = 'borrower' AND active = 1");
        $stmt->execute([$locationId, $tenant->id]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new InvalidDeviceValueException('Der Leihnehmer wurde nicht gefunden. Verliehen wird nur an Standorte mit der Aufgabe „Ausgeliehen an“.');
        }

        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'away' => (int) $row['is_away'] === 1];
    }

    /**
     * Der Standort für den Verleih außer Haus (aktiv, Aufgabe „Ausgeliehen an“, Kennzeichen is_away) oder null.
     *
     * @return array{id: int, name: string}|null
     */
    public function awayLocation(Tenant $tenant): ?array
    {
        $stmt = $this->pdo->prepare("SELECT id, name FROM fe_locations WHERE tenant_id = ? AND task = 'borrower' AND is_away = 1 AND active = 1");
        $stmt->execute([$tenant->id]);
        $row = $stmt->fetch();

        return is_array($row) ? ['id' => (int) $row['id'], 'name' => (string) $row['name']] : null;
    }

    /**
     * Arbeit für DeviceStateChange::$inTransaction: schließt einen veralteten offenen Verleih der
     * Ausrüstung und legt den neuen an (in der Transaktion der Buchung).
     *
     * @throws DeviceRuleViolationException die Ausrüstung ist schon verliehen
     */
    public function lending(Tenant $tenant, int $userId, int $borrowerLocationId, ?string $contact, ?string $dueBackOn, ?string $comment, ?string $reason = null): \Closure
    {
        return function (Device $current) use ($tenant, $userId, $borrowerLocationId, $contact, $dueBackOn, $comment, $reason): void {
            $stmt = $this->pdo->prepare(
                'SELECT l.id, l.borrower_location_id, b.name FROM fe_device_loans l JOIN fe_locations b ON b.id = l.borrower_location_id AND b.tenant_id = l.tenant_id'
                . ' WHERE l.tenant_id = ? AND l.device_id = ? AND l.returned_at IS NULL FOR UPDATE',
            );
            $stmt->execute([$tenant->id, $current->id]);
            $open = $stmt->fetch();
            if (is_array($open)) {
                if ((int) $open['borrower_location_id'] === $current->locationId) {
                    throw DeviceRuleViolationException::because(sprintf('%s ist schon verliehen (an „%s“).', $current->identifier->value, (string) $open['name']));
                }
                $this->pdo->prepare('UPDATE fe_device_loans SET returned_at = UTC_TIMESTAMP() WHERE id = ?')->execute([(int) $open['id']]);
            }
            $this->pdo->prepare(
                'INSERT INTO fe_device_loans (tenant_id, device_id, borrower_location_id, contact, due_back_on, comment, reason, lent_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            )->execute([$tenant->id, $current->id, $borrowerLocationId, $contact, $dueBackOn, $comment, $reason, $userId]);
        };
    }

    /**
     * Leihnehmer eines Ziel-Standorts (01.12.2026, „Variante A“, Hattingen): der Standort selbst, wenn er die Aufgabe
     * „Ausgeliehen an“ hat, oder ein Fach eines solchen Standorts; sonst null. Aktiv muss er nicht sein (das prüft
     * die Buchung).
     */
    public function isBorrowerTarget(Tenant $tenant, int $locationId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM fe_locations l LEFT JOIN fe_locations p ON p.id = l.parent_id AND p.tenant_id = l.tenant_id'
            . " WHERE l.id = ? AND l.tenant_id = ? AND (l.task = 'borrower' OR p.task = 'borrower')",
        );
        $stmt->execute([$locationId, $tenant->id]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Verleih zu einer gewöhnlichen Buchung auf einen Leihnehmer (01.12.2026, Variante A): in der Transaktion der
     * Buchung; Ansprechpartner, „Rückgabe bis“ und Kommentar bleiben leer. Ein anderer offener Verleih der
     * Ausrüstung wird geschlossen (sie hat ihren Leihnehmer verlassen).
     */
    public function lendByBooking(Tenant $tenant, int $deviceId, int $locationId, int $userId): void
    {
        $this->pdo->prepare('UPDATE fe_device_loans SET returned_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND device_id = ? AND returned_at IS NULL')
            ->execute([$tenant->id, $deviceId]);
        $this->pdo->prepare('INSERT INTO fe_device_loans (tenant_id, device_id, borrower_location_id, lent_by) VALUES (?, ?, ?, ?)')
            ->execute([$tenant->id, $deviceId, $locationId, $userId]);
    }

    /**
     * Arbeit für DeviceRepository::returnLoaned (Rückgabe, P2.6): der offene Verleih der Ausrüstung muss
     * existieren und sie muss noch beim Leihnehmer stehen; er wird in derselben Transaktion geschlossen.
     *
     * @throws DeviceRuleViolationException die Ausrüstung ist nicht verliehen
     */
    public function returning(Tenant $tenant): \Closure
    {
        return function (Device $current) use ($tenant): void {
            $stmt = $this->pdo->prepare('SELECT id, borrower_location_id FROM fe_device_loans WHERE tenant_id = ? AND device_id = ? AND returned_at IS NULL FOR UPDATE');
            $stmt->execute([$tenant->id, $current->id]);
            $open = $stmt->fetch();
            if (!is_array($open) || (int) $open['borrower_location_id'] !== $current->locationId) {
                throw DeviceRuleViolationException::because(sprintf('%s ist nicht verliehen.', $current->identifier->value));
            }
            $this->pdo->prepare('UPDATE fe_device_loans SET returned_at = UTC_TIMESTAMP() WHERE id = ?')->execute([(int) $open['id']]);
        };
    }

    /**
     * Die verliehene Ausrüstung zu einem Code (Nummer ohne Groß-/Kleinschreibung oder Scan-Code genau) –
     * nur Nummer und Typ, mehr verrät die Rückgabe ohne Anmeldung nicht.
     *
     * @return array{id: int, identifier: string, device_type: string}|null
     */
    public function findLoaned(Tenant $tenant, string $code): ?array
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > 200 || !mb_check_encoding($code, 'UTF-8')) {
            return null;
        }
        $identifier = trim((string) preg_replace('/\s+/u', ' ', $code));
        $stmt = $this->pdo->prepare(
            'SELECT d.id, d.identifier, t.name AS type_name FROM fe_device_loans l'
            . ' JOIN fe_devices d ON d.id = l.device_id AND d.tenant_id = l.tenant_id'
            . ' JOIN fe_device_types t ON t.id = d.device_type_id AND t.tenant_id = d.tenant_id'
            . " WHERE l.tenant_id = ? AND " . self::OPEN . " AND (d.identifier_key = REPLACE(LOWER(?), 'ẞ', 'ß') OR d.scan_code = ?"
            . " OR REPLACE(d.identifier_key, ' ', '') = REPLACE(REPLACE(LOWER(?), 'ẞ', 'ß'), ' ', ''))"
            . " ORDER BY (d.identifier_key = REPLACE(LOWER(?), 'ẞ', 'ß')) DESC, d.id LIMIT 1",
        );
        $stmt->execute([$tenant->id, $identifier, $code, $identifier, $identifier]);
        $row = $stmt->fetch();

        return is_array($row) ? ['id' => (int) $row['id'], 'identifier' => (string) $row['identifier'], 'device_type' => (string) $row['type_name']] : null;
    }

    /** Höchstens so viele Kandidaten liest `suggestLoaned` aus der Datenbank, bevor es ordnet. */
    private const int SUGGEST_CANDIDATES = 200;

    /**
     * Vorschläge für die Rückgabe ohne Anmeldung (01.12.2026): verliehene Ausrüstung, deren Nummer (Leerzeichen und
     * Groß-/Kleinschreibung egal) den Text enthält oder deren Scan-Code genau passt. Geordnet wie die Suche der App
     * (gekürzt): 1 Nummer bzw. Scan-Code genau, 2 eine Zahl der Nummer genau („12“ → MA 12, M12), 3 Nummer oder ein
     * Teil beginnt damit, 4 irgendwo; innerhalb einer Stufe natürlich nach Nummer. Nur Nummer, Typ und Stufe (`tier`, 1–4: die App übernimmt bei Enter den einzigen
     * Treffer der besten Stufe).
     *
     * @return list<array{identifier: string, device_type: string, tier: int}>
     */
    public function suggestLoaned(Tenant $tenant, string $query, int $limit): array
    {
        $query = trim($query);
        if ($query === '' || mb_strlen($query) > 200 || !mb_check_encoding($query, 'UTF-8')) {
            return [];
        }
        $compact = (string) preg_replace('/\s+/u', '', $query);
        $pattern = '%' . addcslashes($compact, '%_\\'). '%';
        $stmt = $this->pdo->prepare(
            'SELECT d.identifier, d.scan_code, t.name AS type_name FROM fe_device_loans l'
            . ' JOIN fe_devices d ON d.id = l.device_id AND d.tenant_id = l.tenant_id'
            . ' JOIN fe_device_types t ON t.id = d.device_type_id AND t.tenant_id = d.tenant_id'
            . ' WHERE l.tenant_id = ? AND ' . self::OPEN
            . " AND (REPLACE(d.identifier_key, ' ', '') LIKE REPLACE(LOWER(?), 'ẞ', 'ß') OR d.scan_code = ?)"
            . ' ORDER BY d.id LIMIT ' . self::SUGGEST_CANDIDATES,
        );
        $stmt->execute([$tenant->id, $pattern, $query]);
        $key = mb_strtolower($compact);
        $ranked = [];
        foreach ($stmt->fetchAll() as $row) {
            $identifier = (string) $row['identifier'];
            $ranked[] = [
                'tier' => self::suggestTier($identifier, $row['scan_code'] === $query, $key),
                'identifier' => $identifier,
                'device_type' => (string) $row['type_name'],
            ];
        }
        usort($ranked, static fn (array $a, array $b): int => $a['tier'] <=> $b['tier'] ?: strnatcasecmp($a['identifier'], $b['identifier']));

        return array_map(
            static fn (array $entry): array => ['identifier' => $entry['identifier'], 'device_type' => $entry['device_type'], 'tier' => $entry['tier']],
            array_slice($ranked, 0, $limit),
        );
    }

    private static function suggestTier(string $identifier, bool $scanCodeMatches, string $key): int
    {
        $compact = mb_strtolower((string) preg_replace('/\s+/u', '', $identifier));
        if ($compact === $key || $scanCodeMatches) {
            return 1;
        }
        $withoutZeros = static fn (string $value): string => ltrim($value, '0') === '' ? '0' : ltrim($value, '0');
        if (preg_match('/^\d+$/', $key) === 1) {
            preg_match_all('/\d+/', $identifier, $numbers);
            if (in_array($withoutZeros($key), array_map($withoutZeros, $numbers[0]), true)) {
                return 2;
            }
        }
        $parts = preg_split('/[\s\-\/.]+/u', mb_strtolower($identifier), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (str_starts_with($compact, $key) || array_any($parts, static fn (string $part): bool => str_starts_with($part, $key))) {
            return 3;
        }

        return 4;
    }

    /**
     * Ausrüstung, die zu Nummer (Leerzeichen und Groß-/Kleinschreibung egal) oder Scan-Code gehört, nicht verliehen
     * ist und gerade in der Rückgabe `$locationId` steht: „schon zurückgegeben“ (U1). Nur Nummer und Zeit der
     * letzten Änderung von Standort oder Status, keine Namen. `$publicReturnOnly` (Sammelstelle, Runde 16): nur, wenn
     * der letzte Eintrag im Verlauf eine Rückgabe ohne Anmeldung ist – in der Sammelstelle liegt auch, was per
     * „Benutzt melden“ oder Tausch hineinkam.
     *
     * @return array{identifier: string, at: \DateTimeImmutable}|null
     */
    public function findReturned(Tenant $tenant, string $code, int $locationId, bool $publicReturnOnly = false): ?array
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > 200 || !mb_check_encoding($code, 'UTF-8')) {
            return null;
        }
        $identifier = trim((string) preg_replace('/\s+/u', ' ', $code));
        $stmt = $this->pdo->prepare(
            'SELECT d.identifier, d.state_changed_at, d.updated_at FROM fe_devices d'
            . " WHERE d.tenant_id = ? AND d.status <> 'retired' AND d.location_id = ?"
            . " AND (d.identifier_key = REPLACE(LOWER(?), 'ẞ', 'ß') OR d.scan_code = ?"
            . " OR REPLACE(d.identifier_key, ' ', '') = REPLACE(REPLACE(LOWER(?), 'ẞ', 'ß'), ' ', ''))"
            . ' AND NOT EXISTS (SELECT 1 FROM fe_device_loans l WHERE l.tenant_id = d.tenant_id AND l.device_id = d.id AND l.returned_at IS NULL'
            . ' AND d.location_id = l.borrower_location_id)'
            . ($publicReturnOnly
                ? ' AND (SELECT e.user_id IS NULL AND e.actor_name IS NOT NULL FROM fe_device_events e'
                    . ' WHERE e.tenant_id = d.tenant_id AND e.device_id = d.id ORDER BY e.id DESC LIMIT 1) = 1'
                : '')
            . ' ORDER BY d.id LIMIT 1',
        );
        $stmt->execute([$tenant->id, $locationId, $identifier, $code, $identifier]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        return [
            'identifier' => (string) $row['identifier'],
            'at' => new \DateTimeImmutable((string) ($row['state_changed_at'] ?? $row['updated_at']), new \DateTimeZone('UTC')),
        ];
    }

    /**
     * Schließt den offenen Verleih einer Ausrüstung (Rückgabe, P2.6). Wiederholbar.
     */
    public function close(Tenant $tenant, int $deviceId): void
    {
        $this->pdo->prepare('UPDATE fe_device_loans SET returned_at = UTC_TIMESTAMP() WHERE tenant_id = ? AND device_id = ? AND returned_at IS NULL')
            ->execute([$tenant->id, $deviceId]);
    }

    /**
     * Der offene Verleih einer Ausrüstung (nur wenn sie noch beim Leihnehmer steht).
     *
     * @return array{id: int, borrower_id: int, borrower: string}|null
     */
    public function openFor(Tenant $tenant, int $deviceId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.id, l.borrower_location_id, b.name FROM fe_device_loans l'
            . ' JOIN fe_devices d ON d.id = l.device_id AND d.tenant_id = l.tenant_id'
            . ' JOIN fe_locations b ON b.id = l.borrower_location_id AND b.tenant_id = l.tenant_id'
            . ' WHERE l.tenant_id = ? AND l.device_id = ? AND ' . self::OPEN,
        );
        $stmt->execute([$tenant->id, $deviceId]);
        $row = $stmt->fetch();

        return is_array($row) ? ['id' => (int) $row['id'], 'borrower_id' => (int) $row['borrower_location_id'], 'borrower' => (string) $row['name']] : null;
    }

    /**
     * Offene Verleihe nach Leihnehmer und „Rückgabe bis“ (ohne Datum zuletzt).
     *
     * @return list<array<string, mixed>> Zeilen mit id, device_id, borrower_id, borrower, contact, due_back_on, comment, reason, away, lent_at, lent_by_id, lent_by_name
     */
    public function listOpen(Tenant $tenant, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT l.id, l.device_id, l.borrower_location_id AS borrower_id, IF(pb.id IS NULL, b.name, CONCAT(pb.name, ' / ', b.name)) AS borrower, l.contact, l.due_back_on, l.comment, l.reason,"
            . ' COALESCE(pb.is_away, b.is_away) AS away,'
            . " l.lent_at, l.lent_by AS lent_by_id, IF(u.status = 'deleted', CONCAT('Gelöschter Benutzer #', u.id), COALESCE(NULLIF(u.display_name, ''), u.name)) AS lent_by_name"
            . ' FROM fe_device_loans l'
            . ' JOIN fe_devices d ON d.id = l.device_id AND d.tenant_id = l.tenant_id'
            . ' JOIN fe_locations b ON b.id = l.borrower_location_id AND b.tenant_id = l.tenant_id'
            . ' LEFT JOIN fe_locations pb ON pb.id = b.parent_id AND pb.tenant_id = b.tenant_id'
            . ' JOIN fe_users u ON u.id = l.lent_by AND u.tenant_id = l.tenant_id'
            . ' WHERE l.tenant_id = ? AND ' . self::OPEN
            . " ORDER BY NATURAL_SORT_KEY(IF(pb.id IS NULL, b.name, CONCAT(pb.name, ' / ', b.name))), l.due_back_on IS NULL, l.due_back_on, l.id LIMIT " . $limit,
        );
        $stmt->execute([$tenant->id]);

        return $stmt->fetchAll();
    }

    /**
     * @return array{open: int, overdue: int} offene Verleihe, davon mit „Rückgabe bis“ vor $today
     */
    public function counts(Tenant $tenant, string $today): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS open_count, COALESCE(SUM(l.due_back_on < ?), 0) AS overdue_count FROM fe_device_loans l'
            . ' JOIN fe_devices d ON d.id = l.device_id AND d.tenant_id = l.tenant_id WHERE l.tenant_id = ? AND ' . self::OPEN,
        );
        $stmt->execute([$today, $tenant->id]);
        $row = $stmt->fetch();

        return ['open' => (int) ($row['open_count'] ?? 0), 'overdue' => (int) ($row['overdue_count'] ?? 0)];
    }
}
