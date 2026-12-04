<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Users;

use FirefightingEquipment\Device\Assignment\SpecReleaseRepository;
use FirefightingEquipment\Device\InvalidDeviceValueException;
use FirefightingEquipment\Http\HttpException;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;
use FirefightingEquipment\User\UserNotFoundException;
use FirefightingEquipment\User\UserStatus;

/**
 * POST api/v1/users/{id}/releases {spec_ids} (Maskenverwaltung, M3, users Ändern): ersetzt die Freigaben des Kontos
 * für Spezifikationen „nur mit Freigabe“ (leere Liste = keine). Antwort {user} mit `releases`. Fremdes, unbekanntes oder
 * gelöschtes Konto 404; unbekannte Spezifikation oder eine ohne „nur mit Freigabe“ 400.
 */
final readonly class UserReleasesHandler implements RequestHandler
{
    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');
        $unknown = array_diff(array_keys($context->body), ['spec_ids']);
        if ($unknown !== []) {
            throw HttpException::invalidRequest(sprintf('Unbekanntes Feld "%s".', (string) reset($unknown)));
        }
        $specIds = $context->body['spec_ids'] ?? null;
        if (!is_array($specIds) || !array_is_list($specIds) || count($specIds) > SpecReleaseRepository::MAX_RELEASES) {
            throw HttpException::invalidRequest(sprintf('"spec_ids" muss eine Liste mit höchstens %d IDs sein.', SpecReleaseRepository::MAX_RELEASES));
        }
        foreach ($specIds as $specId) {
            if (!is_int($specId) || $specId < 1) {
                throw HttpException::invalidRequest('"spec_ids" darf nur positive Ganzzahlen enthalten.');
            }
        }
        /** @var list<int> $specIds */

        $pdo = $context->db->get();
        try {
            $user = UserActionHandler::administration($context, $tenant)->find($context->param('id'));
        } catch (UserNotFoundException) {
            throw HttpException::notFound();
        }
        if ($user->status === UserStatus::Deleted) {
            throw HttpException::notFound();
        }
        try {
            new SpecReleaseRepository($pdo)->replace($tenant, $user->id, $specIds);
        } catch (InvalidDeviceValueException $e) {
            throw HttpException::invalidRequest($e->getMessage());
        }

        return new JsonResponse(['user' => UserJson::forTenant($pdo, $tenant)($user)]);
    }
}
