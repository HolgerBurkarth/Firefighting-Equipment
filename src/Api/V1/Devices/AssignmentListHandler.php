<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Devices;

use FirefightingEquipment\Api\V1\DeviceTypes\DeviceTypeJson;
use FirefightingEquipment\Device\Assignment\AssignmentOverviewRepository;
use FirefightingEquipment\Device\DeviceRepository;
use FirefightingEquipment\Device\DeviceTypeRepository;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;

/**
 * GET api/v1/assignments[?device_type_id=…&spec_id=…] (Maskenverwaltung, M3, Bereich devices Ansehen): Übersicht
 * „Zuordnungen“. Antwort {devices, device_types, places, wearers_without}: die zugeordnete, für das Konto sichtbare
 * Ausrüstung (wie GET devices, mit assigned_to und seit 12.12.2026 `place_id`), sortiert nach Konto und Nummer, die
 * persönlich zuordenbaren Ausrüstungstypen samt Merkmalen (für die Filter), die Orte der Ausrüstung (Standort der
 * Ebene 1 mit `kind` und `task`, für die Ansicht „Nach Ort“, T31) und die Geräteträger ohne Zuordnung
 * (`AssignmentOverviewRepository::wearersWithout`; leer, solange es keinen persönlich zuordenbaren Typ gibt).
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
        $overview = new AssignmentOverviewRepository($pdo);
        $placeOf = $overview->places($tenant, array_map(static fn ($device): int => $device->locationId, $devices));
        $places = [];
        foreach ($placeOf as $place) {
            $places[$place['id']] = $place;
        }

        return new JsonResponse([
            'devices' => array_map(
                static fn ($device): array => DeviceJson::listItem($device) + ['place_id' => $placeOf[$device->locationId]['id'] ?? null],
                $devices,
            ),
            'device_types' => array_map(DeviceTypeJson::deviceType(...), $types),
            'places' => array_values($places),
            'wearers_without' => $types === [] ? [] : $overview->wearersWithout($tenant),
        ]);
    }
}
