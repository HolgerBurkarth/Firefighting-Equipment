<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\DeviceTypes;

use FirefightingEquipment\Api\V1\DeviceErrors;
use FirefightingEquipment\Device\DeviceException;
use FirefightingEquipment\Device\DeviceSpecName;
use FirefightingEquipment\Device\SwapRule;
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
                    self::specName($context),
                    $context->hasField('requires_release') && $context->boolField('requires_release'),
                    self::swapRule($context) ?? SwapRule::Match,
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
        $unknown = array_diff(array_keys($context->body), ['name', 'requires_release', 'active', 'swap_rule']);
        if ($unknown !== []) {
            throw HttpException::invalidRequest(sprintf('Unbekanntes Feld "%s".', (string) reset($unknown)));
        }
        $name = $context->hasField('name') ? self::specName($context) : null;
        $release = $context->hasField('requires_release') ? $context->boolField('requires_release') : null;
        $active = $context->hasField('active') ? $context->boolField('active') : null;
        $swapRule = self::swapRule($context);
        if ($name === null && $release === null && $active === null && $swapRule === null) {
            throw HttpException::invalidRequest('Bitte "name", "requires_release", "active" oder "swap_rule" angeben.');
        }

        return $types->updateSpec($tenant, $context->param('id'), $context->param('spec'), $name, $release, $active, $swapRule);
    }

    /**
     * Name eines Merkmals: Regeln von DeviceSpecName, dazu kein Komma (Trennzeichen der CSV-Spalte „Merkmale“).
     *
     * @throws HttpException   400 mit Komma
     * @throws DeviceException
     */
    private static function specName(RequestContext $context): DeviceSpecName
    {
        $name = DeviceSpecName::fromString($context->stringField('name'));
        if (str_contains($name->value, ',')) {
            throw HttpException::invalidRequest('Der Name eines Merkmals darf kein Komma enthalten.');
        }

        return $name;
    }

    /**
     * Feld swap_rule (match, keep, any); fehlt = null.
     *
     * @throws HttpException 400 unbekannter Wert
     */
    private static function swapRule(RequestContext $context): ?SwapRule
    {
        if (!$context->hasField('swap_rule')) {
            return null;
        }

        return SwapRule::tryFrom($context->stringField('swap_rule'))
            ?? throw HttpException::invalidRequest('"swap_rule" muss "match", "keep" oder "any" sein.');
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
