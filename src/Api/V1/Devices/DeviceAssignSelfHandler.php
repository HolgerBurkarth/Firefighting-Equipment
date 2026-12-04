<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Devices;

use FirefightingEquipment\Api\V1\DeviceErrors;
use FirefightingEquipment\Device\DeviceEventRecorder;
use FirefightingEquipment\Device\DeviceException;
use FirefightingEquipment\Device\DeviceRepository;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;
use FirefightingEquipment\Notification\DeviceLogNotifier;

/**
 * POST api/v1/devices/{id}/assign-self {version, comment?} (Maskenverwaltung, M3, Aktion device.assign_self):
 * „Mir zuordnen“. Antwort {device, previous}: die zugeordnete Ausrüstung und die bisherige desselben Typs, die dabei
 * „benutzt“ gemeldet wurde (sonst null). Regeln siehe DeviceRepository::assignSelf (nicht einsatzbereit, nicht
 * zuordenbar, anderem Konto zugeordnet, ohne Freigabe: 409 rule_violation). Danach die Benachrichtigung „Log“.
 */
final readonly class DeviceAssignSelfHandler implements RequestHandler
{
    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');
        DeviceFields::rejectUnknown($context, ['version', 'comment']);
        $version = DeviceFields::version($context);
        $recorder = new DeviceEventRecorder();
        $devices = new DeviceRepository($context->db->get(), $context->visibility(), $recorder, $context->channel());

        try {
            $comment = DeviceFields::comment($context);
            [$device, $previous] = $devices->assignSelf($tenant, $context->auth()->user->id, $context->param('id'), $version, $comment);
        } catch (DeviceException $e) {
            throw DeviceErrors::http($e);
        }

        $ids = $recorder->ids();
        if ($ids !== []) {
            $changes = [[$device, $ids]];
            if ($previous !== null) {
                $changes[] = [$previous, $ids];
            }
            DeviceLogNotifier::fromContext($context)->bulkChanged($tenant, $context->auth()->user, $changes);
        }

        return new JsonResponse([
            'device' => DeviceJson::device($device),
            'previous' => $previous === null ? null : DeviceJson::device($previous),
        ]);
    }
}
