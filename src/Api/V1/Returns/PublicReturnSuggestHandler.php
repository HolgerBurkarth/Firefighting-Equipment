<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Returns;

use FirefightingEquipment\Api\V1\Devices\DeviceFields;
use FirefightingEquipment\Auth\IpPrefix;
use FirefightingEquipment\Auth\PublicReturnThrottle;
use FirefightingEquipment\Device\Loan\LoanRepository;
use FirefightingEquipment\Device\Loan\ReturnKey;
use FirefightingEquipment\Device\Loan\ReturnPointRepository;
use FirefightingEquipment\Http\HttpException;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;

/**
 * Vorschläge beim Tippen auf der Rückgabeseite (01.12.2026, Wunsch Feuerwehr; `Access::Public`, nur unter Städten):
 * `POST returns/suggest {key, q}` → `{suggestions: [{identifier, device_type, tier}]}`, höchstens `MAX_SUGGESTIONS`,
 * nur verliehene Ausrüstung (`LoanRepository::suggestLoaned`), nur Nummer, Typ und Stufe der Übereinstimmung. Bremse wie die übrigen Anfragen
 * der Rückgabe: gesperrt → 429; ein ungültiger Schlüssel zählt als Fehlversuch, ein leeres Ergebnis nicht (Tippen).
 */
final readonly class PublicReturnSuggestHandler implements RequestHandler
{
    public const int MAX_SUGGESTIONS = 8;

    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');
        DeviceFields::rejectUnknown($context, ['key', 'q']);
        $keyValue = $context->stringField('key');
        $query = $context->stringField('q');

        $pdo = $context->db->get();
        $throttle = new PublicReturnThrottle($pdo);
        $ip = IpPrefix::fromAddress($context->request->remoteAddress);
        $retryAfter = $throttle->retryAfter($ip);
        if ($retryAfter !== null) {
            throw HttpException::tooManyAttempts($retryAfter);
        }
        $key = ReturnKey::fromInput($keyValue);
        $place = $key === null ? null : new ReturnPointRepository($pdo)->locationFor($tenant, $key);
        if ($place === null) {
            $throttle->record($tenant->id, $ip, false);
            throw HttpException::invalidRequest('Dieser Rückgabe-Link gilt nicht (mehr). Bitte den aktuellen Aushang verwenden.');
        }

        return new JsonResponse([
            'suggestions' => new LoanRepository($pdo)->suggestLoaned($tenant, $query, self::MAX_SUGGESTIONS),
        ]);
    }
}
