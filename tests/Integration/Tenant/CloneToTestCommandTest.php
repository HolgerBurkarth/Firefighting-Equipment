<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Tenant;

use FirefightingEquipment\Backup\BackupException;
use FirefightingEquipment\Cli\CloneToTestCommand;
use FirefightingEquipment\Database\DatabaseConfig;
use FirefightingEquipment\Device\TenantDeviceDataPurge;
use FirefightingEquipment\Tenant\Clone\CloneReport;
use FirefightingEquipment\Tenant\Clone\TenantCloneException;
use FirefightingEquipment\Tenant\Clone\TenantCloner;
use FirefightingEquipment\Tenant\TenantRepository;
use FirefightingEquipment\Tests\Integration\Device\DeviceSchemaTestCase;
use FirefightingEquipment\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * bin/clone-to-test.php gegen die Testdatenbank: Probelauf ändert nichts, der Klon übernimmt alles mit
 * neuen IDs und richtigen Bezügen, führt Typen, Rollen und Konten der Test-Stadt zusammen, lässt die
 * Quelle und dritte Städte unberührt, verweigert ein nicht leeres Ziel, sichert vorher.
 */
#[CoversClass(CloneToTestCommand::class)]
#[CoversClass(TenantCloner::class)]
#[CoversClass(CloneReport::class)]
#[CoversClass(TenantCloneException::class)]
#[CoversClass(TenantDeviceDataPurge::class)]
final class CloneToTestCommandTest extends DeviceSchemaTestCase
{
    private const string BACKUP_PATH = '/sicherung/ff-db-20261212-120000Z-vor-klon-test.sql.gz';
    private const string SHARED_EMAIL = 'holger@example.org';

    private int $sourceId;
    private int $testId;
    private int $thirdId;
    private int $testAdminId;
    private int $sharedTestUserId;

    /** @var list<string> Zusätze der Aufrufe der Fake-Sicherung */
    private array $backups = [];

    /** @var array<string, int> Anzahl Ausrüstungen der Test-Stadt beim Aufruf der Sicherung */
    private array $devicesAtBackup = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceId = $this->createTenant('immendingen');
        $this->testId = $this->createTenant('test');
        $this->thirdId = $this->createTenant('tuttlingen');

        // Test-Stadt: Admin, ein Konto mit derselben E-Mail wie in der Quelle, eigener Typ und eigene Rolle.
        $this->testAdminId = $this->createUser($this->testId, ['role' => 'admin', 'email' => 'claude-admin@example.org']);
        $this->sharedTestUserId = $this->createUser($this->testId, ['email' => self::SHARED_EMAIL, 'display_name' => 'Holger (Test)']);
        $this->createDeviceType($this->testId, ['name' => 'Atemschutzmaske', 'single_use' => 0]);
        $this->createDeviceType($this->testId, ['name' => 'Live-Testtyp 2']);
        $this->insert('fe_roles', ['tenant_id' => $this->testId, 'name' => 'Live-Test Geräteträger']);

        $this->fillSource();

        $type = $this->createDeviceType($this->thirdId);
        $this->createDevice($this->thirdId, $type, $this->createLocation($this->thirdId));
    }

    public function testEveryTableIsClonedOrSkipped(): void
    {
        $tables = $this->pdo()->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"
            . " AND TABLE_NAME LIKE 'fe\\_%' AND TABLE_NAME NOT LIKE 'fe\\_test\\_%' ORDER BY TABLE_NAME",
        )->fetchAll(\PDO::FETCH_COLUMN);
        $known = [...array_keys(TenantCloner::TABLES), ...TenantCloner::SKIPPED_TABLES];
        sort($known);

        $tables = array_map('strval', $tables);
        sort($tables);
        self::assertSame($known, $tables);
        new TenantCloner($this->pdo())->assertKnownColumns();
    }

    public function testDryRunChangesNothing(): void
    {
        $before = $this->snapshot();

        [$exitCode, $out, $err] = $this->runCommand(['--from=immendingen']);

        self::assertSame(CloneToTestCommand::EXIT_OK, $exitCode, $err);
        self::assertSame('', $err);
        self::assertStringContainsString('Probelauf: immendingen („Feuerwehr immendingen“) → test – es wird nichts geändert.', $out);
        self::assertMatchesRegularExpression('/^  Ausrüstungen:\s+3 neu\r?$/m', $out);
        self::assertMatchesRegularExpression('/^  Ausrüstungstypen:\s+1 neu, 1 zusammengeführt \(Atemschutzmaske\)\r?$/m', $out);
        self::assertMatchesRegularExpression('/^  Konten:\s+3 neu, 1 zusammengeführt \(Holger\)\r?$/m', $out);
        self::assertStringContainsString('Achtung: Die Quelle hat die Nummern M95;', $out);
        self::assertStringContainsString('php bin/clone-to-test.php --from=immendingen --execute', $out);
        self::assertSame([], $this->backups);
        self::assertSame($before, $this->snapshot());
    }

    public function testExecuteClonesEverythingWithMappedReferences(): void
    {
        $sourceBefore = $this->tenantRows($this->sourceId);
        $thirdBefore = $this->tenantRows($this->thirdId);

        [$exitCode, $out, $err] = $this->runCommand(['--from=immendingen', '--execute']);

        self::assertSame(CloneToTestCommand::EXIT_OK, $exitCode, $err);
        self::assertStringContainsString('Sicherung angelegt: ' . self::BACKUP_PATH, $out);
        self::assertStringContainsString('Kopiert: immendingen („Feuerwehr immendingen“) → test. Übernommen:', $out);
        self::assertSame([CloneToTestCommand::BACKUP_SUFFIX], $this->backups);
        self::assertSame(['devices' => 0], $this->devicesAtBackup);

        // Quelle und dritte Stadt unverändert.
        self::assertSame($sourceBefore, $this->tenantRows($this->sourceId));
        self::assertSame($thirdBefore, $this->tenantRows($this->thirdId));

        // Inhalt gleich, über Namen statt IDs verglichen.
        self::assertSame($this->devices($this->sourceId), $this->devices($this->testId));
        self::assertSame($this->events($this->sourceId), $this->events($this->testId));
        foreach (['fe_device_bookings', 'fe_device_notices', 'fe_device_notice_actions', 'fe_device_loans', 'fe_stock_rules', 'fe_stock_rule_types', 'fe_device_features', 'fe_user_spec_releases', 'fe_role_locations', 'fe_role_device_types', 'fe_loan_reasons'] as $table) {
            self::assertSame($this->countFor($table, $this->sourceId), $this->countFor($table, $this->testId), $table);
        }
        self::assertSame(
            ['7d1e2f3a-4b5c-4d6e-8f70-81a2b3c4d5e6', 'Defekt am Ventil', 'HLF 20 / G1', 'Hattingen', 'overwritten', 'resolve'],
            $this->pdo()->query(sprintf(
                "SELECT b.client_ref, n.detail, CONCAT(p.name, ' / ', l.name), bl.name, n.kind, a.action FROM fe_device_notices n"
                . ' JOIN fe_device_bookings b ON b.id = n.booking_id AND b.tenant_id = n.tenant_id'
                . ' JOIN fe_locations l ON l.id = n.requested_location_id JOIN fe_locations p ON p.id = l.parent_id'
                . ' JOIN fe_device_notice_actions a ON a.notice_id = n.id'
                . ' JOIN fe_device_loans lo ON lo.tenant_id = n.tenant_id JOIN fe_locations bl ON bl.id = lo.borrower_location_id'
                . ' WHERE n.tenant_id = %d',
                $this->testId,
            ))->fetch(\PDO::FETCH_NUM),
        );

        // Konten: gleiche E-Mail bleibt das Konto der Test-Stadt; neue mit Passwort, ohne Mails und Claude.
        $users = $this->pdo()->query(sprintf(
            'SELECT u.id, u.email, u.display_name, u.password_hash, u.notify_device_log, u.claude_access, u.status, r.name AS role'
            . ' FROM fe_users u JOIN fe_roles r ON r.id = u.role_id WHERE u.tenant_id = %d ORDER BY u.id',
            $this->testId,
        ))->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(5, $users);
        self::assertSame(['Holger (Test)'], array_values(array_map(
            static fn (array $u): string => (string) $u['display_name'],
            array_filter($users, static fn (array $u): bool => $u['email'] === self::SHARED_EMAIL),
        )));
        $phil = array_values(array_filter($users, static fn (array $u): bool => $u['email'] === 'phil@example.org'))[0];
        self::assertSame([self::PASSWORD_HASH, 0, 'off', 'active', 'Gerätewart'], [$phil['password_hash'], (int) $phil['notify_device_log'], $phil['claude_access'], $phil['status'], $phil['role']]);
        self::assertSame(1, count(array_filter($users, static fn (array $u): bool => $u['status'] === 'deleted')));

        // Rollen: Gerätewart neu mit Rechten und Standortfilter auf das Fach; eigene Rolle der Test-Stadt bleibt.
        self::assertSame(
            ['Admin', 'Benutzer', 'Gerätewart', 'Live-Test Geräteträger'],
            array_map('strval', $this->pdo()->query(sprintf('SELECT name FROM fe_roles WHERE tenant_id = %d ORDER BY name', $this->testId))->fetchAll(\PDO::FETCH_COLUMN)),
        );
        self::assertSame(
            [['area' => 'devices', 'level' => 'write', 'location' => 'G1', 'type' => 'Atemschutzmaske']],
            $this->pdo()->query(sprintf(
                'SELECT a.area, a.level, l.name AS location, t.name AS type FROM fe_roles r JOIN fe_role_areas a ON a.role_id = r.id'
                . ' JOIN fe_role_locations rl ON rl.role_id = r.id JOIN fe_locations l ON l.id = rl.location_id'
                . ' JOIN fe_role_device_types rt ON rt.role_id = r.id JOIN fe_device_types t ON t.id = rt.device_type_id'
                . " WHERE r.tenant_id = %d AND r.name = 'Gerätewart'",
                $this->testId,
            ))->fetchAll(\PDO::FETCH_ASSOC),
        );

        // Typen: Atemschutzmaske zusammengeführt (Einstellung der Quelle), Live-Testtyp bleibt.
        self::assertSame(
            ['Atemschutzmaske' => 1, 'Funkgerät' => 0, 'Live-Testtyp 2' => 0],
            array_map('intval', $this->pdo()->query(sprintf('SELECT name, single_use FROM fe_device_types WHERE tenant_id = %d ORDER BY name', $this->testId))->fetchAll(\PDO::FETCH_KEY_PAIR)),
        );
        self::assertSame(
            ['borrower' => 'Ausgeliehen an', 'store' => null],
            $this->pdo()->query(sprintf('SELECT task, label FROM fe_tenant_location_tasks WHERE tenant_id = %d AND enabled = 1 ORDER BY task', $this->testId))->fetchAll(\PDO::FETCH_KEY_PAIR),
        );

        // Das Konto der Test-Stadt mit gleicher E-Mail hat die Einträge der Quelle übernommen.
        self::assertGreaterThan(0, (int) $this->pdo()->query(sprintf('SELECT COUNT(*) FROM fe_device_events WHERE user_id = %d', $this->sharedTestUserId))->fetchColumn());
    }

    public function testRefusesTargetWithDeviceData(): void
    {
        $type = $this->createDeviceType($this->testId);
        $this->createDevice($this->testId, $type, $this->createLocation($this->testId));
        $before = $this->snapshot();

        [$exitCode, $out, $err] = $this->runCommand(['--from=immendingen', '--execute']);

        self::assertSame(CloneToTestCommand::EXIT_ERROR, $exitCode);
        self::assertSame('', $out);
        self::assertStringContainsString('Die Test-Stadt hat noch Gerätedaten (1 Ausrüstungen, 1 Standorte', $err);
        self::assertStringContainsString('php bin/tenant.php purge-device-data --slug=test', $err);
        self::assertSame([], $this->backups);
        self::assertSame($before, $this->snapshot());
    }

    public function testClonerRefusesOtherTargets(): void
    {
        $tenants = new TenantRepository($this->pdo());
        $source = $tenants->findById($this->sourceId) ?? self::fail('Quelle fehlt.');
        $third = $tenants->findById($this->thirdId) ?? self::fail('Stadt fehlt.');

        $this->expectException(TenantCloneException::class);
        $this->expectExceptionMessage('Geklont wird nur in die Test-Stadt (test).');
        new TenantCloner($this->pdo())->clone($source, $third, true);
    }

    public function testBackupFailureAbortsWithoutChanges(): void
    {
        $before = $this->snapshot();

        [$exitCode, $out, $err] = $this->runCommand(['--from=immendingen', '--execute'], static function (): string {
            throw new BackupException('mysqldump fehlt.');
        });

        self::assertSame(CloneToTestCommand::EXIT_ERROR, $exitCode);
        self::assertSame('', $out);
        self::assertStringContainsString('FEHLER: mysqldump fehlt.', $err);
        self::assertSame($before, $this->snapshot());
    }

    public function testUnknownSourceGivesExitCode1(): void
    {
        [$exitCode, , $err] = $this->runCommand(['--from=gibt-es-nicht']);

        self::assertSame(CloneToTestCommand::EXIT_ERROR, $exitCode);
        self::assertStringContainsString('gibt-es-nicht', $err);
    }

    /**
     * Quelle mit allem, was der Klon kennt: Typen mit Merkmal, Standorte mit Fach und Aufgaben, Rolle mit
     * Datenfilter, Konten (eines mit der E-Mail eines Kontos der Test-Stadt, eines gelöscht), Ausrüstung
     * mit Zuordnung und Merkmal, Verlauf (auch ohne Anmeldung), Quittung mit Hinweis, Verleih,
     * Sollbestand, Grund, Freigabe.
     */
    private function fillSource(): void
    {
        $t = $this->sourceId;
        $this->insert('fe_tenant_location_tasks', ['tenant_id' => $t, 'task' => 'store', 'enabled' => 1]);
        $this->insert('fe_tenant_location_tasks', ['tenant_id' => $t, 'task' => 'borrower', 'label' => 'Ausgeliehen an', 'enabled' => 1]);
        $this->insert('fe_tenant_location_tasks', ['tenant_id' => $t, 'task' => 'workshop', 'enabled' => 0]);

        $mask = $this->createDeviceType($t, ['name' => 'Atemschutzmaske', 'single_use' => 1, 'personal' => 1]);
        $radio = $this->createDeviceType($t, ['name' => 'Funkgerät']);
        $spec = $this->insert('fe_device_type_specs', ['tenant_id' => $t, 'device_type_id' => $mask, 'name' => 'gelb', 'requires_release' => 1]);

        $vehicle = $this->createLocation($t, ['name' => 'HLF 20']);
        $compartment = $this->createSubLocation($t, $vehicle, ['name' => 'G1']);
        $store = $this->createLocation($t, ['name' => 'Lager', 'kind' => 'room', 'task' => 'store', 'is_default_store' => 1]);
        $borrower = $this->createLocation($t, ['name' => 'Hattingen', 'kind' => 'external', 'task' => 'borrower', 'is_away' => 0]);

        $role = $this->insert('fe_roles', ['tenant_id' => $t, 'name' => 'Gerätewart', 'filter_locations' => 1, 'filter_device_types' => 1]);
        $this->insert('fe_role_areas', ['role_id' => $role, 'tenant_id' => $t, 'area' => 'devices', 'level' => 'write']);
        $this->insert('fe_role_actions', ['role_id' => $role, 'tenant_id' => $t, 'action' => 'book.move']);
        $this->insert('fe_role_locations', ['role_id' => $role, 'tenant_id' => $t, 'location_id' => $compartment]);
        $this->insert('fe_role_device_types', ['role_id' => $role, 'tenant_id' => $t, 'device_type_id' => $mask]);

        $admin = $this->createUser($t, ['role' => 'admin', 'email' => 'admin@example.org', 'notify_device_log' => 1]);
        $holger = $this->createUser($t, ['email' => self::SHARED_EMAIL, 'display_name' => 'Holger']);
        $phil = $this->createUser($t, ['email' => 'phil@example.org', 'role_id' => $role, 'claude_access' => 'read']);
        $this->createUser($t, ['status' => 'deleted', 'email' => null, 'password_hash' => null, 'name' => null, 'display_name' => null, 'email_verified_at' => null, 'deleted_at' => '2026-05-01 10:00:00']);
        $this->insert('fe_user_spec_releases', ['tenant_id' => $t, 'user_id' => $phil, 'spec_id' => $spec]);
        $this->insert('fe_user_mail_prefs', ['user_id' => $admin, 'topic' => 'notices']);

        $m1 = $this->createDevice($t, $mask, $compartment, ['identifier' => 'M1', 'spec_id' => $spec, 'assigned_to' => $phil, 'version' => 3, 'state_version' => 2]);
        $this->insert('fe_device_features', ['tenant_id' => $t, 'device_id' => $m1, 'spec_id' => $spec, 'device_type_id' => $mask]);
        $m95 = $this->createDevice($t, $mask, $borrower, ['identifier' => 'M95']);
        $radio1 = $this->createDevice($t, $radio, $store, ['identifier' => 'F1', 'status' => 'defective']);

        foreach ([$m1, $m95, $radio1] as $device) {
            $this->createEvent($t, $device, $admin, ['event_type' => 'created', 'to_location_id' => $store, 'to_status' => 'ready', 'created_at' => '2026-01-01 08:00:00']);
        }
        $event = $this->createEvent($t, $m1, $holger, ['event_type' => 'state_changed', 'from_location_id' => $store, 'to_location_id' => $compartment, 'created_at' => '2026-02-01 08:00:00']);
        $this->createEvent($t, $m95, $holger, ['event_type' => 'state_changed', 'action' => 'lent', 'from_location_id' => $store, 'to_location_id' => $borrower, 'created_at' => '2026-03-01 08:00:00']);
        $this->insert('fe_device_events', ['tenant_id' => $t, 'device_id' => $radio1, 'user_id' => null, 'event_type' => 'state_changed', 'actor_name' => 'Max Muster', 'from_status' => 'ready', 'to_status' => 'defective', 'created_at' => '2026-04-01 08:00:00']);

        $booking = $this->insert('fe_device_bookings', [
            'tenant_id' => $t, 'client_ref' => '7d1e2f3a-4b5c-4d6e-8f70-81a2b3c4d5e6', 'user_id' => $holger, 'device_id' => $m1,
            'request_hash' => str_repeat("\1", 32), 'outcome' => 'applied', 'reason' => 'overwritten', 'event_id' => $event,
        ]);
        $notice = $this->insert('fe_device_notices', [
            'tenant_id' => $t, 'device_id' => $m1, 'booking_id' => $booking, 'event_id' => $event, 'kind' => 'overwritten',
            'detail' => 'Defekt am Ventil', 'user_id' => $holger, 'occurred_at' => '2026-02-01 07:00:00', 'requested_location_id' => $compartment,
            'other_user_id' => $admin, 'other_occurred_at' => '2026-01-31 08:00:00', 'other_location_id' => $store, 'other_status' => 'ready', 'status' => 'resolved',
        ]);
        $this->insert('fe_device_notice_actions', ['tenant_id' => $t, 'notice_id' => $notice, 'action' => 'resolve', 'user_id' => $admin, 'note' => 'erledigt']);
        $this->insert('fe_device_loans', ['tenant_id' => $t, 'device_id' => $m95, 'borrower_location_id' => $borrower, 'lent_by' => $holger, 'contact' => 'Herr Weber']);
        $rule = $this->insert('fe_stock_rules', ['tenant_id' => $t, 'location_id' => $vehicle, 'min_count' => 2]);
        $this->insert('fe_stock_rule_types', ['rule_id' => $rule, 'tenant_id' => $t, 'device_type_id' => $mask]);
        $this->insert('fe_loan_reasons', ['tenant_id' => $t, 'name' => 'Übung']);
        $this->insert('fe_return_points', ['tenant_id' => $t, 'location_id' => $borrower, 'secret_hash' => random_bytes(32), 'created_by' => $admin]);
    }

    /**
     * Ausrüstung mit Namen statt IDs.
     *
     * @return list<array<string, mixed>>
     */
    private function devices(int $tenantId): array
    {
        return $this->pdo()->query(sprintf(
            "SELECT d.identifier, t.name AS type, s.name AS spec, IF(p.id IS NULL, l.name, CONCAT(p.name, ' / ', l.name)) AS location,"
            . ' d.status, u.email AS assigned, d.version, d.state_version, d.state_changed_at, d.created_at,'
            . ' (SELECT GROUP_CONCAT(fs.name) FROM fe_device_features f JOIN fe_device_type_specs fs ON fs.id = f.spec_id WHERE f.device_id = d.id) AS features'
            . ' FROM fe_devices d JOIN fe_device_types t ON t.id = d.device_type_id LEFT JOIN fe_device_type_specs s ON s.id = d.spec_id'
            . ' JOIN fe_locations l ON l.id = d.location_id LEFT JOIN fe_locations p ON p.id = l.parent_id LEFT JOIN fe_users u ON u.id = d.assigned_to'
            . ' WHERE d.tenant_id = %d ORDER BY d.identifier',
            $tenantId,
        ))->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Verlauf mit Namen statt IDs.
     *
     * @return list<array<string, mixed>>
     */
    private function events(int $tenantId): array
    {
        return $this->pdo()->query(sprintf(
            'SELECT d.identifier, e.event_type, e.action, u.email, e.actor_name, fl.name AS from_location, tl.name AS to_location,'
            . ' e.from_status, e.to_status, e.created_at FROM fe_device_events e JOIN fe_devices d ON d.id = e.device_id'
            . ' LEFT JOIN fe_users u ON u.id = e.user_id LEFT JOIN fe_locations fl ON fl.id = e.from_location_id'
            . ' LEFT JOIN fe_locations tl ON tl.id = e.to_location_id WHERE e.tenant_id = %d ORDER BY e.created_at, d.identifier',
            $tenantId,
        ))->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function countFor(string $table, int $tenantId): int
    {
        return (int) $this->pdo()->query(sprintf('SELECT COUNT(*) FROM %s WHERE tenant_id = %d', $table, $tenantId))->fetchColumn();
    }

    /**
     * Alle Zeilen einer Stadt in allen Tabellen mit tenant_id.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function tenantRows(int $tenantId): array
    {
        $result = [];
        foreach ($this->tablesWithTenant() as $table) {
            $result[$table] = $this->pdo()->query(sprintf('SELECT * FROM %s WHERE tenant_id = %d ORDER BY 1, 2', $table, $tenantId))->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $result;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $result = [];
        foreach ($this->tablesWithTenant() as $table) {
            $result[$table] = $this->pdo()->query(sprintf('SELECT * FROM %s ORDER BY 1, 2', $table))->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function tablesWithTenant(): array
    {
        return array_map('strval', $this->pdo()->query(
            "SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'tenant_id'"
            . " AND TABLE_NAME LIKE 'fe\\_%' AND TABLE_NAME NOT LIKE 'fe\\_test\\_%' ORDER BY TABLE_NAME",
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param list<string> $args
     * @param (\Closure(DatabaseConfig, string): string)|null $backup null = Fake, der den Aufruf festhält
     *
     * @return array{int, string, string}
     */
    private function runCommand(array $args, ?\Closure $backup = null): array
    {
        $backup ??= function (DatabaseConfig $config, string $suffix): string {
            $this->backups[] = $suffix;
            $this->devicesAtBackup = ['devices' => $this->countFor('fe_devices', $this->testId)];

            return self::BACKUP_PATH;
        };
        $out = fopen('php://memory', 'w+') ?: throw new \RuntimeException('php://memory');
        $err = fopen('php://memory', 'w+') ?: throw new \RuntimeException('php://memory');

        $exitCode = new CloneToTestCommand(TestDatabase::CONFIG_PATH, $out, $err, $backup)->run($args);

        rewind($out);
        rewind($err);
        $result = [$exitCode, (string) stream_get_contents($out), (string) stream_get_contents($err)];
        fclose($out);
        fclose($err);

        return $result;
    }
}
