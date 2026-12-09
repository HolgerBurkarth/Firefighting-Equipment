<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\DeviceTypes;

/**
 * Aktion des Admins auf Gerätetypen (DeviceTypeActionHandler).
 */
enum DeviceTypeAction
{
    /** POST api/v1/device-types {name} */
    case Create;
    /** POST api/v1/device-types/{id}/rename {name} */
    case Rename;
    /** POST api/v1/device-types/{id}/deactivate {} */
    case Deactivate;
    /** POST api/v1/device-types/{id}/activate {} */
    case Activate;
    /** POST api/v1/device-types/{id}/single-use {single_use} (Phase 2, P2.3) */
    case SetSingleUse;
    /** POST api/v1/device-types/{id}/personal {personal} (Maskenverwaltung, M3) */
    case SetPersonal;
    /** POST api/v1/device-types/{id}/specs {name, requires_release?, swap_rule?} (Maskenverwaltung, Merkmale) */
    case CreateSpec;
    /** POST api/v1/device-types/{id}/specs/{spec} {name?, requires_release?, active?, swap_rule?} (Maskenverwaltung, Merkmale) */
    case UpdateSpec;
}
