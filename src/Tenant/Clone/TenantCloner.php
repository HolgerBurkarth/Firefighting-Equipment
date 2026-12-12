<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tenant\Clone;

use FirefightingEquipment\Device\TenantDeviceDataPurge;
use FirefightingEquipment\Tenant\Tenant;

/**
 * Klont den Bestand einer Stadt in die Test-Stadt (bin/clone-to-test.php, Plan docs/PLAN-KLON-TEST.md):
 * Ausrüstungstypen mit Merkmalen, Standorte, Aufgaben, Rollen, Konten, Ausrüstung, Verlauf, Quittungen,
 * Hinweise, Verleihe, Sollbestand und Gründe für „Außer Haus“, mit neuen IDs und unveränderten Zeiten.
 *
 * Bewusste Ausnahme von „schreibt nur über die Repositorys“: Ein Klon kopiert Zeilen samt Verlauf und
 * Zeiten, das gibt es in keinem Repository. Deshalb eine eigene Klasse, nur für das Ziel TARGET_SLUG
 * (prüft der Aufrufer UND diese Klasse). Die Quelle wird nur gelesen.
 *
 * Nicht übernommen (SKIPPED_TABLES): Sitzungen, Einmal-Links, Einladungscodes, Bremse, Claude,
 * Rückgabe-Aushänge (Schlüssel je Stadt), Mail-Auswahl, Logo und Stadt selbst. Konten bekommen in der
 * Test-Stadt keine Benachrichtigung „Log“ und keinen Claude-Zugang, damit Tests keine Mails an echte
 * Personen auslösen.
 *
 * Jede Spalte jeder kopierten Tabelle muss hier eingeordnet sein (assertKnownColumns): Eine neue Spalte
 * einer späteren Migration bricht den Klon ab, statt still falsche Bezüge zu kopieren.
 */
final class TenantCloner
{
    public const string TARGET_SLUG = 'test';

    /**
     * Tabellen, die der Klon nie kopiert (Test: jede Tabelle fe_* ist kopiert oder hier genannt).
     */
    public const array SKIPPED_TABLES = [
        'fe_schema_migrations', 'fe_tenants', 'fe_tenant_logos', 'fe_sessions', 'fe_user_tokens', 'fe_auth_attempts',
        'fe_invitation_codes', 'fe_oauth_clients', 'fe_oauth_codes', 'fe_claude_connections', 'fe_return_points',
        'fe_user_mail_prefs',
    ];

    /**
     * Kopierte Tabellen: alle Spalten außer generierten. 'map' = Spalte → Art der ID (über die
     * Zuordnung alt → neu), 'copy' = unverändert. id und tenant_id behandelt der Klon selbst.
     * Tabellen mit eigener Logik (zusammenführen) stehen mit 'merge'.
     *
     * @var array<string, array{map?: array<string, string>, copy?: list<string>, merge?: list<string>}>
     */
    public const array TABLES = [
        'fe_device_types' => ['merge' => ['name', 'active', 'single_use', 'personal', 'created_at', 'updated_at']],
        'fe_device_type_specs' => ['merge' => ['device_type_id', 'name', 'requires_release', 'swap_rule', 'active', 'created_at', 'updated_at']],
        'fe_tenant_location_tasks' => ['merge' => ['task', 'label', 'enabled', 'updated_at']],
        'fe_locations' => [
            'map' => ['parent_id' => 'fe_locations'],
            'copy' => ['kind', 'task', 'is_default_store', 'collection_accepts', 'is_away', 'name', 'level', 'parent_level', 'active', 'created_at', 'updated_at'],
        ],
        'fe_roles' => ['merge' => ['system_key', 'name', 'description', 'restrict_single_use', 'restrict_no_maintenance', 'filter_locations', 'filter_device_types', 'version', 'created_at', 'updated_at', 'updated_by']],
        'fe_role_areas' => ['map' => ['role_id' => 'fe_roles'], 'copy' => ['area', 'level']],
        'fe_role_actions' => ['map' => ['role_id' => 'fe_roles'], 'copy' => ['action']],
        'fe_role_locations' => ['map' => ['role_id' => 'fe_roles', 'location_id' => 'fe_locations']],
        'fe_role_device_types' => ['map' => ['role_id' => 'fe_roles', 'device_type_id' => 'fe_device_types']],
        'fe_users' => ['merge' => ['role', 'role_id', 'status', 'email', 'email_verified_at', 'password_hash', 'name', 'display_name', 'invitation_code_id', 'locked_at', 'protected', 'notify_device_log', 'claude_access', 'deleted_at', 'created_at', 'updated_at']],
        'fe_user_spec_releases' => ['map' => ['user_id' => 'fe_users', 'spec_id' => 'fe_device_type_specs'], 'copy' => ['created_at']],
        'fe_loan_reasons' => ['merge' => ['name', 'active', 'created_at', 'updated_at']],
        'fe_devices' => [
            'map' => ['device_type_id' => 'fe_device_types', 'spec_id' => 'fe_device_type_specs', 'assigned_to' => 'fe_users', 'location_id' => 'fe_locations'],
            'copy' => ['identifier', 'scan_code', 'status', 'serial_number', 'manufacturer', 'model', 'procured_on', 'next_inspection_due', 'note', 'version', 'state_changed_at', 'state_version', 'created_at', 'updated_at'],
        ],
        'fe_device_features' => ['map' => ['device_id' => 'fe_devices', 'spec_id' => 'fe_device_type_specs', 'device_type_id' => 'fe_device_types']],
        'fe_device_events' => [
            'map' => ['device_id' => 'fe_devices', 'user_id' => 'fe_users', 'from_location_id' => 'fe_locations', 'to_location_id' => 'fe_locations'],
            'copy' => ['event_type', 'actor_name', 'swap_id', 'action', 'channel', 'from_status', 'to_status', 'from_due', 'to_due', 'field', 'old_value', 'new_value', 'comment', 'occurred_at', 'applied', 'not_applied_reason', 'created_at'],
        ],
        'fe_device_bookings' => [
            'map' => ['user_id' => 'fe_users', 'device_id' => 'fe_devices', 'event_id' => 'fe_device_events'],
            'copy' => ['client_ref', 'request_hash', 'outcome', 'reason', 'stale_confirmed', 'received_at'],
        ],
        'fe_device_notices' => [
            'map' => [
                'device_id' => 'fe_devices', 'booking_id' => 'fe_device_bookings', 'event_id' => 'fe_device_events', 'user_id' => 'fe_users',
                'requested_location_id' => 'fe_locations', 'other_user_id' => 'fe_users', 'other_location_id' => 'fe_locations',
            ],
            'copy' => ['kind', 'stale_confirmed', 'detail', 'occurred_at', 'requested_status', 'other_occurred_at', 'other_status', 'status', 'created_at', 'updated_at'],
        ],
        'fe_device_notice_actions' => ['map' => ['notice_id' => 'fe_device_notices', 'user_id' => 'fe_users'], 'copy' => ['action', 'channel', 'note', 'created_at']],
        'fe_device_loans' => [
            'map' => ['device_id' => 'fe_devices', 'borrower_location_id' => 'fe_locations', 'lent_by' => 'fe_users'],
            'copy' => ['contact', 'due_back_on', 'comment', 'reason', 'lent_at', 'returned_at'],
        ],
        'fe_stock_rules' => ['map' => ['location_id' => 'fe_locations'], 'copy' => ['min_count', 'created_at']],
        'fe_stock_rule_types' => ['map' => ['rule_id' => 'fe_stock_rules', 'device_type_id' => 'fe_device_types']],
    ];

    /** Nummern der Live-Testausrüstung in der Test-Stadt (CLAUDE.md, „Autonomer Ablauf“). */
    private const string LIVE_TEST_IDENTIFIER_PATTERN = '^M9[0-9]$';

    /** @var array<string, array<int, int>> Art → alte ID → neue ID */
    private array $ids = [];

    private CloneReport $report;

    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * Klont $source nach $target in EINER eigenen Transaktion (eine offene ist ein Fehler). Ohne
     * $execute wird am Ende zurückgenommen (Probelauf mit denselben Prüfungen und Zahlen).
     *
     * @throws TenantCloneException
     */
    public function clone(Tenant $source, Tenant $target, bool $execute): CloneReport
    {
        if ($target->slug->value !== self::TARGET_SLUG) {
            throw new TenantCloneException(sprintf('Geklont wird nur in die Test-Stadt (%s).', self::TARGET_SLUG));
        }
        if ($source->id === $target->id) {
            throw new TenantCloneException('Quelle und Ziel sind dieselbe Stadt.');
        }
        if ($this->pdo->inTransaction()) {
            throw new \LogicException('TenantCloner startet eine eigene Transaktion; keine offene Transaktion erlaubt.');
        }
        $this->assertKnownColumns();

        $this->ids = [];
        $this->report = new CloneReport();
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM fe_tenants WHERE id IN (?, ?) ORDER BY id FOR UPDATE')->execute([$source->id, $target->id]);
            $existing = new TenantDeviceDataPurge($this->pdo)->count($target);
            if (!$existing->isEmpty()) {
                throw new TenantCloneException(sprintf(
                    'Die Test-Stadt hat noch Gerätedaten (%d Ausrüstungen, %d Standorte, %d Einträge im Verlauf). Vorher von Hand:'
                    . ' php bin/tenant.php purge-device-data --slug=%s',
                    $existing->devices,
                    $existing->locations,
                    $existing->events,
                    self::TARGET_SLUG,
                ));
            }

            $this->mergeDeviceTypes($source, $target);
            $this->mergeSpecs($source, $target);
            $this->mergeTasks($source, $target);
            $this->copy('fe_locations', $source, $target, 'level, id');
            $this->mergeRoles($source, $target);
            foreach (['fe_role_areas', 'fe_role_actions', 'fe_role_locations', 'fe_role_device_types'] as $table) {
                $this->copy($table, $source, $target, 'role_id');
            }
            $this->mergeUsers($source, $target);
            $this->copy('fe_user_spec_releases', $source, $target, 'user_id, spec_id', ignore: true);
            $this->mergeLoanReasons($source, $target);
            foreach (['fe_devices', 'fe_device_features', 'fe_device_events', 'fe_device_bookings', 'fe_device_notices', 'fe_device_notice_actions', 'fe_device_loans', 'fe_stock_rules', 'fe_stock_rule_types'] as $table) {
                $this->copy($table, $source, $target, in_array($table, ['fe_device_features', 'fe_stock_rule_types'], true) ? '1, 2' : 'id');
            }
            $this->noteLiveTestIdentifiers($target);

            if ($execute) {
                $this->pdo->commit();
            } else {
                $this->pdo->rollBack();
            }
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->report;
    }

    /**
     * Jede Spalte (außer generierten) jeder Tabelle in TABLES ist eingeordnet, und jede eingeordnete gibt es.
     *
     * @throws TenantCloneException
     */
    public function assertKnownColumns(): void
    {
        $stmt = $this->pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME LIKE 'fe\\_%' AND EXTRA NOT LIKE '%GENERATED%' ORDER BY TABLE_NAME, ORDINAL_POSITION",
        );
        $actual = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$table, $column]) {
            $actual[(string) $table][] = (string) $column;
        }

        foreach (self::TABLES as $table => $spec) {
            $known = [...array_keys($spec['map'] ?? []), ...($spec['copy'] ?? []), ...($spec['merge'] ?? [])];
            $columns = array_values(array_diff($actual[$table] ?? [], ['id', 'tenant_id']));
            sort($known);
            sort($columns);
            if ($known !== $columns) {
                throw new TenantCloneException(sprintf(
                    'Der Klon kennt die Spalten von %s nicht vollständig (neu: %s; fehlt: %s). Bitte TenantCloner::TABLES ergänzen.',
                    $table,
                    implode(', ', array_diff($columns, $known)) ?: '–',
                    implode(', ', array_diff($known, $columns)) ?: '–',
                ));
            }
        }
    }

    /**
     * Kopiert alle Zeilen der Quelle: Bezüge über die Zuordnung, sonst unverändert.
     */
    private function copy(string $table, Tenant $source, Tenant $target, string $order, bool $ignore = false): void
    {
        $spec = self::TABLES[$table];
        $maps = $spec['map'] ?? [];
        $copy = $spec['copy'] ?? [];
        $hasId = !in_array($table, ['fe_role_areas', 'fe_role_actions', 'fe_role_locations', 'fe_role_device_types', 'fe_user_spec_releases', 'fe_device_features', 'fe_stock_rule_types'], true);
        $columns = ['tenant_id', ...array_keys($maps), ...$copy];
        $insert = $this->pdo->prepare(sprintf(
            'INSERT%s INTO %s (%s) VALUES (%s)',
            $ignore ? ' IGNORE' : '',
            $table,
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?')),
        ));

        $rows = $this->pdo->prepare(sprintf('SELECT * FROM %s WHERE tenant_id = ? ORDER BY %s', $table, $order));
        $rows->execute([$source->id]);
        $count = 0;
        /** @var array<string, mixed> $row */
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $values = [$target->id];
            foreach ($maps as $column => $kind) {
                $values[] = $this->mapped($kind, $row[$column]);
            }
            foreach ($copy as $column) {
                $values[] = $row[$column];
            }
            $insert->execute($values);
            $count += $insert->rowCount();
            if ($hasId) {
                $this->ids[$table][(int) $row['id']] = (int) $this->pdo->lastInsertId();
            }
        }
        $this->report->add($table, $count);
    }

    private function mergeDeviceTypes(Tenant $source, Tenant $target): void
    {
        $find = $this->pdo->prepare('SELECT id FROM fe_device_types WHERE tenant_id = ? AND name = ?');
        $update = $this->pdo->prepare('UPDATE fe_device_types SET active = ?, single_use = ?, personal = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $insert = $this->pdo->prepare('INSERT INTO fe_device_types (tenant_id, name, active, single_use, personal, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($this->sourceRows('fe_device_types', $source) as $row) {
            $find->execute([$target->id, $row['name']]);
            $id = $find->fetchColumn();
            if ($id !== false) {
                $update->execute([$row['active'], $row['single_use'], $row['personal'], $id]);
                $this->report->merged('fe_device_types', (string) $row['name']);
            } else {
                $insert->execute([$target->id, $row['name'], $row['active'], $row['single_use'], $row['personal'], $row['created_at'], $row['updated_at']]);
                $id = $this->pdo->lastInsertId();
                $this->report->add('fe_device_types', 1);
            }
            $this->ids['fe_device_types'][(int) $row['id']] = (int) $id;
        }
    }

    private function mergeSpecs(Tenant $source, Tenant $target): void
    {
        $find = $this->pdo->prepare('SELECT id FROM fe_device_type_specs WHERE tenant_id = ? AND device_type_id = ? AND name = ?');
        $update = $this->pdo->prepare('UPDATE fe_device_type_specs SET requires_release = ?, swap_rule = ?, active = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $insert = $this->pdo->prepare(
            'INSERT INTO fe_device_type_specs (tenant_id, device_type_id, name, requires_release, swap_rule, active, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($this->sourceRows('fe_device_type_specs', $source) as $row) {
            $typeId = $this->mapped('fe_device_types', $row['device_type_id']);
            $find->execute([$target->id, $typeId, $row['name']]);
            $id = $find->fetchColumn();
            if ($id !== false) {
                $update->execute([$row['requires_release'], $row['swap_rule'], $row['active'], $id]);
                $this->report->merged('fe_device_type_specs', (string) $row['name']);
            } else {
                $insert->execute([$target->id, $typeId, $row['name'], $row['requires_release'], $row['swap_rule'], $row['active'], $row['created_at'], $row['updated_at']]);
                $id = $this->pdo->lastInsertId();
                $this->report->add('fe_device_type_specs', 1);
            }
            $this->ids['fe_device_type_specs'][(int) $row['id']] = (int) $id;
        }
    }

    /**
     * Aufgaben, die die Quelle freigeschaltet hat, sind danach auch in der Test-Stadt frei (mit dem
     * Namen der Quelle); was nur die Test-Stadt freigeschaltet hat, bleibt.
     */
    private function mergeTasks(Tenant $source, Tenant $target): void
    {
        $upsert = $this->pdo->prepare(
            'INSERT INTO fe_tenant_location_tasks (tenant_id, task, label, enabled, updated_at) VALUES (?, ?, ?, 1, UTC_TIMESTAMP())'
            . ' ON DUPLICATE KEY UPDATE label = VALUES(label), enabled = 1, updated_at = UTC_TIMESTAMP()',
        );
        $rows = $this->pdo->prepare('SELECT task, label FROM fe_tenant_location_tasks WHERE tenant_id = ? AND enabled = 1 ORDER BY task');
        $rows->execute([$source->id]);
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $upsert->execute([$target->id, $row['task'], $row['label']]);
            $this->report->add('fe_tenant_location_tasks', 1);
        }
    }

    /**
     * Admin und Benutzer über system_key, andere über den Namen. Eine vorhandene Rolle bekommt die
     * Einstellungen der Quelle (ihre bisherigen Rechte werden ersetzt), Admin bleibt unverändert.
     *
     * @throws TenantCloneException
     */
    private function mergeRoles(Tenant $source, Tenant $target): void
    {
        $bySystemKey = $this->pdo->prepare('SELECT id FROM fe_roles WHERE tenant_id = ? AND system_key = ?');
        $byName = $this->pdo->prepare('SELECT id FROM fe_roles WHERE tenant_id = ? AND name = ? AND system_key IS NULL');
        $update = $this->pdo->prepare(
            'UPDATE fe_roles SET description = ?, restrict_single_use = ?, restrict_no_maintenance = ?, filter_locations = ?,'
            . ' filter_device_types = ?, version = version + 1, updated_at = UTC_TIMESTAMP(), updated_by = NULL WHERE id = ?',
        );
        $insert = $this->pdo->prepare(
            'INSERT INTO fe_roles (tenant_id, system_key, name, description, restrict_single_use, restrict_no_maintenance,'
            . ' filter_locations, filter_device_types, version, created_at, updated_at, updated_by) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)',
        );
        foreach ($this->sourceRows('fe_roles', $source) as $row) {
            $systemKey = $row['system_key'];
            if ($systemKey !== null) {
                $bySystemKey->execute([$target->id, $systemKey]);
                $id = $bySystemKey->fetchColumn();
                if ($id === false) {
                    throw new TenantCloneException(sprintf('Der Test-Stadt fehlt die Standard-Rolle „%s“.', (string) $systemKey));
                }
                $this->ids['fe_roles'][(int) $row['id']] = (int) $id;
                if ($systemKey === 'admin') {
                    continue;
                }
            } else {
                $byName->execute([$target->id, $row['name']]);
                $id = $byName->fetchColumn();
            }

            if ($id !== false) {
                $this->clearRoleRights((int) $id);
                $update->execute([$row['description'], $row['restrict_single_use'], $row['restrict_no_maintenance'], $row['filter_locations'], $row['filter_device_types'], $id]);
                $this->report->merged('fe_roles', (string) $row['name']);
            } else {
                $insert->execute([
                    $target->id, $row['name'], $row['description'], $row['restrict_single_use'], $row['restrict_no_maintenance'],
                    $row['filter_locations'], $row['filter_device_types'], $row['version'], $row['created_at'], $row['updated_at'],
                ]);
                $id = $this->pdo->lastInsertId();
                $this->report->add('fe_roles', 1);
            }
            $this->ids['fe_roles'][(int) $row['id']] = (int) $id;
        }
    }

    private function clearRoleRights(int $roleId): void
    {
        foreach (['fe_role_areas', 'fe_role_actions', 'fe_role_locations', 'fe_role_device_types'] as $table) {
            $this->pdo->prepare(sprintf('DELETE FROM %s WHERE role_id = ?', $table))->execute([$roleId]);
        }
    }

    /**
     * Gleiche E-Mail wie ein Konto der Test-Stadt: dieses bleibt unverändert und übernimmt die Einträge.
     * Sonst ein neues Konto wie in der Quelle (Name, Rolle, Status, Passwort), ohne Benachrichtigung
     * „Log“, Claude-Zugang und Einladungscode.
     */
    private function mergeUsers(Tenant $source, Tenant $target): void
    {
        $find = $this->pdo->prepare('SELECT id FROM fe_users WHERE tenant_id = ? AND email = ?');
        $insert = $this->pdo->prepare(
            'INSERT INTO fe_users (tenant_id, role, role_id, status, email, email_verified_at, password_hash, name, display_name,'
            . ' invitation_code_id, locked_at, protected, notify_device_log, claude_access, deleted_at, created_at, updated_at)'
            . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, 0, 0, 'off', ?, ?, ?)",
        );
        foreach ($this->sourceRows('fe_users', $source) as $row) {
            $id = false;
            if ($row['email'] !== null) {
                $find->execute([$target->id, $row['email']]);
                $id = $find->fetchColumn();
            }
            if ($id !== false) {
                $this->report->merged('fe_users', (string) ($row['display_name'] ?? $row['name'] ?? '#' . $row['id']));
            } else {
                $insert->execute([
                    $target->id, $row['role'], $this->mapped('fe_roles', $row['role_id']), $row['status'], $row['email'],
                    $row['email_verified_at'], $row['password_hash'], $row['name'], $row['display_name'], $row['locked_at'],
                    $row['deleted_at'], $row['created_at'], $row['updated_at'],
                ]);
                $id = $this->pdo->lastInsertId();
                $this->report->add('fe_users', 1);
            }
            $this->ids['fe_users'][(int) $row['id']] = (int) $id;
        }
    }

    private function mergeLoanReasons(Tenant $source, Tenant $target): void
    {
        $find = $this->pdo->prepare('SELECT id FROM fe_loan_reasons WHERE tenant_id = ? AND name = ?');
        $update = $this->pdo->prepare('UPDATE fe_loan_reasons SET active = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
        $insert = $this->pdo->prepare('INSERT INTO fe_loan_reasons (tenant_id, name, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
        foreach ($this->sourceRows('fe_loan_reasons', $source) as $row) {
            $find->execute([$target->id, $row['name']]);
            $id = $find->fetchColumn();
            if ($id !== false) {
                $update->execute([$row['active'], $id]);
                $this->report->merged('fe_loan_reasons', (string) $row['name']);
            } else {
                $insert->execute([$target->id, $row['name'], $row['active'], $row['created_at'], $row['updated_at']]);
                $this->report->add('fe_loan_reasons', 1);
            }
        }
    }

    /**
     * Die Live-Tests der Agenten legen M90–M99 an; hat die Quelle solche Nummern, braucht die
     * Live-Testausrüstung andere (Hinweis im Ergebnis).
     */
    private function noteLiveTestIdentifiers(Tenant $target): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT identifier FROM fe_devices WHERE tenant_id = ? AND status <> 'retired'"
            . ' AND identifier COLLATE utf8mb4_bin REGEXP ? ORDER BY identifier',
        );
        $stmt->execute([$target->id, self::LIVE_TEST_IDENTIFIER_PATTERN]);
        $this->report->liveTestIdentifiers = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sourceRows(string $table, Tenant $source): array
    {
        $stmt = $this->pdo->prepare(sprintf('SELECT * FROM %s WHERE tenant_id = ? ORDER BY id', $table));
        $stmt->execute([$source->id]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @throws TenantCloneException
     */
    private function mapped(string $kind, mixed $id): ?int
    {
        if ($id === null) {
            return null;
        }

        return $this->ids[$kind][(int) $id] ?? throw new TenantCloneException(sprintf(
            'Bezug ohne Gegenstück: %s #%d gehört nicht zur Quelle.',
            $kind,
            (int) $id,
        ));
    }
}
