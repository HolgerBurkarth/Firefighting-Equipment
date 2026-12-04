<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

use FirefightingEquipment\Http\HttpException;
use FirefightingEquipment\Permission\Permissions;
use FirefightingEquipment\Permission\Restriction;

/**
 * Einschränkung „Darf „in Wartung“ nicht setzen“ (Maskenverwaltung, M2, Anmerkung Phil): Eine Rolle mit
 * Restriction::NoMaintenance darf den Status „in Wartung“ nicht wählen – beim Buchen (POST devices/{id}/state,
 * auch offline), in der Sammelaktion (POST devices/bulk/state, je Eintrag) und beim Tausch (out_status). Wandelt
 * der Server selbst „einsatzbereit“ in „in Wartung“ (offline in die Werkstatt), gilt das nicht als Wahl der Rolle.
 */
final class NoMaintenanceGuard
{
    public const string MESSAGE = 'Den Status „in Wartung“ darf Ihre Rolle nicht setzen. Wählen Sie „defekt“ oder „benutzt“.';

    private function __construct()
    {
    }

    /**
     * @throws HttpException 403 restricted_action
     */
    public static function check(Permissions $permissions, ?DeviceStatus $status): void
    {
        if ($status === DeviceStatus::Maintenance && $permissions->restricted(Restriction::NoMaintenance)) {
            throw HttpException::restrictedAction(self::MESSAGE);
        }
    }
}
