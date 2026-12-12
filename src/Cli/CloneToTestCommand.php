<?php

declare(strict_types=1);

namespace FirefightingEquipment\Cli;

use FirefightingEquipment\Backup\BackupException;
use FirefightingEquipment\Backup\DatabaseBackup;
use FirefightingEquipment\Config\ConfigException;
use FirefightingEquipment\Config\ConfigLoader;
use FirefightingEquipment\Database\ConnectionException;
use FirefightingEquipment\Database\ConnectionFactory;
use FirefightingEquipment\Database\DatabaseConfig;
use FirefightingEquipment\Database\DatabaseError;
use FirefightingEquipment\Tenant\Clone\CloneReport;
use FirefightingEquipment\Tenant\Clone\TenantCloneException;
use FirefightingEquipment\Tenant\Clone\TenantCloner;
use FirefightingEquipment\Tenant\TenantException;
use FirefightingEquipment\Tenant\TenantNotFoundException;
use FirefightingEquipment\Tenant\TenantRepository;
use FirefightingEquipment\Tenant\TenantSlug;

/**
 * Klont den Bestand einer Stadt in die Test-Stadt (bin/clone-to-test.php, docs/PLAN-KLON-TEST.md).
 * Ziel fest TenantCloner::TARGET_SLUG („test“), ohne Option; Quelle jede andere Stadt. Ohne --execute
 * Probelauf (gleiche Prüfungen, am Ende zurückgenommen). Mit --execute zuerst eine Sicherung
 * (Zusatz BACKUP_SUFFIX). Agenten führen den Befehl nur gegen die Testdatenbank aus (Tests), live der Nutzer.
 */
final readonly class CloneToTestCommand
{
    public const int EXIT_OK = 0;
    public const int EXIT_ERROR = 1;
    public const int EXIT_USAGE = 2;

    public const string BACKUP_SUFFIX = 'vor-klon-test';

    /** Tabellen für die Ausgabe, mit deutscher Bezeichnung (Reihenfolge der Ausgabe). */
    private const array LABELS = [
        'fe_device_types' => 'Ausrüstungstypen',
        'fe_device_type_specs' => 'Merkmale',
        'fe_tenant_location_tasks' => 'Aufgaben freigeschaltet',
        'fe_locations' => 'Standorte',
        'fe_roles' => 'Rollen',
        'fe_users' => 'Konten',
        'fe_user_spec_releases' => 'Freigaben',
        'fe_loan_reasons' => 'Gründe „Außer Haus“',
        'fe_devices' => 'Ausrüstungen',
        'fe_device_features' => 'Merkmale an Ausrüstungen',
        'fe_device_events' => 'Einträge im Verlauf',
        'fe_device_bookings' => 'Quittungen',
        'fe_device_notices' => 'Hinweise',
        'fe_device_notice_actions' => 'Verlauf der Hinweise',
        'fe_device_loans' => 'Verleihe',
        'fe_stock_rules' => 'Regeln Sollbestand',
    ];

    private const string USAGE = <<<'TXT'
        Aufruf:
          php bin/clone-to-test.php --from=KÜRZEL [--execute] [--config=PFAD]

        Kopiert den Bestand der Stadt KÜRZEL in die Test-Stadt ("test"): Ausrüstungstypen mit
        Merkmalen, Standorte, Aufgaben, Rollen, Konten (mit Passwort), Ausrüstung, Verlauf,
        Hinweise, Verleihe und Sollbestand. Die Quelle wird nur gelesen. Nicht kopiert werden
        Sitzungen, Einladungscodes, Rückgabe-Aushänge, Claude und Mail-Einstellungen; kopierte
        Konten bekommen in der Test-Stadt keine Mails "Log".
        Nur in eine Test-Stadt ohne Gerätedaten (vorher von Hand:
        php bin/tenant.php purge-device-data --slug=test).
        Ohne --execute nur Probelauf (zeigt, was angelegt würde). Mit --execute wird vorher die
        Datenbank gesichert (Zusatz vor-klon-test, Abbruch bei Fehler).
        Standard-Konfiguration: config/config.local.php
        Auf dem Server immer php85 statt php verwenden.

        TXT;

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private string $defaultConfigPath,
        private mixed $out,
        private mixed $err,
        /**
         * Sicherung vor dem Klon: (Konfiguration, Zusatz) → Pfad, Fehler als BackupException.
         * null = DatabaseBackup im Ordner $backupDir; andere nur für Tests.
         *
         * @var (\Closure(DatabaseConfig, string): string)|null
         */
        private ?\Closure $backup = null,
        /** Wie bei bin/db-dump.php: ~/htdocs/apps/_backup neben dem Projektordner. */
        private string $backupDir = __DIR__ . '/../../../_backup',
    ) {
    }

    /**
     * @param list<string> $args Argumente ohne Skriptnamen
     */
    public function run(array $args): int
    {
        try {
            $options = self::parseArguments($args);
        } catch (\InvalidArgumentException $e) {
            fwrite($this->err, 'FEHLER: ' . $e->getMessage() . PHP_EOL . PHP_EOL . self::USAGE);

            return self::EXIT_USAGE;
        }

        if ($options['help']) {
            fwrite($this->out, self::USAGE);

            return self::EXIT_OK;
        }

        try {
            $config = new ConfigLoader()->loadDatabaseConfig($options['config'] ?? $this->defaultConfigPath);
            $this->cloneTenant(new ConnectionFactory()->create($config), $config, (string) $options['from'], $options['execute']);
        } catch (BackupException | ConfigException | ConnectionException | TenantException | TenantCloneException $e) {
            fwrite($this->err, 'FEHLER: ' . $e->getMessage() . PHP_EOL);

            return self::EXIT_ERROR;
        } catch (\PDOException $e) {
            fwrite($this->err, 'FEHLER: Datenbankfehler (' . DatabaseError::describe($e) . '). Nichts geändert.' . PHP_EOL);

            return self::EXIT_ERROR;
        }

        return self::EXIT_OK;
    }

    /**
     * @param list<string> $args
     *
     * @return array{help: bool, from: ?string, execute: bool, config: ?string}
     *
     * @throws \InvalidArgumentException bei falschem Aufruf
     */
    public static function parseArguments(array $args): array
    {
        $values = ['from' => null, 'config' => null];
        $execute = false;

        foreach ($args as $arg) {
            if ($arg === '--help' || $arg === '-h' || $arg === 'help') {
                return ['help' => true, 'from' => null, 'execute' => false, 'config' => null];
            }
            if ($arg === '--execute') {
                if ($execute) {
                    throw new \InvalidArgumentException('--execute ist doppelt angegeben.');
                }
                $execute = true;
            } elseif (preg_match('/^--(from|config)=(.*)$/sD', $arg, $match) === 1) {
                $key = $match[1];
                if ($values[$key] !== null) {
                    throw new \InvalidArgumentException(sprintf('--%s ist doppelt angegeben.', $key));
                }
                if ($match[2] === '') {
                    throw new \InvalidArgumentException(sprintf('--%s= braucht einen Wert.', $key));
                }
                $values[$key] = $match[2];
            } elseif (str_starts_with($arg, '-')) {
                throw new \InvalidArgumentException(sprintf('Unbekannte Option: %s', $arg));
            } else {
                throw new \InvalidArgumentException(sprintf('Unerwartetes Argument: %s', $arg));
            }
        }

        if ($values['from'] === null) {
            throw new \InvalidArgumentException('--from=KÜRZEL fehlt (Stadt, deren Bestand kopiert wird).');
        }
        if ($values['from'] === TenantCloner::TARGET_SLUG) {
            throw new \InvalidArgumentException('Die Quelle darf nicht die Test-Stadt selbst sein.');
        }

        return ['help' => false, 'from' => $values['from'], 'execute' => $execute, 'config' => $values['config']];
    }

    /**
     * @throws TenantException
     * @throws TenantCloneException
     * @throws BackupException
     */
    private function cloneTenant(\PDO $pdo, DatabaseConfig $config, string $from, bool $execute): void
    {
        $tenants = new TenantRepository($pdo);
        $sourceSlug = TenantSlug::fromString($from);
        $source = $tenants->findBySlug($sourceSlug) ?? throw TenantNotFoundException::for($sourceSlug);
        $targetSlug = TenantSlug::fromString(TenantCloner::TARGET_SLUG);
        $target = $tenants->findBySlug($targetSlug) ?? throw TenantNotFoundException::for($targetSlug);

        $cloner = new TenantCloner($pdo);
        if (!$execute) {
            $report = $cloner->clone($source, $target, false);
            $this->line(sprintf('Probelauf: %s („%s“) → %s – es wird nichts geändert. Übernommen würden:', $source->slug->value, $source->name->value, $target->slug->value));
            $this->printReport($report);
            $this->line(sprintf('Zum Kopieren (vorher wird die Datenbank gesichert): php bin/clone-to-test.php --from=%s --execute', $source->slug->value));

            return;
        }

        // Vorher prüfen (Probelauf), damit keine Sicherung für einen Klon entsteht, der ohnehin scheitert.
        $cloner->clone($source, $target, false);
        $backupPath = ($this->backup ?? $this->databaseBackup(...))($config, self::BACKUP_SUFFIX);
        $this->line(sprintf('Sicherung angelegt: %s', $backupPath));

        $report = $cloner->clone($source, $target, true);
        $this->line(sprintf('Kopiert: %s („%s“) → %s. Übernommen:', $source->slug->value, $source->name->value, $target->slug->value));
        $this->printReport($report);
    }

    private function printReport(CloneReport $report): void
    {
        foreach (self::LABELS as $table => $label) {
            $merged = $report->mergedNames[$table] ?? [];
            $this->line(sprintf(
                '  %-26s %d neu%s',
                $label . ':',
                $report->count($table),
                $merged === [] ? '' : sprintf(', %d zusammengeführt (%s)', count($merged), implode(', ', $merged)),
            ));
        }
        if ($report->liveTestIdentifiers !== []) {
            $this->line(sprintf(
                'Achtung: Die Quelle hat die Nummern %s; die Live-Testausrüstung braucht danach andere Nummern.',
                implode(', ', $report->liveTestIdentifiers),
            ));
        }
        $this->line('Nicht kopiert: Sitzungen, Einladungscodes, Rückgabe-Aushänge, Claude, Mail-Einstellungen; Name, Farbe und Logo der Test-Stadt bleiben.');
    }

    /**
     * @throws BackupException
     */
    private function databaseBackup(DatabaseConfig $config, string $suffix): string
    {
        $result = DatabaseBackup::open($this->backupDir)->create($config, $suffix)
            ?? throw new BackupException('Keine Tabellen fe_* gefunden – Sicherung nicht möglich.');
        foreach ($result->deleted as $deleted) {
            fwrite($this->err, sprintf('Lösche alte Sicherung: %s', $deleted) . PHP_EOL);
        }

        return $result->path;
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text . PHP_EOL);
    }
}
