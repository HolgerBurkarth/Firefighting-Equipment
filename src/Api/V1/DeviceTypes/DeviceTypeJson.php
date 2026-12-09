<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\DeviceTypes;

use FirefightingEquipment\Api\V1\Auth\AuthJson;
use FirefightingEquipment\Device\DeviceSpec;
use FirefightingEquipment\Device\DeviceType;

/**
 * JSON-Darstellung eines Gerätetyps. Zeiten in UTC.
 */
final class DeviceTypeJson
{
    /**
     * @return array<string, mixed>
     */
    public static function deviceType(DeviceType $type): array
    {
        return [
            'id' => $type->id,
            'name' => $type->name->value,
            'active' => $type->active,
            'single_use' => $type->singleUse,
            'personal' => $type->personal,
            'specs' => array_map(static fn (DeviceSpec $s): array => [
                'id' => $s->id,
                'name' => $s->name->value,
                'requires_release' => $s->requiresRelease,
                'swap_rule' => $s->swapRule->value,
                'swap_rule_label' => $s->swapRule->label(),
                'active' => $s->active,
            ], $type->specs),
            'device_count' => $type->deviceCount,
            'created_at' => AuthJson::time($type->createdAt),
            'updated_at' => AuthJson::time($type->updatedAt),
        ];
    }
}
