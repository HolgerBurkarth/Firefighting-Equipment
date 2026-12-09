<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

use FirefightingEquipment\Tenant\Tenant;

/**
 * Merkmale der Ausrüstung lesen und schreiben (fe_device_features, docs/PLAN-MERKMALE.md). Schreibt nur in einer
 * offenen Transaktion des Aufrufers. fe_devices.spec_id hält der Aufrufer gleich primary() (alte Apps lesen „spec“).
 */
final readonly class DeviceFeatureStore
{
    /** Höchstens so viele Merkmale je Ausrüstung */
    public const int MAX_FEATURES = 20;

    /** Trennzeichen zwischen den Teilen eines Merkmals (US) bzw. zwischen Merkmalen (RS), als SQL-Literal */
    private const string FIELD = "'\x1F'";

    private const string RECORD = "'\x1E'";

    /**
     * Spalte „features“ für ein SELECT über fe_devices d: alle Merkmale gepackt (siehe parse()).
     */
    public const string SELECT_SQL = '(SELECT GROUP_CONCAT(CONCAT_WS(' . self::FIELD . ', fs.id, fs.swap_rule, fs.requires_release, fs.name)'
        . ' ORDER BY fs.name, fs.id SEPARATOR ' . self::RECORD . ')'
        . ' FROM fe_device_features df JOIN fe_device_type_specs fs ON fs.id = df.spec_id AND fs.tenant_id = df.tenant_id'
        . ' WHERE df.device_id = d.id AND df.tenant_id = d.tenant_id) AS features';

    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * @return list<DeviceFeature> nach Name
     */
    public static function parse(mixed $packed): array
    {
        if (!is_string($packed) || $packed === '') {
            return [];
        }
        $features = [];
        foreach (explode("\x1E", $packed) as $record) {
            $parts = explode("\x1F", $record, 4);
            if (count($parts) !== 4) {
                continue;
            }
            $features[] = new DeviceFeature((int) $parts[0], $parts[3], SwapRule::tryFrom($parts[1]) ?? SwapRule::Match, $parts[2] === '1');
        }

        return $features;
    }

    /**
     * Wert für fe_devices.spec_id: das Merkmal mit der kleinsten ID (null ohne Merkmale).
     *
     * @param list<int> $ids
     */
    public static function primary(array $ids): ?int
    {
        return $ids === [] ? null : min($ids);
    }

    /**
     * Prüft gewünschte Merkmale (LOCK IN SHARE MODE): Sie müssen zum Typ gehören und aktiv sein (deaktivierte nur,
     * wenn die Ausrüstung sie schon hat, $keep).
     *
     * @param list<int> $ids  ohne doppelte
     * @param list<int> $keep
     *
     * @return list<DeviceFeature> nach Name
     *
     * @throws InvalidDeviceValueException  unbekannt, fremd oder von einem anderen Typ, zu viele
     * @throws DeviceRuleViolationException deaktiviert
     */
    public function lock(Tenant $tenant, int $typeId, array $ids, array $keep): array
    {
        if ($ids === []) {
            return [];
        }
        if (count($ids) > self::MAX_FEATURES) {
            throw new InvalidDeviceValueException(sprintf('Höchstens %d Merkmale je Ausrüstung.', self::MAX_FEATURES));
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, name, active, swap_rule, requires_release FROM fe_device_type_specs WHERE tenant_id = ? AND device_type_id = ?'
            . ' AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY name, id LOCK IN SHARE MODE',
        );
        $stmt->execute([$tenant->id, $typeId, ...$ids]);
        $features = [];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['id'];
            if ((int) $row['active'] !== 1 && !in_array($id, $keep, true)) {
                throw DeviceRuleViolationException::specInactive((string) $row['name']);
            }
            $features[] = new DeviceFeature($id, (string) $row['name'], SwapRule::from((string) $row['swap_rule']), (int) $row['requires_release'] === 1);
        }
        if (count($features) !== count($ids)) {
            throw new InvalidDeviceValueException('Dieses Merkmal gibt es beim Ausrüstungstyp der Ausrüstung nicht.');
        }

        return $features;
    }

    /**
     * Ersetzt die Merkmale einer Ausrüstung (in der Transaktion des Aufrufers; Werte vorher mit lock() geprüft).
     *
     * @param list<int> $ids
     */
    public function replace(Tenant $tenant, int $deviceId, int $typeId, array $ids): void
    {
        $this->pdo->prepare('DELETE FROM fe_device_features WHERE device_id = ? AND tenant_id = ?')->execute([$deviceId, $tenant->id]);
        $this->insert($tenant, [$deviceId => [$typeId, $ids]]);
    }

    /**
     * Fügt Merkmale neuer Ausrüstung ein (Import, Anlegen).
     *
     * @param array<int, array{int, list<int>}> $devices Ausrüstung => [Typ, Merkmale]
     */
    public function insert(Tenant $tenant, array $devices): void
    {
        $params = [];
        foreach ($devices as $deviceId => [$typeId, $ids]) {
            foreach ($ids as $id) {
                array_push($params, $tenant->id, $deviceId, $id, $typeId);
            }
        }
        foreach (array_chunk($params, 4 * 500) as $chunk) {
            $this->pdo->prepare(
                'INSERT INTO fe_device_features (tenant_id, device_id, spec_id, device_type_id) VALUES '
                . implode(', ', array_fill(0, intdiv(count($chunk), 4), '(?, ?, ?, ?)')),
            )->execute($chunk);
        }
    }
}
