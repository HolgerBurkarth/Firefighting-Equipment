<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Loans;

use FirefightingEquipment\Api\V1\DeviceErrors;
use FirefightingEquipment\Api\V1\Devices\DeviceFields;
use FirefightingEquipment\Device\DeviceException;
use FirefightingEquipment\Device\Loan\LoanReason;
use FirefightingEquipment\Device\Loan\LoanReasonRepository;
use FirefightingEquipment\Http\HttpException;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;

/**
 * Vorschläge für den Grund eines Verleihs außer Haus (04.12.2026, Wunsch Phil; Bereich `loans`):
 * GET api/v1/loan-reasons → {reasons [{id, name, active}]} (Ansehen), POST api/v1/loan-reasons {name} → 201 {reason}
 * und POST api/v1/loan-reasons/{id} {name?, active?} → {reason} (Ändern; wiederholbar). Name 1–100 Zeichen, je
 * Stadt eindeutig (409 name_taken), unbekannt/fremd 404. Gründe werden nie gelöscht, nur deaktiviert.
 */
final readonly class LoanReasonHandler implements RequestHandler
{
    public function __construct(private LoanReasonAction $action)
    {
    }

    /**
     * @return array{id: int, name: string, active: bool}
     */
    public static function json(LoanReason $reason): array
    {
        return ['id' => $reason->id, 'name' => $reason->name, 'active' => $reason->active];
    }

    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');
        $reasons = new LoanReasonRepository($context->db->get());

        try {
            switch ($this->action) {
                case LoanReasonAction::List:
                    return new JsonResponse(['reasons' => array_map(self::json(...), $reasons->list($tenant))]);
                case LoanReasonAction::Create:
                    DeviceFields::rejectUnknown($context, ['name']);

                    return new JsonResponse(['reason' => self::json($reasons->create($tenant, $context->stringField('name')))], 201);
                case LoanReasonAction::Update:
                    DeviceFields::rejectUnknown($context, ['name', 'active']);
                    $name = $context->hasField('name') ? $context->stringField('name') : null;
                    $active = $context->hasField('active') ? $context->boolField('active') : null;
                    if ($name === null && $active === null) {
                        throw HttpException::invalidRequest('Bitte "name" oder "active" angeben.');
                    }

                    return new JsonResponse(['reason' => self::json($reasons->update($tenant, $context->param('id'), $name, $active))]);
            }
        } catch (DeviceException $e) {
            throw DeviceErrors::http($e);
        }
    }
}
