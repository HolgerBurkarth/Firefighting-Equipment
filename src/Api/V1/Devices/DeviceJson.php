<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Devices;

use FirefightingEquipment\Api\V1\Auth\AuthJson;
use FirefightingEquipment\Device\Device;
use FirefightingEquipment\Device\DeviceFeature;

/**
 * JSON-Darstellung eines Geräts: summary() kurz (z. B. Prüffristen), listItem() für GET devices,
 * device() mit allen Feldern. Datumsfelder als JJJJ-MM-TT, Zeiten in UTC, Status mit deutscher
 * Bezeichnung (status_label).
 */
final class DeviceJson
{
    /**
     * @return array<string, mixed>
     */
    public static function summary(Device $device): array
    {
        return [
            'id' => $device->id,
            'identifier' => $device->identifier->value,
            'scan_code' => $device->scanCode?->value,
            'device_type' => [
                'id' => $device->deviceTypeId,
                'name' => $device->deviceTypeName,
                'single_use' => $device->deviceTypeSingleUse,
                'personal' => $device->deviceTypePersonal,
            ],
            // spec: Merkmal mit der kleinsten ID für Apps vor den Merkmalen (docs/PLAN-MERKMALE.md); features: alle.
            'spec' => $device->specId === null ? null : ['id' => $device->specId, 'name' => $device->specName],
            'features' => array_map(static fn (DeviceFeature $f): array => [
                'id' => $f->id,
                'name' => $f->name,
                'swap_rule' => $f->swapRule->value,
            ], $device->features),
            'assigned_to' => $device->assignedToId === null ? null : ['id' => $device->assignedToId, 'name' => $device->assignedToName],
            'location' => ['id' => $device->locationId, 'name' => $device->locationName, 'path' => $device->locationPath()],
            'status' => $device->status->value,
            'status_label' => $device->status->label(),
            'on_loan' => $device->onLoan,
            'next_inspection_due' => $device->nextInspectionDue?->value,
            'version' => $device->version,
        ];
    }

    /**
     * Eintrag von GET devices: summary() plus die Felder, die die App lokal durchsucht
     * (KONZEPT.md, "User am Handy – Entscheidungen", 20), und state_changed_at (UTC): Aktionszeit
     * der letzten Änderung von Standort oder Status, die App zeigt sie unter "Zuletzt benutzt".
     *
     * @return array<string, mixed>
     */
    public static function listItem(Device $device): array
    {
        return [
            ...self::summary($device),
            'serial_number' => $device->serialNumber,
            'manufacturer' => $device->manufacturer,
            'model' => $device->model,
            'state_changed_at' => AuthJson::time($device->stateChangedAt ?? $device->updatedAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function device(Device $device): array
    {
        return [
            ...self::listItem($device),
            'procured_on' => $device->procuredOn?->value,
            'note' => $device->note,
            'created_at' => AuthJson::time($device->createdAt),
            'updated_at' => AuthJson::time($device->updatedAt),
        ];
    }
}
