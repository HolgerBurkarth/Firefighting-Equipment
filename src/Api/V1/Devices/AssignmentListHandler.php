<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Devices;

use FirefightingEquipment\Api\V1\DeviceTypes\DeviceTypeJson;
use FirefightingEquipment\Device\DeviceRepository;
use FirefightingEquipment\Device\DeviceTypeRepository;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;

/**
 * GET api/v1/assignments[?device_type_id=…&spec_id=…] (Maskenverwaltung, M3, Bereich devices Ansehen): Übersicht
 * „Zuordnungen“. Antwort {devices, device_types}: die zugeordnete, für das Konto sichtbare Ausrüstung (wie GET devices,
 * mit assigned_to), sortiert nach Konto und Nummer, und die persönlich zuordenbaren Ausrüstungstypen samt
 * Spezifikationen (für die Filter). Konten ohne Zuordnung liefert GET users.
 */
final readonly class AssignmentListHandler implements RequestHandler
{
    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');
        $typeId = $context->queryInt('device_type_id', 1, PHP_INT_MAX);
        $specId = $context->queryInt('spec_id', 1, PHP_INT_MAX);
        $pdo = $context->db->get();

        $devices = new DeviceRepository($pdo, $context->visibility())->listAssigned($tenant, $typeId, $specId);
        $types = array_values(array_filter(
            new DeviceTypeRepository($pdo, $context->visibility())->listByTenant($tenant, true),
            static fn ($type): bool => $type->personal,
        ));

        return new JsonResponse([
            'devices' => array_map(DeviceJson::listItem(...), $devices),
            'device_types' => array_map(DeviceTypeJson::deviceType(...), $types),
        ]);
    }
}
