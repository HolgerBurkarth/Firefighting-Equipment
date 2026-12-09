<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Spezifikation eines Ausrüstungstyps (fe_device_type_specs, Maskenverwaltung): ein frei pflegbarer Wert wie
 * „Standard“ oder „Gelbe Maske“. Nie gelöscht, nur deaktiviert; deaktivierte sind kein Ziel für Ausrüstung, die
 * sie nicht schon hat. requiresRelease: sich selbst zuordnen nur mit Freigabe am Konto (Schritt M3).
 */
final readonly class DeviceSpec
{
    public function __construct(
        public int $id,
        public int $deviceTypeId,
        public DeviceSpecName $name,
        public bool $requiresRelease,
        public bool $active,
        /** Tauschregel (Merkmale, docs/PLAN-MERKMALE.md) */
        public SwapRule $swapRule = SwapRule::Match,
    ) {
    }
}
