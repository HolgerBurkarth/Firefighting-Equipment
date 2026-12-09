<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

use FirefightingEquipment\Database\UnbufferedQuery;
use FirefightingEquipment\Device\Booking\BookingOutcome;
use FirefightingEquipment\Device\Booking\BookingReason;
use FirefightingEquipment\Device\Booking\BookingRequest;
use FirefightingEquipment\Device\Booking\BookingResult;
use FirefightingEquipment\Device\Booking\DeviceBookingRepository;
use FirefightingEquipment\Device\Booking\DeviceStateSnapshot;
use FirefightingEquipment\Device\Loan\LoanRepository;
use FirefightingEquipment\Device\Notice\DeviceNoticeRepository;
use FirefightingEquipment\Device\Notice\NewNotice;
use FirefightingEquipment\Device\Notice\NoticeKind;
use FirefightingEquipment\Device\Stock\StockGuard;
use FirefightingEquipment\Device\Stock\StockMode;
use FirefightingEquipment\Device\Stock\StockViolation;
use FirefightingEquipment\Device\Booking\DuplicateClientRefException;
use FirefightingEquipment\Offline\ActionTime;
use FirefightingEquipment\Permission\DeviceVisibility;
use FirefightingEquipment\Tenant\Tenant;

/**
 * Zugriff auf fe_devices, immer gefiltert nach Stadt. Geräte werden nie gelöscht (es gibt bewusst
 * keine Methode dafür). Jede Änderung schreibt in derselben Transaktion ihr Ereignis
 * (DeviceEventWriter) und erhöht den Versionszähler einmal; eine veraltete erwartete Version wird
 * abgelehnt (DeviceVersionConflictException), ohne etwas zu schreiben. Ob eine Kennung bzw. ein
 * Scan-Code vergeben ist, entscheidet der UNIQUE-Index auf identifier_key bzw. scan_code_key (Fehler
 * 1062, unterschieden am Namen des Index), nicht eine Vorabfrage. Verletzt eine Änderung beide,
 * meldet MariaDB nur den ersten.
 *
 * Datenfilter (DeviceVisibility, Pflicht im Konstruktor): Jede Abfrage sieht nur Geräte, deren Typ
 * und Standort sichtbar sind; ein Gerät außerhalb gilt wie ein fremdes (DeviceNotFoundException),
 * ein Ziel-Standort bzw. Gerätetyp außerhalb wie ein unbekannter (InvalidDeviceValueException).
 *
 * Sperren gegen gleichzeitige Änderungen (siehe LocationRepository): Ziel-Standort und Gerätetyp
 * werden mit LOCK IN SHARE MODE gelesen und erst dann auf active geprüft, bevor das Gerät
 * geschrieben wird (Anlegen, Umbuchen, Wiederaufnehmen). Änderungen sperren zuerst das Gerät
 * (FOR UPDATE), dann ggf. den Ziel-Standort, dann ggf. den Gerätetyp.
 */
final readonly class DeviceRepository
{
    private const int ER_DUP_ENTRY = 1062;

    private const string SCAN_CODE_INDEX = 'uq_fe_devices_tenant_scan_code';

    /** Spalte in fe_devices je Stammdatenfeld */
    private const array COLUMNS = [
        'identifier' => 'identifier',
        'scan_code' => 'scan_code',
        'device_type' => 'device_type_id',
        'spec' => 'spec_id',
        'serial_number' => 'serial_number',
        'manufacturer' => 'manufacturer',
        'model' => 'model',
        'procured_on' => 'procured_on',
        'note' => 'note',
        'assigned_to' => 'assigned_to',
    ];

    private const string SELECT = 'SELECT d.id, d.identifier, d.scan_code, d.device_type_id, t.name AS type_name, t.single_use AS type_single_use, t.personal AS type_personal, d.location_id,'
        . ' l.name AS location_name, p.name AS parent_name, d.status, d.serial_number, d.manufacturer, d.model,'
        . ' d.procured_on, d.next_inspection_due, d.note, d.version, d.created_at, d.updated_at,'
        . ' d.state_changed_at, d.state_version, d.spec_id, s.name AS spec_name, d.assigned_to,'
        . " IF(au.status = 'deleted', CONCAT('Gelöschter Benutzer #', au.id), COALESCE(NULLIF(au.display_name, ''), au.name)) AS assigned_name,"
        . " (l.task <=> 'borrower' OR p.task <=> 'borrower') AS on_loan, " . DeviceFeatureStore::SELECT_SQL;

    /** Bedingung „hat das Merkmal ?“ */
    private const string HAS_FEATURE = 'EXISTS (SELECT 1 FROM fe_device_features hf WHERE hf.device_id = d.id AND hf.tenant_id = d.tenant_id AND hf.spec_id = ?)';

    private const string FROM = ' FROM fe_devices d'
        . ' JOIN fe_device_types t ON t.id = d.device_type_id AND t.tenant_id = d.tenant_id'
        . ' JOIN fe_locations l ON l.id = d.location_id AND l.tenant_id = d.tenant_id'
        . ' LEFT JOIN fe_locations p ON p.id = l.parent_id AND p.tenant_id = d.tenant_id'
        . ' LEFT JOIN fe_device_type_specs s ON s.id = d.spec_id AND s.tenant_id = d.tenant_id'
        . ' LEFT JOIN fe_users au ON au.id = d.assigned_to AND au.tenant_id = d.tenant_id'
        . ' WHERE d.tenant_id = ?';

    /**
     * @param DeviceEventRecorder|null $recorder erhält die IDs der Ereignisse der letzten erfolgreichen
     *                                           Änderung (für die Benachrichtigung „Log“)
     */
    /**
     * @param EventChannel $channel Weg der Änderungen für den Verlauf (Claude: „über Claude“)
     */
    public function __construct(
        private \PDO $pdo,
        private DeviceVisibility $visibility,
        private ?DeviceEventRecorder $recorder = null,
        private EventChannel $channel = EventChannel::App,
    ) {
    }

    /**
     * Eine Seite der Liste mit Gesamtzahl.
     */
    public function list(Tenant $tenant, DeviceFilter $filter, DeviceSort $sort, SortDirection $direction, int $limit, int $offset): DevicePage
    {
        if ($limit < 1 || $offset < 0) {
            throw new \InvalidArgumentException('limit muss positiv, offset nicht negativ sein.');
        }

        [$where, $params] = $this->where($filter);
        $params = [$tenant->id, ...$params];

        $count = $this->pdo->prepare('SELECT COUNT(*)' . self::FROM . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        // limit und offset sind geprüfte Ganzzahlen.
        $stmt = $this->pdo->prepare(sprintf('%s%s%s ORDER BY %s LIMIT %d OFFSET %d', self::SELECT, self::FROM, $where, self::orderBy($sort, $direction), $limit, $offset));
        $stmt->execute($params);

        return new DevicePage(array_map(self::hydrate(...), $stmt->fetchAll()), $total);
    }

    /**
     * Alle Geräte des Filters für den CSV-Export, sortiert wie die Liste, ungepuffert gelesen
     * (siehe UnbufferedQuery: bis zum Ende keine andere Abfrage über diese Verbindung).
     *
     * @return \Generator<int, Device>
     */
    public function export(Tenant $tenant, DeviceFilter $filter, DeviceSort $sort = DeviceSort::Identifier, SortDirection $direction = SortDirection::Asc): \Generator
    {
        [$where, $params] = $this->where($filter);

        return UnbufferedQuery::rows(
            $this->pdo,
            self::SELECT . self::FROM . $where . ' ORDER BY ' . self::orderBy($sort, $direction),
            [$tenant->id, ...$params],
            self::hydrate(...),
        );
    }

    /**
     * Ein Abschnitt der Übersicht der Prüffristen (höchstens $limit Geräte) mit Gesamtzahl. Der
     * Filter darf nur Gerätetyp und Standort enthalten; ausgesonderte Geräte sind nie dabei. „Heute“
     * kommt als Parameter aus $window (deutsche Zeit), nie aus CURDATE() (Sitzung in UTC).
     */
    public function listInspections(Tenant $tenant, DeviceFilter $filter, InspectionWindow $window, InspectionSection $section, int $limit): DevicePage
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('limit muss positiv sein.');
        }
        if ($filter->statuses !== [] || $filter->includeRetired || $filter->search !== null || $filter->scanCode !== null) {
            throw new \InvalidArgumentException('Die Termine filtern nur nach Ausrüstungstyp und Standort.');
        }

        [$where, $params] = $this->where($filter);
        [$condition, $order, $dates] = match ($section) {
            InspectionSection::Overdue => [' AND d.next_inspection_due < ?', 'd.next_inspection_due, NATURAL_SORT_KEY(d.identifier), d.id', [$window->today]],
            InspectionSection::DueSoon => [' AND d.next_inspection_due BETWEEN ? AND ?', 'd.next_inspection_due, NATURAL_SORT_KEY(d.identifier), d.id', [$window->today, $window->until]],
            InspectionSection::WithoutDate => [' AND d.next_inspection_due IS NULL', 'NATURAL_SORT_KEY(d.identifier), d.id', []],
        };
        $where .= $condition;
        $params = [$tenant->id, ...$params, ...$dates];

        $count = $this->pdo->prepare('SELECT COUNT(*)' . self::FROM . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        // limit ist eine geprüfte Ganzzahl.
        $stmt = $this->pdo->prepare(sprintf('%s%s%s ORDER BY %s LIMIT %d', self::SELECT, self::FROM, $where, $order, $limit));
        $stmt->execute($params);

        return new DevicePage(array_map(self::hydrate(...), $stmt->fetchAll()), $total);
    }

    /**
     * Zahlen für die Startseite in einer Abfrage (ohne ausgesonderte Geräte): je Status sowie
     * überfällig, bald fällig und ohne Prüfdatum laut $window.
     */
    public function summary(Tenant $tenant, InspectionWindow $window): DeviceSummary
    {
        [$visible, $visibleParams] = $this->visibility->sql('d');
        $stmt = $this->pdo->prepare(
            'SELECT d.status, COUNT(*) AS devices, SUM(d.next_inspection_due < ?) AS overdue,'
            . ' SUM(d.next_inspection_due BETWEEN ? AND ?) AS due_soon, SUM(d.next_inspection_due IS NULL) AS without_date,'
            . " SUM(l.task <=> 'borrower' OR p.task <=> 'borrower') AS on_loan"
            . ' FROM fe_devices d JOIN fe_locations l ON l.id = d.location_id AND l.tenant_id = d.tenant_id'
            . ' LEFT JOIN fe_locations p ON p.id = l.parent_id AND p.tenant_id = d.tenant_id'
            . " WHERE d.tenant_id = ? AND d.status <> 'retired'" . $visible . ' GROUP BY d.status',
        );
        $stmt->execute([$window->today, $window->today, $window->until, $tenant->id, ...$visibleParams]);

        $byStatus = [];
        foreach (DeviceStatus::cases() as $status) {
            if ($status !== DeviceStatus::Retired) {
                $byStatus[$status->value] = 0;
            }
        }
        $overdue = $dueSoon = $withoutDate = $onLoan = $readyOnLoan = 0;
        foreach ($stmt->fetchAll() as $row) {
            $byStatus[(string) $row['status']] = (int) $row['devices'];
            $onLoan += (int) $row['on_loan'];
            if ((string) $row['status'] === DeviceStatus::Ready->value) {
                $readyOnLoan = (int) $row['on_loan'];
            }
            $overdue += (int) $row['overdue'];
            $dueSoon += (int) $row['due_soon'];
            $withoutDate += (int) $row['without_date'];
        }

        return new DeviceSummary($window, $byStatus, $overdue, $dueSoon, $withoutDate, $onLoan, $readyOnLoan);
    }

    /**
     * Ein Gerät (auch ausgesondert); außerhalb des Datenfilters null wie ein fremdes.
     */
    public function find(Tenant $tenant, int $id): ?Device
    {
        [$visible, $visibleParams] = $this->visibility->sql('d');
        $stmt = $this->pdo->prepare(self::SELECT . self::FROM . $visible . ' AND d.id = ?');
        $stmt->execute([$tenant->id, ...$visibleParams, $id]);
        $row = $stmt->fetch();

        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * Nicht ausgesonderte Geräte zu Kennungsschlüsseln (identifier_key) für den CSV-Import.
     *
     * Mit $lock (nur in einer Transaktion): zuerst FOR UPDATE auf die Schlüssel (auf dem UNIQUE-Index
     * sperrt das auch die Lücken fehlender Schlüssel, bis zum Ende der Transaktion kann niemand sie
     * vergeben), dann mit LOCK IN SHARE MODE gelesen: Das liefert den aktuellen Stand, unabhängig
     * vom Snapshot der Transaktion.
     *
     * @param list<string> $keys
     *
     * @return array<string, Device> Schlüssel => Gerät
     */
    public function findByIdentifierKeys(Tenant $tenant, array $keys, bool $lock): array
    {
        if ($keys === []) {
            return [];
        }
        if ($lock && !$this->pdo->inTransaction()) {
            throw new \LogicException('Sperren nur innerhalb einer Transaktion.');
        }

        $in = implode(', ', array_fill(0, count($keys), '?'));
        if ($lock) {
            $this->pdo->prepare('SELECT id FROM fe_devices WHERE tenant_id = ? AND identifier_key IN (' . $in . ') FOR UPDATE')
                ->execute([$tenant->id, ...$keys]);
        }
        [$visible, $visibleParams] = $this->visibility->sql('d');
        $stmt = $this->pdo->prepare(
            self::SELECT . ', d.identifier_key' . self::FROM . $visible . ' AND d.identifier_key IN (' . $in . ')' . ($lock ? ' LOCK IN SHARE MODE' : ''),
        );
        $stmt->execute([$tenant->id, ...$visibleParams, ...$keys]);

        $devices = [];
        foreach ($stmt->fetchAll() as $row) {
            $devices[(string) $row['identifier_key']] = self::hydrate($row);
        }

        return $devices;
    }

    /**
     * Nicht ausgesonderte Geräte zu Scan-Codes (exakt über scan_code_key) für den CSV-Import. $lock
     * wie bei findByIdentifierKeys().
     *
     * @param list<string> $scanCodes
     *
     * @return array<string, Device> Scan-Code => Gerät (Ziffernfolgen macht PHP zu int-Schlüsseln)
     */
    public function findByScanCodes(Tenant $tenant, array $scanCodes, bool $lock): array
    {
        if ($scanCodes === []) {
            return [];
        }
        if ($lock && !$this->pdo->inTransaction()) {
            throw new \LogicException('Sperren nur innerhalb einer Transaktion.');
        }

        $in = implode(', ', array_fill(0, count($scanCodes), '?'));
        if ($lock) {
            $this->pdo->prepare('SELECT id FROM fe_devices WHERE tenant_id = ? AND scan_code_key IN (' . $in . ') FOR UPDATE')
                ->execute([$tenant->id, ...$scanCodes]);
        }
        [$visible, $visibleParams] = $this->visibility->sql('d');
        $stmt = $this->pdo->prepare(
            self::SELECT . self::FROM . $visible . ' AND d.scan_code_key IN (' . $in . ')' . ($lock ? ' LOCK IN SHARE MODE' : ''),
        );
        $stmt->execute([$tenant->id, ...$visibleParams, ...$scanCodes]);

        $devices = [];
        foreach ($stmt->fetchAll() as $row) {
            $devices[(string) $row['scan_code']] = self::hydrate($row);
        }

        return $devices;
    }

    /**
     * Legt ein Gerät an und schreibt das Ereignis created.
     *
     * @param int $userId Konto der Stadt, das anlegt
     *
     * @throws InvalidDeviceValueException          Standort oder Gerätetyp unbekannt oder fremd
     * @throws DeviceRuleViolationException         Standort gesperrt, Gerätetyp deaktiviert
     * @throws DuplicateDeviceIdentifierException
     * @throws DuplicateDeviceScanCodeException
     */
    public function create(Tenant $tenant, int $userId, NewDevice $device, ?string $comment): Device
    {
        return $this->transaction(function () use ($tenant, $userId, $device, $comment): int {
            $this->lockActiveLocation($tenant, $device->locationId);
            $this->lockActiveDeviceType($tenant, $device->deviceTypeId);
            $features = new DeviceFeatureStore($this->pdo);
            $features->lock($tenant, $device->deviceTypeId, $device->specIds, []);

            try {
                $this->pdo->prepare(
                    'INSERT INTO fe_devices (tenant_id, identifier, scan_code, device_type_id, spec_id, location_id, status, serial_number,'
                    . ' manufacturer, model, procured_on, next_inspection_due, note, version, state_changed_at, state_version,'
                    . ' created_at, updated_at)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(), 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                )->execute([
                    $tenant->id,
                    $device->identifier->value,
                    $device->scanCode?->value,
                    $device->deviceTypeId,
                    DeviceFeatureStore::primary($device->specIds),
                    $device->locationId,
                    $device->status->value,
                    $device->serialNumber,
                    $device->manufacturer,
                    $device->model,
                    $device->procuredOn?->value,
                    $device->nextInspectionDue?->value,
                    $device->note,
                ]);
            } catch (\PDOException $e) {
                throw match (self::duplicateIndex($e)) {
                    DeviceField::Identifier => DuplicateDeviceIdentifierException::forIdentifier($device->identifier),
                    DeviceField::ScanCode => DuplicateDeviceScanCodeException::forScanCode($device->scanCode ?? throw new \LogicException('Scan-Code fehlt.')),
                    default => $e,
                };
            }
            $id = (int) $this->pdo->lastInsertId();
            $features->insert($tenant, [$id => [$device->deviceTypeId, $device->specIds]]);

            new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel)->created($tenant, $id, $userId, $device->locationId, $device->status, $comment);

            return $id;
        }, $tenant);
    }

    /**
     * Ändert Stammdaten: je Feld, dessen Wert sich wirklich ändert (binär verglichen, „ma-01“ →
     * „MA-01“ zählt), ein Ereignis field_changed mit demselben Kommentar; die Version steigt einmal.
     * Ändert sich nichts, bleibt alles unverändert (auch die Version).
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException
     * @throws DeviceRuleViolationException       ausgesondert, Gerätetyp deaktiviert
     * @throws InvalidDeviceValueException        Gerätetyp unbekannt oder fremd
     * @throws DuplicateDeviceIdentifierException
     * @throws DuplicateDeviceScanCodeException
     */
    public function updateFields(Tenant $tenant, int $userId, int $id, int $expectedVersion, DeviceChanges $changes, ?string $comment): Device
    {
        return $this->transaction(function () use ($tenant, $userId, $id, $expectedVersion, $changes, $comment): int {
            $current = $this->lockForChange($tenant, $id, $expectedVersion);
            if ($current->isRetired()) {
                throw DeviceRuleViolationException::deviceRetired($current->identifier);
            }

            /** @var array<string, array{?string, ?string, int|string|null}> $changed Feld => [alt, neu, Spaltenwert] */
            $changed = [];
            $typeId = $changes->has(DeviceField::DeviceType) ? (int) $changes->deviceTypeId() : $current->deviceTypeId;
            // Merkmale: gewünschte IDs (null = unverändert); gleiche Namen an einem anderen Typ: nur speichern,
            // kein Eintrag (alt = neu).
            $specIds = $changes->has(DeviceField::Spec) ? $changes->specIds() : null;
            $silentSpec = false;
            foreach (DeviceField::cases() as $field) {
                if (!$changes->has($field)) {
                    continue;
                }
                [$new, $column] = match ($field) {
                    DeviceField::Identifier => [$changes->identifier()?->value, $changes->identifier()?->value],
                    DeviceField::ScanCode => [$changes->scanCode()?->value, $changes->scanCode()?->value],
                    DeviceField::DeviceType => $this->newDeviceType($tenant, $current, (int) $changes->deviceTypeId()),
                    DeviceField::Spec => $this->newFeatures($tenant, $current, $typeId, $changes->specIds()),
                    DeviceField::AssignedTo => $this->newAssignee($tenant, $current, $typeId, $changes->assignedTo()),
                    DeviceField::ProcuredOn => [$changes->procuredOn()?->value, $changes->procuredOn()?->value],
                    default => [$changes->text($field), $changes->text($field)],
                };
                $old = $current->fieldText($field);
                if ($old !== $new) {
                    $changed[$field->value] = [$old, $new, $column];
                } elseif ($field === DeviceField::Spec && ($specIds !== $current->featureIds() || $column !== $current->specId)) {
                    $silentSpec = true;
                }
            }
            // Anderer Typ ohne Angabe der Merkmale: die bisherigen passen nicht mehr und werden entfernt.
            if ($typeId !== $current->deviceTypeId && !$changes->has(DeviceField::Spec)) {
                $specIds = [];
                if ($current->features !== [] || $current->specId !== null) {
                    $changed[DeviceField::Spec->value] = [$current->fieldText(DeviceField::Spec), null, null];
                }
            }
            // Anderer Typ: eine Zuordnung endet (je Konto und Typ höchstens eine; Maskenverwaltung, M3).
            if ($typeId !== $current->deviceTypeId && !$changes->has(DeviceField::AssignedTo) && $current->assignedToId !== null) {
                $changed[DeviceField::AssignedTo->value] = [$current->assignedToName, null, null];
            }
            // Neues Konto: dessen bisherige Ausrüstung desselben Typs verliert die Zuordnung (der Admin ersetzt sie).
            $assignee = $changed[DeviceField::AssignedTo->value][2] ?? null;
            if (is_int($assignee)) {
                $other = $this->lockAssigned($tenant, $assignee, $typeId, $id);
                if ($other !== null) {
                    $this->endAssignment($tenant, $userId, $other, sprintf('Zuordnung an %s übernommen.', $current->identifier->value));
                }
            }
            if ($changed === [] && !$silentSpec) {
                return $id;
            }

            $columns = array_column($changed, 2);
            $set = array_map(static fn (string $f): string => self::COLUMNS[$f] . ' = ?', array_keys($changed));
            if ($silentSpec) {
                $set[] = 'spec_id = ?';
                $columns[] = DeviceFeatureStore::primary($specIds ?? []);
            }
            try {
                $this->pdo->prepare('UPDATE fe_devices SET ' . implode(', ', $set) . ', version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
                    ->execute([...$columns, $id, $tenant->id]);
            } catch (\PDOException $e) {
                $identifier = $changes->identifier();
                $scanCode = $changes->scanCode();
                throw match (self::duplicateIndex($e)) {
                    DeviceField::Identifier => $identifier === null ? $e : DuplicateDeviceIdentifierException::forIdentifier($identifier),
                    DeviceField::ScanCode => $scanCode === null ? $e : DuplicateDeviceScanCodeException::forScanCode($scanCode),
                    default => $e,
                };
            }
            if ($specIds !== null && ($silentSpec || isset($changed[DeviceField::Spec->value]))) {
                new DeviceFeatureStore($this->pdo)->replace($tenant, $id, $typeId, $specIds);
            }

            $events = new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel);
            foreach ($changed as $field => [$old, $new]) {
                $events->fieldChanged($tenant, $id, $userId, DeviceField::from($field), $old, $new, $comment);
            }

            return $id;
        }, $tenant);
    }

    /**
     * Setzt (oder entfernt mit null) die nächste fällige Prüfung; Ereignis due_changed. Ändert sich
     * nichts, bleibt alles unverändert (auch die Version).
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException
     * @throws DeviceRuleViolationException   ausgesondert
     */
    public function setInspectionDue(Tenant $tenant, int $userId, int $id, int $expectedVersion, ?DeviceDate $due, ?string $comment): Device
    {
        return $this->transaction(function () use ($tenant, $userId, $id, $expectedVersion, $due, $comment): int {
            $current = $this->lockForChange($tenant, $id, $expectedVersion);
            if ($current->isRetired()) {
                throw DeviceRuleViolationException::deviceRetired($current->identifier);
            }
            if ($current->nextInspectionDue?->value === $due?->value) {
                return $id;
            }

            $this->pdo->prepare('UPDATE fe_devices SET next_inspection_due = ?, version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
                ->execute([$due?->value, $id, $tenant->id]);
            new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel)->dueChanged($tenant, $id, $userId, $current->nextInspectionDue, $due, $comment);

            return $id;
        }, $tenant);
    }

    /**
     * Bucht um und/oder ändert den Status (nie auf ausgesondert): ein Ereignis state_changed mit den
     * Paaren, die sich ändern; die Version steigt einmal. Gleicher Standort bzw. Status wird
     * ignoriert; ändert sich nichts, bleibt alles unverändert (auch die Version). Der Ziel-Standort
     * wird nur bei einem Wechsel gelesen (LOCK IN SHARE MODE) und muss aktiv sein.
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException
     * @throws DeviceRuleViolationException   ausgesondert, Ziel-Standort gesperrt
     * @throws InvalidDeviceValueException    Ziel-Standort unbekannt oder fremd
     */
    public function changeState(Tenant $tenant, int $userId, int $id, int $expectedVersion, DeviceStateChange $change, ?string $comment): Device
    {
        return $this->book($tenant, $userId, $id, $expectedVersion, $change, $comment)->device;
    }

    /**
     * Buchung (POST devices/{id}/state) wie changeState(), mit Ergebnis. Mit client_ref wird in
     * derselben Transaktion die Quittung gespeichert (fe_device_bookings); ist sie gleichzeitig
     * vergeben, wird alles zurückgerollt (DuplicateClientRefException, der Aufrufer wiederholt das
     * gespeicherte Ergebnis).
     *
     * Offline-Buchung (mit Aktionszeit, siehe offline()): statt 409 ein Ergebnis, damit das Handy
     * die Buchung aus der Warteschlange nehmen kann.
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException nur ohne Aktionszeit
     * @throws DeviceRuleViolationException   ausgesondert, Ziel-Standort gesperrt (nur ohne Aktionszeit)
     * @throws InvalidDeviceValueException    Ziel-Standort unbekannt oder fremd
     * @throws DuplicateClientRefException
     */
    public function book(Tenant $tenant, int $userId, int $id, int $expectedVersion, DeviceStateChange $change, ?string $comment, ?BookingRequest $booking = null): BookingResult
    {
        /** @var array{BookingOutcome, ?BookingReason, ?int, ?int} $result */
        $result = $this->atomically(function () use ($tenant, $userId, $id, $expectedVersion, $change, $comment, $booking): array {
            $before = null;
            $below = null;
            if ($booking?->occurredAt !== null) {
                $current = $this->lockDevice($tenant, $id);
                $before = $this->stateSnapshot($tenant, $current);
                [$outcome, $reason, $eventId, $below] = $this->offline($tenant, $userId, $current, $expectedVersion, $change, $comment, $booking->occurredAt);
            } else {
                $current = $this->lockForChange($tenant, $id, $expectedVersion);
                $before = $change->stock === StockMode::Override ? $this->stateSnapshot($tenant, $current) : null;
                [$outcome, $reason, $eventId, $below] = $this->online($tenant, $userId, $current, $change, $comment);
            }

            if ($booking?->clientRef === null) {
                return [$outcome, $reason, $eventId, null];
            }
            $bookingId = new DeviceBookingRepository($this->pdo)->insert(
                $tenant, $booking->clientRef, $userId, $id, $booking->requestHash, $outcome, $reason, $booking->staleConfirmed, $eventId,
            );

            // Hinweis an die Admins: nur Offline-Buchungen mit besonderem Ergebnis oder nach Rückfrage.
            // Online nur, wenn die Buchung mit stock.override den Sollbestand unterschritten hat (P2.8).
            $kind = NoticeKind::forResult($reason, $booking->staleConfirmed) ?? ($below !== null ? NoticeKind::StockBelowMinimum : null);
            $at = $booking->occurredAt ?? ($below !== null ? ActionTime::fromString(gmdate('Y-m-d\TH:i:s\Z')) : null);
            $noticeId = $kind === null || $at === null || $before === null ? null : new DeviceNoticeRepository($this->pdo, $this->visibility)->create(
                $tenant,
                new NewNotice($kind, $booking->staleConfirmed, $id, $bookingId, $eventId, $userId, $at, $change, $before, $below),
            );

            return [$outcome, $reason, $eventId, $noticeId];
        });

        return new BookingResult(
            // Inzwischen außerhalb des Datenfilters (anderer Vorgang nach dem Commit): wie fremd.
            // Ein Ablauf (Benutzt melden) darf das Gerät aus dem Datenfilter heraus buchen: dann bleibt die Antwort gültig.
            ($change->process ? new self($this->pdo, DeviceVisibility::all(), null, $this->channel) : $this)->find($tenant, $id) ?? throw DeviceNotFoundException::forId($id),
            $result[0],
            $result[1],
            $booking !== null && $booking->staleConfirmed,
            $booking?->clientRef,
            eventId: $result[2],
            noticeId: $result[3],
        );
    }

    /**
     * Buchung ohne Aktionszeit (Version bereits geprüft): wie bisher, Fehler als Ausnahme.
     *
     * @return array{BookingOutcome, ?BookingReason, ?int, ?string} Ergebnis, Grund, Ereignis, unterschrittene Regel (Sollbestand mit stock.override unterschritten)
     *
     * @throws DeviceRuleViolationException ausgesondert, Ziel-Standort gesperrt, Sollbestand unterschritten
     * @throws InvalidDeviceValueException  Ziel-Standort unbekannt oder fremd
     */
    private function online(Tenant $tenant, int $userId, Device $current, DeviceStateChange $change, ?string $comment): array
    {
        if ($current->isRetired()) {
            throw DeviceRuleViolationException::retiredNotMovable($current->identifier);
        }

        $locationId = $change->locationId ?? $current->locationId;
        $status = $change->status ?? $current->status;
        if ($locationId === $current->locationId && $status === $current->status) {
            return [BookingOutcome::Unchanged, null, null, null];
        }
        if ($locationId !== $current->locationId) {
            $this->lockActiveLocation($tenant, $locationId, $change->process);
            if ($status === DeviceStatus::Ready) {
                $into = $this->intoTask($tenant, $current->locationId, $locationId);
                if ($into !== null) {
                    throw DeviceRuleViolationException::because($into['task'] === 'workshop' ? self::WORKSHOP_READY_MESSAGE : self::COLLECTION_READY_MESSAGE);
                }
            }
        }

        $below = null;
        if ($change->stock !== StockMode::Skip) {
            $violations = new StockGuard($this->pdo)->violations($tenant, [['device' => $current, 'locationId' => $locationId, 'status' => $status]]);
            if ($violations !== []) {
                if ($change->stock !== StockMode::Override) {
                    throw self::stockBelowMinimum($violations[0], $change->stock === StockMode::Ask);
                }
                $below = $violations[0]->detail();
            }
        }

        $eventId = $this->applyState($tenant, $userId, $current, $locationId, $status, [], $comment, swapId: $change->swapId, action: $change->action);
        if ($change->inTransaction !== null) {
            ($change->inTransaction)($current);
        }

        return [BookingOutcome::Applied, null, $eventId, $below];
    }

    /**
     * Offline-Buchung mit Aktionszeit („der Letzte gewinnt“ nach dem gemeinsamen Stand von Standort
     * und Status, state_changed_at):
     * - ausgesondert: nicht übernommen (nur Historie, retired);
     * - Version veraltet und der Stand hat sich seit der Version des Handys geändert
     *   (state_version > erwartete Version): Aktionszeit nicht jünger als state_changed_at → nur
     *   Historie (older), sonst übernehmen und den anderen Stand überschreiben (overwritten);
     * - sonst (Version aktuell oder nur andere Änderungen dazwischen): buchen wie online;
     * - neuer Standort gesperrt: nicht übernommen (location_locked); unbekannt oder fremd: Fehler.
     * Übernommen gilt der Stand ab der Aktionszeit.
     *
     * Unterschreitet die übernommene Buchung den Sollbestand, wird sie trotzdem gebucht (P2.9); der Aufrufer legt dazu
     * einen Hinweis an (4. Wert).
     *
     * @return array{BookingOutcome, ?BookingReason, ?int, ?string} Ergebnis, Grund, Ereignis, unterschrittene Regel
     *
     * @throws InvalidDeviceValueException Ziel-Standort unbekannt oder fremd
     */
    private function offline(Tenant $tenant, int $userId, Device $current, int $expectedVersion, DeviceStateChange $change, ?string $comment, ActionTime $occurredAt): array
    {
        $events = new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel);
        $notApplied = function (NotAppliedReason $reason) use ($tenant, $userId, $current, $change, $comment, $occurredAt, $events): array {
            $events->stateNotApplied($tenant, $current->id, $userId, $change->locationId, $change->status, $reason, $occurredAt, $comment);
            $outcome = $reason === NotAppliedReason::Older ? BookingOutcome::HistoryOnly : BookingOutcome::NotApplied;

            return [$outcome, BookingReason::notApplied($reason), (int) $this->pdo->lastInsertId(), null];
        };

        if ($current->isRetired()) {
            return $notApplied(NotAppliedReason::Retired);
        }

        $stateVersion = $current->stateVersion ?? $current->version;
        $unchangedSince = $expectedVersion < $current->version && $stateVersion <= $expectedVersion;
        $conflict = $current->version !== $expectedVersion && !$unchangedSince;
        if ($conflict && $occurredAt->value <= ($current->stateChangedAt ?? $current->updatedAt)) {
            return $notApplied(NotAppliedReason::Older);
        }

        $locationId = $change->locationId ?? $current->locationId;
        $status = $change->status ?? $current->status;
        // Offline gebucht: „Wirklichkeit gewinnt“, aber in der Werkstatt (01.12.2026) und in der Sammelstelle (04.12.2026)
        // ist nichts einsatzbereit: Werkstatt → in Wartung, Sammelstelle → benutzt (nimmt sie nur Defekte an: defekt).
        if ($status === DeviceStatus::Ready && $locationId !== $current->locationId) {
            $into = $this->intoTask($tenant, $current->locationId, $locationId);
            if ($into !== null) {
                $status = match (true) {
                    $into['task'] === 'workshop' => DeviceStatus::Maintenance,
                    $into['accepts'] === 'defective' => DeviceStatus::Defective,
                    default => DeviceStatus::Used,
                };
            }
        }
        if ($locationId === $current->locationId && $status === $current->status) {
            return [BookingOutcome::Unchanged, null, null, null];
        }
        if ($locationId !== $current->locationId) {
            $location = $this->lockLocation($tenant, $locationId, $change->process)
                ?? throw new InvalidDeviceValueException('Der Standort wurde nicht gefunden.');
            if ((int) $location['active'] !== 1) {
                return $notApplied(NotAppliedReason::LocationLocked);
            }
        }

        $below = null;
        if ($change->stock !== StockMode::Skip) {
            $violations = new StockGuard($this->pdo)->violations($tenant, [['device' => $current, 'locationId' => $locationId, 'status' => $status]]);
            $below = $violations === [] ? null : $violations[0]->detail();
        }
        $eventId = $this->applyState($tenant, $userId, $current, $locationId, $status, [], $comment, $occurredAt);

        return [BookingOutcome::Applied, $conflict ? BookingReason::Overwritten : null, $eventId, $below];
    }

    /**
     * Tausch (P2.8): $out geht heraus (Ziel und Status laut $outChange), $in kommt an dessen bisherigen
     * Standort. Beides oder nichts in EINER Transaktion; beide Buchungen tragen dieselbe Kennung
     * (fe_device_events.swap_id). Der Ersatz muss einsatzbereit sein und dieselbe Spezifikation haben (ohne nur
     * gegen ohne); eine Zuordnung an eine Person geht auf den Ersatz über (gleicher Typ, 04.12.2026), ein Ersatz,
     * der einer anderen Person zugeordnet ist, wird abgelehnt. Der Sollbestand wird über beide
     * Buchungen zusammen geprüft (der Ersatz gleicht das Herausgehende aus), $stock wie bei book().
     *
     * Offline (P2.9, $booking mit Aktionszeit): „Wirklichkeit gewinnt“. Keine Versionsprüfung, der Tausch wird
     * gebucht, auch wenn der Ersatz inzwischen nicht mehr einsatzbereit oder anders gebucht war
     * (Hinweis swap_replacement_moved) oder der Sollbestand dadurch unterschritten wird (Hinweis
     * stock_below_minimum); abgelehnt wird nur bei ausgesonderter Ausrüstung oder gesperrtem Ziel (409). Mit
     * client_ref wird die Quittung (am ausgehenden Gerät) in derselben Transaktion gespeichert.
     *
     * @return array{Device, Device, string, ?int, ?int} Gerät heraus, Ersatz (je Stand danach), Kennung des Tauschs,
     *                                                    ID des Ereignisses (heraus bzw. Ersatz), ID des Hinweises
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException nur online
     * @throws DeviceRuleViolationException   ausgesondert, Ersatz nicht einsatzbereit (online), Ziel gesperrt, Sollbestand (online)
     * @throws InvalidDeviceValueException    dasselbe Gerät zweimal, Ziel unbekannt
     * @throws DuplicateClientRefException
     */
    public function swap(Tenant $tenant, int $userId, int $outId, int $outVersion, int $inId, int $inVersion, DeviceStateChange $outChange, ?string $comment, StockMode $stock, ?BookingRequest $booking = null): array
    {
        if ($outId === $inId) {
            throw new InvalidDeviceValueException('Die Ausrüstung kann nicht gegen sich selbst getauscht werden.');
        }
        $swapId = bin2hex(random_bytes(16));
        $offline = $booking?->occurredAt !== null;
        /** @var array{?int, ?int} $ids Ereignis, Hinweis */
        $ids = $this->atomically(function () use ($tenant, $userId, $outId, $outVersion, $inId, $inVersion, $outChange, $comment, $stock, $swapId, $booking, $offline): array {
            // Gesperrt wird immer in der Reihenfolge der IDs (keine Verklemmung bei gegenläufigen Tauschen).
            $versions = [$outId => $outVersion, $inId => $inVersion];
            ksort($versions);
            $locked = [];
            foreach ($versions as $id => $version) {
                $locked[$id] = $offline ? $this->lockDevice($tenant, $id) : $this->lockForChange($tenant, $id, $version);
            }
            $out = $locked[$outId];
            $in = $locked[$inId];
            foreach ([$out, $in] as $device) {
                if ($device->isRetired()) {
                    throw DeviceRuleViolationException::retiredNotMovable($device->identifier);
                }
            }
            $replacementProblem = null;
            // Merkmale (Sammeltausch 04.12.2026, Tauschregeln 09.12.2026): jedes Merkmal beider muss seine Regel
            // erfüllen (z. B. gelb nur gegen gelb). Offline wird trotzdem gebucht, mit Hinweis.
            $specProblem = self::specMismatch($out, $in);
            if ($specProblem !== null) {
                if (!$offline) {
                    throw DeviceRuleViolationException::because($specProblem);
                }
                $replacementProblem = rtrim($specProblem, '.');
            }
            // Zuordnung an eine Person geht auf den Ersatz über (F5), nur bei gleichem Typ. Ein Ersatz, der einer
            // anderen Person zugeordnet ist, taugt nicht (online 409, offline ohne Übergabe mit Hinweis).
            $transfer = $out->assignedToId !== null && $in->deviceTypeId === $out->deviceTypeId ? $out->assignedToId : null;
            if ($in->assignedToId !== null && $in->assignedToId !== $transfer) {
                $text = sprintf('%s ist %s zugeordnet und kann nicht als Ersatz dienen.', $in->identifier->value, (string) $in->assignedToName);
                if (!$offline) {
                    throw DeviceRuleViolationException::because($text);
                }
                $replacementProblem ??= rtrim($text, '.');
                $transfer = null;
            }
            if ($in->status !== DeviceStatus::Ready) {
                if (!$offline) {
                    throw DeviceRuleViolationException::because(sprintf('%s ist nicht einsatzbereit und kann nicht als Ersatz dienen.', $in->identifier->value));
                }
                $replacementProblem = sprintf('Ersatz %s war inzwischen nicht mehr einsatzbereit (%s)', $in->identifier->value, $in->status->label());
            } elseif ($offline && $in->version !== $inVersion && ($in->stateVersion ?? $in->version) > $inVersion) {
                $replacementProblem = sprintf('Ersatz %s war inzwischen anders gebucht (%s)', $in->identifier->value, $in->locationPath());
            }

            $outLocation = $outChange->locationId ?? $out->locationId;
            $outStatus = $outChange->status ?? $out->status;
            $inLocation = $out->locationId;
            if ($outLocation !== $out->locationId) {
                $this->lockActiveLocation($tenant, $outLocation, $outChange->process);
            }
            if ($inLocation !== $in->locationId) {
                $this->lockActiveLocation($tenant, $inLocation);
            }

            $below = null;
            if ($stock !== StockMode::Skip) {
                $violations = new StockGuard($this->pdo)->violations($tenant, [
                    ['device' => $out, 'locationId' => $outLocation, 'status' => $outStatus],
                    ['device' => $in, 'locationId' => $inLocation, 'status' => $in->status],
                ]);
                if ($violations !== []) {
                    if (!$offline && $stock !== StockMode::Override) {
                        throw self::stockBelowMinimum($violations[0], $stock === StockMode::Ask);
                    }
                    $below = $violations[0]->detail();
                }
            }

            $before = $booking?->clientRef !== null ? $this->stateSnapshot($tenant, $out) : null;
            $occurredAt = $booking?->occurredAt;
            $outEvent = null;
            $inEvent = null;
            $outFields = $transfer !== null && $outStatus !== DeviceStatus::Used && $outStatus !== DeviceStatus::Defective
                ? [DeviceField::AssignedTo->value => [$out->assignedToName, null, null]]
                : [];
            if ($outLocation !== $out->locationId || $outStatus !== $out->status) {
                $outEvent = $this->applyState($tenant, $userId, $out, $outLocation, $outStatus, $outFields, $comment, $occurredAt, swapId: $swapId);
            } elseif ($outFields !== []) {
                $this->endAssignment($tenant, $userId, $out, $comment);
            }
            if ($inLocation !== $in->locationId) {
                $inEvent = $this->applyState($tenant, $userId, $in, $inLocation, $in->status, [], $comment, $occurredAt, swapId: $swapId);
            }
            if ($transfer !== null && $in->assignedToId !== $transfer) {
                $this->pdo->prepare('UPDATE fe_devices SET assigned_to = ?, version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
                    ->execute([$transfer, $in->id, $tenant->id]);
                new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel)
                    ->fieldChanged($tenant, $in->id, $userId, DeviceField::AssignedTo, null, $out->assignedToName, sprintf('Zuordnung von %s übernommen (Tausch).', $out->identifier->value));
            }
            $eventId = $outEvent ?? $inEvent;
            if ($booking?->clientRef === null || $before === null) {
                return [$eventId, null];
            }

            $bookingId = new DeviceBookingRepository($this->pdo)->insert(
                $tenant, $booking->clientRef, $userId, $outId, $booking->requestHash, BookingOutcome::Applied, null, $booking->staleConfirmed, $eventId,
            );
            $kind = NoticeKind::forResult(null, $booking->staleConfirmed)
                ?? ($replacementProblem !== null ? NoticeKind::SwapReplacementMoved : ($below !== null ? NoticeKind::StockBelowMinimum : null));
            $noticeId = $kind === null ? null : new DeviceNoticeRepository($this->pdo, $this->visibility)->create(
                $tenant,
                new NewNotice(
                    $kind,
                    $booking->staleConfirmed,
                    $outId,
                    $bookingId,
                    $eventId,
                    $userId,
                    $occurredAt ?? ActionTime::fromString(gmdate('Y-m-d\TH:i:s\Z')),
                    $outChange,
                    $before,
                    $replacementProblem ?? $below,
                ),
            );

            return [$eventId, $noticeId];
        });

        [$out, $in] = $this->swapPair($tenant, $outId, $inId);

        return [$out, $in, $swapId, $ids[0], $ids[1]];
    }

    /**
     * Passt der Ersatz nach den Tauschregeln der Merkmale zur herausgehenden Ausrüstung? null = ja, sonst die Meldung.
     */
    public static function specMismatch(Device $out, Device $in): ?string
    {
        $feature = DeviceFeature::swapMismatch($out->features, $in->features);
        if ($feature === null) {
            return null;
        }

        return sprintf(
            '%s (%s) lässt sich nicht durch %s (%s) ersetzen: %s',
            $out->identifier->value,
            DeviceFeature::text($out->features) ?? 'ohne Merkmale',
            $in->identifier->value,
            DeviceFeature::text($in->features) ?? 'ohne Merkmale',
            $feature->swapRule === SwapRule::Keep
                ? sprintf('Der Ersatz muss auch „%s“ haben.', $feature->name)
                : sprintf('Beim Merkmal „%s“ müssen beide gleich sein.', $feature->name),
        );
    }

    /**
     * Kennung des Tauschs, zu dem ein Ereignis gehört (null: kein Tausch).
     */
    public function swapIdOfEvent(Tenant $tenant, int $eventId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT swap_id FROM fe_device_events WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$eventId, $tenant->id]);
        $value = $stmt->fetchColumn();

        return is_string($value) ? $value : null;
    }

    /**
     * Beide Geräte eines Tauschs mit aktuellem Stand; das ausgehende darf aus dem Datenfilter gefallen sein (Ziel
     * gibt der Ablauf vor, G4).
     *
     * @return array{Device, Device}
     *
     * @throws DeviceNotFoundException
     */
    public function swapPair(Tenant $tenant, int $outId, int $inId): array
    {
        $all = new self($this->pdo, DeviceVisibility::all(), null, $this->channel);

        return [
            $all->find($tenant, $outId) ?? throw DeviceNotFoundException::forId($outId),
            $all->find($tenant, $inId) ?? throw DeviceNotFoundException::forId($inId),
        ];
    }

    private static function stockBelowMinimum(StockViolation $violation, bool $canOverride): DeviceRuleViolationException
    {
        return DeviceRuleViolationException::because($violation->message(), ['stock' => [...$violation->toArray(), 'can_override' => $canOverride]]);
    }

    public function stateSnapshot(Tenant $tenant, Device $device): DeviceStateSnapshot
    {
        $stmt = $this->pdo->prepare(
            "SELECT user_id FROM fe_device_events WHERE tenant_id = ? AND device_id = ? AND applied = 1"
            . " AND event_type IN ('created', 'imported', 'state_changed') ORDER BY id DESC LIMIT 1",
        );
        $stmt->execute([$tenant->id, $device->id]);
        $userId = $stmt->fetchColumn();

        return new DeviceStateSnapshot(
            $device->locationId,
            $device->status,
            $device->stateChangedAt ?? $device->updatedAt,
            $userId === false || $userId === null ? null : (int) $userId,
        );
    }

    /**
     * Sondert ein Gerät aus (Status retired, Ereignis state_changed). Standort und Prüfdatum bleiben
     * gespeichert; die Kennung wird frei (identifier_key NULL).
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException
     * @throws DeviceRuleViolationException   bereits ausgesondert
     */
    public function retire(Tenant $tenant, int $userId, int $id, int $expectedVersion, ?string $comment): Device
    {
        return $this->transaction(function () use ($tenant, $userId, $id, $expectedVersion, $comment): int {
            $current = $this->lockForChange($tenant, $id, $expectedVersion);
            if ($current->isRetired()) {
                throw DeviceRuleViolationException::alreadyRetired($current->identifier);
            }
            $this->applyState($tenant, $userId, $current, $current->locationId, DeviceStatus::Retired, [], $comment);

            return $id;
        }, $tenant);
    }

    /**
     * Rückgabe ohne Anmeldung (Phase 2, P2.6): bucht eine verliehene Ausrüstung in den Standort mit der
     * Aufgabe „Rückgabe“ und setzt optional den Zustand (Status). Das Ereignis hat kein Konto, sondern den
     * Namen des Überbringers. Der Ablauf gibt das Ziel vor (außerhalb jedes Datenfilters); $inTransaction
     * prüft und schließt den Verleih in derselben Transaktion (Fehler rollt alles zurück).
     *
     * @param \Closure(Device): void $inTransaction
     *
     * @throws DeviceNotFoundException
     * @throws DeviceRuleViolationException ausgesondert, Ziel gesperrt, nicht verliehen
     * @throws InvalidDeviceValueException  Ziel unbekannt
     */
    public function returnLoaned(Tenant $tenant, int $id, int $locationId, ?DeviceStatus $status, string $actorName, ?string $comment, \Closure $inTransaction): Device
    {
        return $this->transaction(function () use ($tenant, $id, $locationId, $status, $actorName, $comment, $inTransaction): int {
            $current = $this->lockDevice($tenant, $id);
            if ($current->isRetired()) {
                throw DeviceRuleViolationException::retiredNotMovable($current->identifier);
            }
            $this->lockActiveLocation($tenant, $locationId, true);
            $inTransaction($current);
            $this->applyState($tenant, null, $current, $locationId, $status ?? $current->status, [], $comment, null, $actorName);

            return $id;
        }, $tenant);
    }

    /**
     * Nimmt ein ausgesondertes Gerät wieder auf: neuer Status; Standort (angegeben oder bisheriger)
     * und Gerätetyp (angegeben oder bisheriger) werden mit LOCK IN SHARE MODE gelesen und müssen
     * aktiv sein. Optional neue Kennung, neuer oder kein Scan-Code bzw. neuer Gerätetyp: je geändertem
     * Feld ein Ereignis field_changed, danach state_changed (alle mit demselben Kommentar); die
     * Version steigt einmal. Gleiche Werte werden ignoriert. Ist die Kennung oder der Scan-Code
     * inzwischen vergeben, entscheidet der UNIQUE-Index (Fehler 1062).
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException
     * @throws DeviceRuleViolationException       nicht ausgesondert, Standort gesperrt, Gerätetyp deaktiviert
     * @throws InvalidDeviceValueException        Standort oder Gerätetyp unbekannt oder fremd
     * @throws DuplicateDeviceIdentifierException
     * @throws DuplicateDeviceScanCodeException
     */
    public function reinstate(Tenant $tenant, int $userId, int $id, int $expectedVersion, DeviceReinstatement $reinstatement, ?string $comment): Device
    {
        return $this->transaction(function () use ($tenant, $userId, $id, $expectedVersion, $reinstatement, $comment): int {
            $current = $this->lockForChange($tenant, $id, $expectedVersion);
            if (!$current->isRetired()) {
                throw DeviceRuleViolationException::notRetired($current->identifier);
            }

            $locationId = $reinstatement->locationId ?? $current->locationId;
            if ($locationId !== $current->locationId) {
                $this->lockActiveLocation($tenant, $locationId);
            } else {
                $location = $this->lockLocation($tenant, $locationId) ?? throw new \LogicException('Standort des Geräts fehlt.');
                if ((int) $location['active'] !== 1) {
                    throw DeviceRuleViolationException::reinstateLocationLocked(LocationName::fromString((string) $location['name']));
                }
            }

            /** @var array<string, array{?string, ?string, int|string|null}> $changed Feld => [alt, neu, Spaltenwert] */
            $changed = [];
            $identifier = $reinstatement->identifier;
            if ($identifier !== null && $identifier->value !== $current->identifier->value) {
                $changed[DeviceField::Identifier->value] = [$current->identifier->value, $identifier->value, $identifier->value];
            }
            $scanCode = $reinstatement->hasScanCode ? $reinstatement->scanCode : $current->scanCode;
            if ($scanCode?->value !== $current->scanCode?->value) {
                $changed[DeviceField::ScanCode->value] = [$current->scanCode?->value, $scanCode?->value, $scanCode?->value];
            }
            $typeId = $reinstatement->deviceTypeId ?? $current->deviceTypeId;
            if ($typeId !== $current->deviceTypeId) {
                $changed[DeviceField::DeviceType->value] = [$current->deviceTypeName, $this->lockActiveDeviceType($tenant, $typeId), $typeId];
                if ($current->features !== [] || $current->specId !== null) {
                    $changed[DeviceField::Spec->value] = [$current->fieldText(DeviceField::Spec), null, null];
                }
            } else {
                [$typeName, $active] = $this->lockDeviceType($tenant, $typeId);
                if (!$active) {
                    throw DeviceRuleViolationException::reinstateDeviceTypeInactive(DeviceTypeName::fromString($typeName));
                }
            }

            try {
                $this->applyState($tenant, $userId, $current, $locationId, $reinstatement->status, $changed, $comment);
            } catch (\PDOException $e) {
                throw match (self::duplicateIndex($e)) {
                    DeviceField::Identifier => $identifier !== null && isset($changed[DeviceField::Identifier->value])
                        ? DuplicateDeviceIdentifierException::forIdentifier($identifier)
                        : DuplicateDeviceIdentifierException::onReinstatement($current->identifier),
                    DeviceField::ScanCode => isset($changed[DeviceField::ScanCode->value])
                        ? DuplicateDeviceScanCodeException::forScanCode($scanCode ?? throw new \LogicException('Scan-Code fehlt.'))
                        : DuplicateDeviceScanCodeException::onReinstatement($current->scanCode ?? throw new \LogicException('Scan-Code fehlt.')),
                    default => $e,
                };
            }

            return $id;
        }, $tenant);
    }

    /**
     * Zugeordnete Ausrüstung (Maskenverwaltung, M3; Übersicht „Zuordnungen“), sichtbare, nach Konto und Nummer;
     * optional nur eines Typs bzw. einer Spezifikation.
     *
     * @return list<Device>
     */
    public function listAssigned(Tenant $tenant, ?int $deviceTypeId, ?int $specId): array
    {
        [$visible, $visibleParams] = $this->visibility->sql('d');
        $sql = self::SELECT . self::FROM . ' AND d.assigned_to IS NOT NULL' . $visible;
        $params = [$tenant->id, ...$visibleParams];
        if ($deviceTypeId !== null) {
            $sql .= ' AND d.device_type_id = ?';
            $params[] = $deviceTypeId;
        }
        if ($specId !== null) {
            $sql .= ' AND ' . self::HAS_FEATURE;
            $params[] = $specId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY d.assigned_to, NATURAL_SORT_KEY(d.identifier), d.id');
        $stmt->execute($params);

        return array_map(self::hydrate(...), $stmt->fetchAll());
    }

    /**
     * „Mir zuordnen“ (Maskenverwaltung, M3, Aktion device.assign_self): ordnet die Ausrüstung dem eigenen Konto zu.
     * Nur einsatzbereite Ausrüstung eines persönlich zuordenbaren Typs, die niemandem sonst zugeordnet ist; bei einer
     * Spezifikation „nur mit Freigabe“ nur mit Freigabe des Kontos. War dem Konto schon Ausrüstung desselben Typs
     * zugeordnet, wird diese wie „Benutzt melden“ gebucht (Status benutzt, in die Sammelstelle für Benutzte, ohne eine
     * bleibt der Standort; F4) und verliert die Zuordnung. Der Standort der neuen bleibt. Eine Transaktion.
     *
     * @return array{Device, ?Device} [die zugeordnete, die bisherige (null: keine bzw. außerhalb des Datenfilters)]
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException
     * @throws DeviceRuleViolationException   nicht einsatzbereit, nicht zuordenbar, anderem Konto zugeordnet, ohne Freigabe
     */
    public function assignSelf(Tenant $tenant, int $userId, int $id, int $expectedVersion, ?string $comment): array
    {
        [$deviceId, $previousId] = $this->atomically(function () use ($tenant, $userId, $id, $expectedVersion, $comment): array {
            $current = $this->lockForChange($tenant, $id, $expectedVersion);
            if ($current->isRetired()) {
                throw DeviceRuleViolationException::deviceRetired($current->identifier);
            }
            if ($current->assignedToId === $userId) {
                return [$id, null];
            }
            if ($current->assignedToId !== null) {
                throw DeviceRuleViolationException::because(sprintf(
                    '%s ist schon %s zugeordnet. Eine andere Zuordnung setzt der Admin.',
                    $current->identifier->value,
                    (string) $current->assignedToName,
                ));
            }
            if ($current->status !== DeviceStatus::Ready) {
                throw DeviceRuleViolationException::because(sprintf(
                    'Zuordnen lässt sich nur einsatzbereite Ausrüstung; %s ist „%s“.',
                    $current->identifier->value,
                    $current->status->label(),
                ));
            }
            $this->requirePersonal($tenant, $current->deviceTypeId, $current->deviceTypeName);
            $this->requireRelease($tenant, $userId, $current);

            $previous = $this->lockAssigned($tenant, $userId, $current->deviceTypeId, $id);
            if ($previous !== null) {
                $target = new LocationRepository($this->pdo, $this->visibility)->collectionPointForUsed($tenant) ?? $previous->locationId;
                if ($target !== $previous->locationId) {
                    $this->lockActiveLocation($tenant, $target, true);
                }
                $this->applyState($tenant, $userId, $previous, $target, DeviceStatus::Used, [], sprintf('Ersetzt durch %s (Mir zuordnen).', $current->identifier->value));
            }

            $this->pdo->prepare('UPDATE fe_devices SET assigned_to = ?, version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
                ->execute([$userId, $id, $tenant->id]);
            new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel)
                ->fieldChanged($tenant, $id, $userId, DeviceField::AssignedTo, null, $this->userName($tenant, $userId), $comment);

            return [$id, $previous?->id];
        });

        $device = $this->find($tenant, $deviceId) ?? throw DeviceNotFoundException::forId($deviceId);

        return [$device, $previousId === null ? null : $this->find($tenant, $previousId)];
    }

    /**
     * Neues Konto der Zuordnung für updateFields() (Admin): aktives, nicht gesperrtes Konto der Stadt; der Typ muss
     * persönlich zuordenbar und die Ausrüstung weder benutzt noch defekt sein. Ohne Freigabe-Prüfung (der Admin
     * entscheidet).
     *
     * @return array{?string, ?int} [Name für die Historie, Spaltenwert]
     *
     * @throws InvalidDeviceValueException  Konto unbekannt, fremd oder nicht aktiv
     * @throws DeviceRuleViolationException Typ nicht zuordenbar, Ausrüstung benutzt oder defekt
     */
    private function newAssignee(Tenant $tenant, Device $current, int $typeId, ?int $userId): array
    {
        if ($userId === null) {
            return [null, null];
        }
        if ($userId === $current->assignedToId && $typeId === $current->deviceTypeId) {
            return [$current->assignedToName, $userId];
        }
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(NULLIF(display_name, ''), name) AS name FROM fe_users"
            . " WHERE id = ? AND tenant_id = ? AND status = 'active' AND locked_at IS NULL LOCK IN SHARE MODE",
        );
        $stmt->execute([$userId, $tenant->id]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            throw new InvalidDeviceValueException('Das Konto wurde nicht gefunden oder ist nicht aktiv.');
        }
        if (in_array($current->status, [DeviceStatus::Used, DeviceStatus::Defective], true)) {
            throw DeviceRuleViolationException::because(sprintf(
                'Benutzte oder defekte Ausrüstung lässt sich nicht zuordnen; %s ist „%s“.',
                $current->identifier->value,
                $current->status->label(),
            ));
        }
        [$typeName] = $this->lockDeviceType($tenant, $typeId);
        $this->requirePersonal($tenant, $typeId, $typeName);

        return [(string) $name, $userId];
    }

    /**
     * @throws DeviceRuleViolationException der Typ ist nicht persönlich zuordenbar
     */
    private function requirePersonal(Tenant $tenant, int $typeId, string $typeName): void
    {
        $stmt = $this->pdo->prepare('SELECT personal FROM fe_device_types WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$typeId, $tenant->id]);
        if ((int) $stmt->fetchColumn() !== 1) {
            throw DeviceRuleViolationException::because(sprintf('Ausrüstung des Typs „%s“ lässt sich nicht persönlich zuordnen.', $typeName));
        }
    }

    /**
     * Merkmale „nur mit Freigabe“: das Konto braucht die Freigabe für jedes davon (fe_user_spec_releases).
     *
     * @throws DeviceRuleViolationException ohne Freigabe
     */
    private function requireRelease(Tenant $tenant, int $userId, Device $device): void
    {
        $needed = array_values(array_filter($device->features, static fn (DeviceFeature $f): bool => $f->requiresRelease));
        if ($needed === []) {
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT spec_id FROM fe_user_spec_releases WHERE tenant_id = ? AND user_id = ? AND spec_id IN ('
            . implode(', ', array_fill(0, count($needed), '?')) . ')',
        );
        $stmt->execute([$tenant->id, $userId, ...array_map(static fn (DeviceFeature $f): int => $f->id, $needed)]);
        $released = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($needed as $feature) {
            if (!in_array($feature->id, $released, true)) {
                throw DeviceRuleViolationException::because(sprintf(
                    'Für „%s“ fehlt Ihnen die Freigabe. Die Freigabe erteilt der Admin.',
                    $feature->name,
                ));
            }
        }
    }

    /**
     * Sperrt die Ausrüstung dieses Typs, die dem Konto zugeordnet ist (außer $exceptId), und liest sie (ohne Datenfilter
     * gesperrt; gelesen wie immer mit Filter, außerhalb → null, dann bleibt sie wie sie ist).
     */
    private function lockAssigned(Tenant $tenant, int $userId, int $typeId, int $exceptId): ?Device
    {
        $stmt = $this->pdo->prepare('SELECT id FROM fe_devices WHERE tenant_id = ? AND assigned_to = ? AND device_type_id = ? AND id <> ? FOR UPDATE');
        $stmt->execute([$tenant->id, $userId, $typeId, $exceptId]);
        $other = $stmt->fetchColumn();
        if ($other === false) {
            return null;
        }
        $device = $this->find($tenant, (int) $other);
        if ($device === null) {
            // Außerhalb des Datenfilters: die Zuordnung endet trotzdem (je Konto und Typ höchstens eine).
            $this->pdo->prepare('UPDATE fe_devices SET assigned_to = NULL, version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
                ->execute([(int) $other, $tenant->id]);

            return null;
        }
        $this->recorder?->before($device);

        return $device;
    }

    /**
     * Beendet die Zuordnung ohne Änderung von Standort und Status (Version + 1, Ereignis field_changed).
     */
    private function endAssignment(Tenant $tenant, int $userId, Device $device, ?string $comment): void
    {
        $this->pdo->prepare('UPDATE fe_devices SET assigned_to = NULL, version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
            ->execute([$device->id, $tenant->id]);
        new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel)
            ->fieldChanged($tenant, $device->id, $userId, DeviceField::AssignedTo, $device->assignedToName, null, $comment);
    }

    private function userName(Tenant $tenant, int $userId): string
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(NULLIF(display_name, ''), name) FROM fe_users WHERE id = ? AND tenant_id = ?");
        $stmt->execute([$userId, $tenant->id]);

        return (string) $stmt->fetchColumn();
    }

    public const string WORKSHOP_READY_MESSAGE = 'In die Werkstatt kommt Ausrüstung nur „in Wartung“ oder „defekt“. Ist sie fertig, melden Sie das unter „Wartung“ mit „Fertig gewartet“.';

    /**
     * Die Buchung bringt die Ausrüstung IN eine Werkstatt (Standort mit der Aufgabe `workshop` oder eines seiner Fächer,
     * aus einem Standort außerhalb dieser Werkstatt; 01.12.2026). Innerhalb der Werkstatt bleibt „Fertig gewartet“
     * (einsatzbereit, Standort bleibt) erlaubt.
     */
    public const string COLLECTION_READY_MESSAGE = 'In die Sammelstelle kommt Ausrüstung nur „benutzt“, „defekt“ oder „in Wartung“, nicht „einsatzbereit“.';

    /**
     * Die Buchung bringt die Ausrüstung IN eine Werkstatt oder Sammelstelle (Standort der Ebene 1 mit der Aufgabe
     * `workshop` bzw. `collection` oder eines seiner Fächer, aus einem Standort außerhalb dieses Standorts; Werkstatt
     * 01.12.2026, Sammelstelle 04.12.2026, Anmerkungen Phil). Innerhalb bleibt alles erlaubt (z. B. „Fertig gewartet“).
     *
     * @return array{task: 'workshop'|'collection', accepts: ?string}|null
     */
    private function intoTask(Tenant $tenant, int $fromId, int $toId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT l.id, IF(l.task IN ('workshop', 'collection'), l.id, IF(p.task IN ('workshop', 'collection'), p.id, NULL)) AS target,"
            . " IF(l.task IN ('workshop', 'collection'), l.task, p.task) AS task,"
            . " IF(l.task IN ('workshop', 'collection'), l.collection_accepts, p.collection_accepts) AS accepts"
            . ' FROM fe_locations l LEFT JOIN fe_locations p ON p.id = l.parent_id AND p.tenant_id = l.tenant_id'
            . ' WHERE l.tenant_id = ? AND l.id IN (?, ?)',
        );
        $stmt->execute([$tenant->id, $fromId, $toId]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[(int) $row['id']] = $row;
        }
        $to = $rows[$toId] ?? null;
        if ($to === null || $to['target'] === null) {
            return null;
        }
        if (($rows[$fromId]['target'] ?? null) !== null && (int) $rows[$fromId]['target'] === (int) $to['target']) {
            return null;
        }

        return ['task' => $to['task'] === 'workshop' ? 'workshop' : 'collection', 'accepts' => $to['accepts'] === null ? null : (string) $to['accepts']];
    }

    /**
     * Schreibt Standort, Status und ggf. Stammdaten in einem UPDATE (Version + 1), danach je Feld ein
     * Ereignis field_changed und zuletzt state_changed mit den Paaren, die sich ändern. Der Stand gilt
     * ab $occurredAt (Offline-Buchung) bzw. ab jetzt (state_changed_at).
     *
     * @param array<string, array{?string, ?string, int|string|null}> $fields Feld => [alt, neu, Spaltenwert]
     *
     * @return int ID des Ereignisses state_changed
     */
    private function applyState(
        Tenant $tenant,
        ?int $userId,
        Device $current,
        int $locationId,
        DeviceStatus $status,
        array $fields,
        ?string $comment,
        ?ActionTime $occurredAt = null,
        ?string $actorName = null,
        ?string $swapId = null,
        ?EventAction $action = null,
    ): int {
        // Buchung auf einen Leihnehmer (oder eines seiner Fächer) ist ein Verleih (01.12.2026, Variante A, Hattingen):
        // gilt für Umbuchen, Sammelaktionen, Tausch und Offline-Buchungen. „Verleihen“ legt den Eintrag selbst an
        // (action Lent), die Rückgabe ohne Anmeldung bucht nie auf einen Leihnehmer.
        $autoLend = $locationId !== $current->locationId && $userId !== null && $actorName === null && $action !== EventAction::Lent
            && new LoanRepository($this->pdo)->isBorrowerTarget($tenant, $locationId);
        if ($autoLend) {
            $action = EventAction::Lent;
        }
        // Ende der Zuordnung (Maskenverwaltung, M3): benutzt, defekt, ausgesondert oder verliehen.
        if ($current->assignedToId !== null && $userId !== null && !isset($fields[DeviceField::AssignedTo->value])
            && (in_array($status, [DeviceStatus::Used, DeviceStatus::Defective, DeviceStatus::Retired], true) || $action === EventAction::Lent)) {
            $fields[DeviceField::AssignedTo->value] = [$current->assignedToName, null, null];
        }
        $set = implode('', array_map(static fn (string $f): string => ', ' . self::COLUMNS[$f] . ' = ?', array_keys($fields)));
        // state_version vor version: richtig, ob MariaDB die Zuweisungen nacheinander oder gleichzeitig
        // auswertet (SIMULTANEOUS_ASSIGNMENT).
        $this->pdo->prepare('UPDATE fe_devices SET location_id = ?, status = ?' . $set . ', state_changed_at = COALESCE(?, UTC_TIMESTAMP()),'
            . ' state_version = version + 1, version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND tenant_id = ?')
            ->execute([$locationId, $status->value, ...array_column($fields, 2), $occurredAt?->sql(), $current->id, $tenant->id]);
        // Merkmale werden hier nur entfernt (Typwechsel beim Wiederaufnehmen).
        if (array_key_exists(DeviceField::Spec->value, $fields)) {
            new DeviceFeatureStore($this->pdo)->replace($tenant, $current->id, $current->deviceTypeId, []);
        }

        $events = new DeviceEventWriter($this->pdo, recorder: $this->recorder, channel: $this->channel);
        foreach ($fields as $field => [$old, $new]) {
            $events->fieldChanged($tenant, $current->id, $userId, DeviceField::from($field), $old, $new, $comment);
        }
        $moved = $locationId !== $current->locationId;
        $statusChanged = $status !== $current->status;
        $events->stateChanged(
            $tenant,
            $current->id,
            $userId,
            $moved ? $current->locationId : null,
            $moved ? $locationId : null,
            $statusChanged ? $current->status : null,
            $statusChanged ? $status : null,
            $comment,
            $occurredAt,
            $actorName,
            $swapId,
            $action,
        );
        $eventId = (int) $this->pdo->lastInsertId();
        if ($autoLend && $userId !== null) {
            new LoanRepository($this->pdo)->lendByBooking($tenant, $current->id, $locationId, $userId);
        } elseif ($moved && $action !== EventAction::Lent && $actorName === null) {
            // Direkte Umbuchung weg vom Leihnehmer beendet den Verleih (04.12.2026, Wunsch Phil); die Rückgabe ohne
            // Anmeldung ($actorName) und „Verleihen“ schließen ihn selbst.
            new LoanRepository($this->pdo)->close($tenant, $current->id);
        }

        return $eventId;
    }

    /**
     * Sperrt das Gerät (FOR UPDATE) und prüft die Version. Ob das Gerät ausgesondert sein darf,
     * prüft danach die jeweilige Änderung.
     *
     * @throws DeviceNotFoundException
     * @throws DeviceVersionConflictException
     */
    private function lockForChange(Tenant $tenant, int $id, int $expectedVersion): Device
    {
        $current = $this->lockDevice($tenant, $id);
        if ($current->version !== $expectedVersion) {
            throw new DeviceVersionConflictException($current);
        }

        return $current;
    }

    /**
     * Sperrt das Gerät (FOR UPDATE) und liest es danach (erste nicht sperrende Abfrage nach der
     * Sperre: sieht den aktuellen Stand).
     *
     * @throws DeviceNotFoundException
     */
    private function lockDevice(Tenant $tenant, int $id): Device
    {
        $stmt = $this->pdo->prepare('SELECT id FROM fe_devices WHERE id = ? AND tenant_id = ? FOR UPDATE');
        $stmt->execute([$id, $tenant->id]);
        if ($stmt->fetchColumn() === false) {
            throw DeviceNotFoundException::forId($id);
        }

        $current = $this->find($tenant, $id) ?? throw DeviceNotFoundException::forId($id);
        $this->recorder?->before($current);

        return $current;
    }

    /**
     * Neuer Gerätetyp für updateFields(): unverändert → kein Zugriff, sonst aktiv geprüft.
     *
     * @return array{string, int} [Name für die Historie, Spaltenwert]
     */
    private function newDeviceType(Tenant $tenant, Device $current, int $typeId): array
    {
        if ($typeId === $current->deviceTypeId) {
            return [$current->deviceTypeName, $typeId];
        }

        return [$this->lockActiveDeviceType($tenant, $typeId), $typeId];
    }

    /**
     * Neue Merkmale für updateFields(): unverändert (gleicher Typ, gleiche IDs) ohne Zugriff, sonst geprüft
     * (deaktivierte nur, wenn die Ausrüstung sie schon hat).
     *
     * @param list<int> $ids aufsteigend
     *
     * @return array{?string, ?int} [Namen für die Historie, Spaltenwert spec_id]
     */
    private function newFeatures(Tenant $tenant, Device $current, int $typeId, array $ids): array
    {
        if ($ids === $current->featureIds() && $typeId === $current->deviceTypeId) {
            return [$current->fieldText(DeviceField::Spec), DeviceFeatureStore::primary($ids)];
        }
        $keep = $typeId === $current->deviceTypeId ? $current->featureIds() : [];
        $features = new DeviceFeatureStore($this->pdo)->lock($tenant, $typeId, $ids, $keep);

        return [DeviceFeature::text($features), DeviceFeatureStore::primary($ids)];
    }

    /**
     * @return string Name des Gerätetyps
     *
     * @throws InvalidDeviceValueException  unbekannt oder fremd
     * @throws DeviceRuleViolationException deaktiviert
     */
    private function lockActiveDeviceType(Tenant $tenant, int $typeId): string
    {
        [$name, $active] = $this->lockDeviceType($tenant, $typeId);
        if (!$active) {
            throw DeviceRuleViolationException::deviceTypeInactive(DeviceTypeName::fromString($name));
        }

        return $name;
    }

    /**
     * @return array{string, bool} [Name, aktiv]
     *
     * @throws InvalidDeviceValueException unbekannt, fremd oder außerhalb des Datenfilters
     */
    private function lockDeviceType(Tenant $tenant, int $typeId): array
    {
        $stmt = $this->pdo->prepare('SELECT name, active FROM fe_device_types WHERE id = ? AND tenant_id = ? LOCK IN SHARE MODE');
        $stmt->execute([$typeId, $tenant->id]);
        $type = $stmt->fetch();
        if (!is_array($type) || !$this->visibility->allowsDeviceType($typeId)) {
            throw new InvalidDeviceValueException('Der Ausrüstungstyp wurde nicht gefunden.');
        }

        return [(string) $type['name'], (int) $type['active'] === 1];
    }

    /**
     * Ziel-Standort (LOCK IN SHARE MODE), muss aktiv sein.
     *
     * @throws InvalidDeviceValueException  unbekannt oder fremd
     * @throws DeviceRuleViolationException gesperrt
     */
    private function lockActiveLocation(Tenant $tenant, int $locationId, bool $process = false): void
    {
        $location = $this->lockLocation($tenant, $locationId, $process)
            ?? throw new InvalidDeviceValueException('Der Standort wurde nicht gefunden.');
        if ((int) $location['active'] !== 1) {
            throw DeviceRuleViolationException::locationLocked(LocationName::fromString((string) $location['name']));
        }
    }

    /**
     * @return array<string, mixed>|null null: unbekannt, fremd oder außerhalb des Datenfilters
     */
    private function lockLocation(Tenant $tenant, int $locationId, bool $process = false): ?array
    {
        $stmt = $this->pdo->prepare('SELECT name, active FROM fe_locations WHERE id = ? AND tenant_id = ? LOCK IN SHARE MODE');
        $stmt->execute([$locationId, $tenant->id]);
        $row = $stmt->fetch();

        return is_array($row) && ($process || $this->visibility->allowsLocation($locationId)) ? $row : null;
    }

    /**
     * ORDER BY für Liste und Export (nur feste Ausdrücke, nichts aus der Anfrage). Bei Gleichstand
     * natürlich nach Kennung, dann nach ID, beides aufsteigend; ohne Prüfdatum immer am Ende.
     */
    private static function orderBy(DeviceSort $sort, SortDirection $direction): string
    {
        $dir = $direction->sql();
        $primary = match ($sort) {
            DeviceSort::Identifier => "NATURAL_SORT_KEY(d.identifier) {$dir}",
            DeviceSort::DeviceType => "NATURAL_SORT_KEY(t.name) {$dir}",
            DeviceSort::Location => "NATURAL_SORT_KEY(IF(p.id IS NULL, l.name, CONCAT(p.name, ' / ', l.name))) {$dir}",
            DeviceSort::Status => "FIELD(d.status, 'ready', 'maintenance', 'defective', 'used', 'retired') {$dir}",
            DeviceSort::NextInspectionDue => "d.next_inspection_due IS NULL, d.next_inspection_due {$dir}",
        };

        return $sort === DeviceSort::Identifier
            ? "{$primary}, d.id"
            : "{$primary}, NATURAL_SORT_KEY(d.identifier), d.id";
    }

    /**
     * Bedingungen nach FROM: Datenfilter, dann der Filter der Anfrage.
     *
     * @return array{string, list<int|string>} SQL aus diesem Code und Parameter
     */
    private function where(DeviceFilter $filter): array
    {
        [$where, $params] = $this->visibility->sql('d');
        if ($filter->deviceTypeId !== null) {
            $where .= ' AND d.device_type_id = ?';
            $params[] = $filter->deviceTypeId;
        }
        if ($filter->locationId !== null) {
            $where .= $filter->includeSublocations ? ' AND (d.location_id = ? OR l.parent_id = ?)' : ' AND d.location_id = ?';
            array_push($params, ...array_fill(0, $filter->includeSublocations ? 2 : 1, $filter->locationId));
        }
        if ($filter->statuses !== []) {
            $where .= ' AND d.status IN (' . implode(', ', array_fill(0, count($filter->statuses), '?')) . ')';
            array_push($params, ...array_map(static fn (DeviceStatus $s): string => $s->value, $filter->statuses));
        } elseif (!$filter->includeRetired) {
            $where .= " AND d.status <> 'retired'";
        }
        if ($filter->search !== null) {
            // scan_code ist binär; die Suche bleibt wie bei den anderen Feldern ohne Groß- und Kleinschreibung.
            $where .= ' AND (d.identifier LIKE ? OR d.scan_code COLLATE utf8mb4_unicode_ci LIKE ? OR d.serial_number LIKE ?'
                . ' OR d.manufacturer LIKE ? OR d.model LIKE ? OR EXISTS (SELECT 1 FROM fe_device_features qf'
                . ' JOIN fe_device_type_specs qs ON qs.id = qf.spec_id AND qs.tenant_id = qf.tenant_id'
                . ' WHERE qf.device_id = d.id AND qf.tenant_id = d.tenant_id AND qs.name LIKE ?))';
            array_push($params, ...array_fill(0, 6, '%' . addcslashes($filter->search, '\\%_') . '%'));
        }
        if ($filter->scanCode !== null) {
            $where .= ' AND d.scan_code = ?';
            $params[] = $filter->scanCode->value;
        }
        if ($filter->specId !== null) {
            $where .= ' AND ' . self::HAS_FEATURE;
            $params[] = $filter->specId;
        }

        return [$where, $params];
    }

    /**
     * Führt $work in einer eigenen Transaktion aus (eine bereits offene ist ein Fehler) und liefert
     * danach das Gerät mit der zurückgegebenen ID.
     *
     * @param \Closure(): int $work
     */
    private function transaction(\Closure $work, Tenant $tenant): Device
    {
        $id = $this->atomically($work);

        // Inzwischen außerhalb des Datenfilters (anderer Vorgang nach dem Commit): wie fremd.
        return $this->find($tenant, $id) ?? throw DeviceNotFoundException::forId($id);
    }

    /**
     * Führt $work in einer eigenen Transaktion aus und liefert dessen Ergebnis.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function atomically(\Closure $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new \LogicException('DeviceRepository startet eine eigene Transaktion; keine offene Transaktion erlaubt.');
        }

        $this->recorder?->reset();
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->recorder?->reset();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): Device
    {
        return new Device(
            (int) $row['id'],
            DeviceIdentifier::fromDatabase((string) $row['identifier']),
            (int) $row['device_type_id'],
            (string) $row['type_name'],
            (int) $row['location_id'],
            (string) $row['location_name'],
            $row['parent_name'] === null ? null : (string) $row['parent_name'],
            DeviceStatus::from((string) $row['status']),
            self::text($row['serial_number']),
            self::text($row['manufacturer']),
            self::text($row['model']),
            $row['procured_on'] === null ? null : DeviceDate::fromDatabase((string) $row['procured_on']),
            $row['next_inspection_due'] === null ? null : DeviceDate::fromDatabase((string) $row['next_inspection_due']),
            self::text($row['note']),
            (int) $row['version'],
            self::utc((string) $row['created_at']),
            self::utc((string) $row['updated_at']),
            $row['scan_code'] === null ? null : ScanCode::fromDatabase((string) $row['scan_code']),
            self::utc((string) $row['state_changed_at']),
            (int) $row['state_version'],
            (int) $row['type_single_use'] === 1,
            $row['spec_id'] === null ? null : (int) $row['spec_id'],
            $row['spec_name'] === null ? null : (string) $row['spec_name'],
            $row['assigned_to'] === null ? null : (int) $row['assigned_to'],
            $row['assigned_name'] === null ? null : (string) $row['assigned_name'],
            (int) $row['type_personal'] === 1,
            (int) ($row['on_loan'] ?? 0) === 1,
            DeviceFeatureStore::parse($row['features'] ?? null),
        );
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Welcher UNIQUE-Index bei Fehler 1062 verletzt wurde (am Namen in der Meldung): Kennung oder
     * Scan-Code; null bei einem anderen Fehler.
     */
    private static function duplicateIndex(\PDOException $e): ?DeviceField
    {
        if (($e->errorInfo[1] ?? null) !== self::ER_DUP_ENTRY) {
            return null;
        }

        return str_contains((string) ($e->errorInfo[2] ?? ''), self::SCAN_CODE_INDEX) ? DeviceField::ScanCode : DeviceField::Identifier;
    }

    private static function utc(string $value): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'))
            ?: throw new \UnexpectedValueException(sprintf('Ungültiger Zeitstempel: %s', $value));
    }
}
