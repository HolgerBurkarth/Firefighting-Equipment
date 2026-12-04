<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Gerätetyp einer Stadt. Deaktivierte Typen (active = false) sind kein Ziel für neue Geräte;
 * bestehende Geräte behalten ihren Typ.
 */
final readonly class DeviceType
{
    public function __construct(
        public int $id,
        public DeviceTypeName $name,
        public bool $active,
        /** nicht ausgesonderte Geräte dieses Typs */
        public int $deviceCount,
        /** UTC */
        public \DateTimeImmutable $createdAt,
        /** UTC */
        public \DateTimeImmutable $updatedAt,
        /** Einmalgerät: wird nach dem Einsatz ersetzt statt gewartet (Phase 2, P2.3) */
        public bool $singleUse = false,
        /** @var list<DeviceSpec> Spezifikationen samt deaktivierten, nach Name (Maskenverwaltung) */
        public array $specs = [],
        /** Persönlich zuordenbar: Ausrüstung lässt sich einem Konto zuordnen (Maskenverwaltung, M3) */
        public bool $personal = false,
    ) {
    }

    /**
     * @return list<DeviceSpec> nur aktive
     */
    public function activeSpecs(): array
    {
        return array_values(array_filter($this->specs, static fn (DeviceSpec $s): bool => $s->active));
    }
}
