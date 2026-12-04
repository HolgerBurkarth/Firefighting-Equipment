<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\DeviceTypes;

use FirefightingEquipment\Api\V1\DeviceErrors;
use FirefightingEquipment\Device\DeviceException;
use FirefightingEquipment\Device\DeviceSpecName;
use FirefightingEquipment\Device\DeviceType;
use FirefightingEquipment\Device\DeviceTypeName;
use FirefightingEquipment\Device\DeviceTypeRepository;
use FirefightingEquipment\Http\HttpException;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;
use FirefightingEquipment\Tenant\Tenant;

/**
 * Gerätetypen verwalten (Admin), siehe DeviceTypeAction. Antwort {"device_type": …} mit dem Stand
 * danach, beim Anlegen 201. Ungültiger Name 400, fremde oder unbekannte ID 404, Name schon vergeben
 * 409 name_taken. Deaktivieren und Aktivieren sind wiederholbar; bestehende Geräte behalten ihren Typ.
 */
final readonly class DeviceTypeActionHandler implements RequestHandler
{
    public function __construct(private DeviceTypeAction $action)
    {
    }

    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');
        $types = new DeviceTypeRepository($context->db->get(), $context->visibility());

        try {
            // Felder vor der Suche des Typs lesen (400 vor 404).
            $type = match ($this->action) {
                DeviceTypeAction::Create => $types->create($tenant, self::name($context)),
                DeviceTypeAction::Rename => $types->rename($tenant, $context->param('id'), self::name($context)),
                DeviceTypeAction::Deactivate => $types->setActive($tenant, $context->param('id'), false),
                DeviceTypeAction::Activate => $types->setActive($tenant, $context->param('id'), true),
                DeviceTypeAction::SetSingleUse => $types->setSingleUse($tenant, $context->param('id'), $context->boolField('single_use')),
                DeviceTypeAction::SetPersonal => $types->setPersonal($tenant, $context->param('id'), $context->boolField('personal')),
                DeviceTypeAction::CreateSpec => $types->createSpec(
                    $tenant,
                    $context->param('id'),
                    DeviceSpecName::fromString($context->stringField('name')),
                    $context->hasField('requires_release') && $context->boolField('requires_release'),
                ),
                DeviceTypeAction::UpdateSpec => self::updateSpec($context, $types, $tenant),
            };
        } catch (DeviceException $e) {
            throw DeviceErrors::http($e);
        }

        $created = $this->action === DeviceTypeAction::Create || $this->action === DeviceTypeAction::CreateSpec;

        return new JsonResponse(['device_type' => DeviceTypeJson::deviceType($type)], $created ? 201 : 200);
    }

    /**
     * @throws HttpException   400 kein bekanntes Feld bzw. unbekannte Felder
     * @throws DeviceException
     */
    private static function updateSpec(RequestContext $context, DeviceTypeRepository $types, Tenant $tenant): DeviceType
    {
        $unknown = array_diff(array_keys($context->body), ['name', 'requires_release', 'active']);
        if ($unknown !== []) {
            throw HttpException::invalidRequest(sprintf('Unbekanntes Feld "%s".', (string) reset($unknown)));
        }
        $name = $context->hasField('name') ? DeviceSpecName::fromString($context->stringField('name')) : null;
        $release = $context->hasField('requires_release') ? $context->boolField('requires_release') : null;
        $active = $context->hasField('active') ? $context->boolField('active') : null;
        if ($name === null && $release === null && $active === null) {
            throw HttpException::invalidRequest('Bitte "name", "requires_release" oder "active" angeben.');
        }

        return $types->updateSpec($tenant, $context->param('id'), $context->param('spec'), $name, $release, $active);
    }

    /**
     * @throws \FirefightingEquipment\Http\HttpException 400 invalid_request (Feld fehlt)
     * @throws DeviceException                           Name verletzt die Regeln
     */
    private static function name(RequestContext $context): DeviceTypeName
    {
        return DeviceTypeName::fromString($context->stringField('name'));
    }
}
