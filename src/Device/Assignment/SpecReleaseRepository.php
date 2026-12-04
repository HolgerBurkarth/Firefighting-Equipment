<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device\Assignment;

use FirefightingEquipment\Device\InvalidDeviceValueException;
use FirefightingEquipment\Tenant\Tenant;

/**
 * Freigaben der Konten für Spezifikationen „nur mit Freigabe“ (Maskenverwaltung, M3, fe_user_spec_releases), z. B.
 * „Maskenbrille“: nur damit darf sich ein Konto solche Ausrüstung selbst zuordnen. Eine Zeile = erteilt.
 */
final readonly class SpecReleaseRepository
{
    public const int MAX_RELEASES = 100;

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @return array<int, list<int>> Konto-ID → Spezifikationen (aufsteigend)
     */
    public function forTenant(Tenant $tenant): array
    {
        $stmt = $this->pdo->prepare('SELECT user_id, spec_id FROM fe_user_spec_releases WHERE tenant_id = ? ORDER BY user_id, spec_id');
        $stmt->execute([$tenant->id]);
        $releases = [];
        foreach ($stmt->fetchAll() as $row) {
            $releases[(int) $row['user_id']][] = (int) $row['spec_id'];
        }

        return $releases;
    }

    /**
     * Ersetzt die Freigaben des Kontos (eigene Transaktion). Nur Spezifikationen der Stadt mit „nur mit Freigabe“
     * (auch deaktivierte, damit eine Freigabe bleiben kann); das Konto muss zur Stadt gehören und darf nicht gelöscht
     * sein (prüft der Aufrufer über UserAdministration::find).
     *
     * @param list<int> $specIds
     *
     * @throws InvalidDeviceValueException unbekannte, fremde oder Spezifikation ohne „nur mit Freigabe“
     */
    public function replace(Tenant $tenant, int $userId, array $specIds): void
    {
        $specIds = array_values(array_unique($specIds));
        if ($this->pdo->inTransaction()) {
            throw new \LogicException('SpecReleaseRepository startet eine eigene Transaktion; keine offene Transaktion erlaubt.');
        }
        $this->pdo->beginTransaction();
        try {
            if ($specIds !== []) {
                $marks = implode(', ', array_fill(0, count($specIds), '?'));
                $stmt = $this->pdo->prepare(
                    "SELECT id FROM fe_device_type_specs WHERE tenant_id = ? AND requires_release = 1 AND id IN ({$marks}) LOCK IN SHARE MODE",
                );
                $stmt->execute([$tenant->id, ...$specIds]);
                $found = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
                $missing = array_values(array_diff($specIds, $found));
                if ($missing !== []) {
                    throw new InvalidDeviceValueException(sprintf(
                        'Die Spezifikation #%d gibt es nicht oder sie braucht keine Freigabe (Feld "spec_ids").',
                        $missing[0],
                    ));
                }
            }
            $this->pdo->prepare('DELETE FROM fe_user_spec_releases WHERE tenant_id = ? AND user_id = ?')->execute([$tenant->id, $userId]);
            $insert = $this->pdo->prepare('INSERT INTO fe_user_spec_releases (tenant_id, user_id, spec_id, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())');
            foreach ($specIds as $specId) {
                $insert->execute([$tenant->id, $userId, $specId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
