<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Loans;

use FirefightingEquipment\Api\V1\Auth\AuthJson;
use FirefightingEquipment\Api\V1\Devices\DeviceJson;
use FirefightingEquipment\Device\Device;
use FirefightingEquipment\Device\DeviceEventRepository;
use FirefightingEquipment\Device\DeviceFilter;
use FirefightingEquipment\Device\DeviceRepository;
use FirefightingEquipment\Device\DeviceSort;
use FirefightingEquipment\Device\Loan\LoanReason;
use FirefightingEquipment\Device\Loan\LoanReasonRepository;
use FirefightingEquipment\Device\Loan\LoanRepository;
use FirefightingEquipment\Device\Loan\ReturnPointRepository;
use FirefightingEquipment\Device\LocationRepository;
use FirefightingEquipment\Device\LocationTask;
use FirefightingEquipment\Device\LocationTaskRepository;
use FirefightingEquipment\Device\SortDirection;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;
use FirefightingEquipment\Tenant\Tenant;
use FirefightingEquipment\Time\Clock;
use FirefightingEquipment\Time\LocalDate;
use FirefightingEquipment\Time\SystemClock;

/**
 * GET api/v1/loans (Bereich `loans` Ansehen, Phase 2, P2.5): die offenen Verleihe.
 * Antwort {today, summary {open, overdue}, shown, loans [{id, device (wie GET devices), borrower {id, name},
 * contact, due_back_on, overdue, days_overdue, comment, reason, away, lent_at, lent_by {id, name}}], borrowers [{id, name}],
 * away_location {id, name}|null, reasons [{id, name, active}]}. Verleih außer Haus (04.12.2026): `away` = beim Standort
 * „Außer Haus“ (oder dessen Fach), `reason` = Grund; dieser Standort steht nicht in `borrowers`, sondern in
 * `away_location`; `reasons` sind die Vorschläge für den Grund (aktive zuerst).
 * `borrowers` sind die aktiven Standorte mit der Aufgabe „Ausgeliehen an“ (Ziele für „Verleihen“),
 * `returns` die Standorte, die einen Aushang haben können ({id, name, kind, link_created_at}: `kind` `returns` =
 * Aufgabe „Rückgabe“, `collection` = Sammelstelle (Rückgabe direkt in die Sammelstelle, Runde 16, nach den
 * Rückgabe-Standorten); `link_created_at` = wann der gültige Schlüssel des Aushangs angelegt wurde, null =
 * keiner); `in_returns` die Ausrüstung an den Standorten mit der Aufgabe „Rückgabe“ (Einträge wie GET
 * devices, am längsten wartende zuerst, höchstens 200). Sortiert nach Leihnehmer, dann „Rückgabe bis“; höchstens
 * MAX_SHOWN, `summary` zählt alle. „Überfällig“ = „Rückgabe bis“ vor heute (Europe/Berlin).
 */
final readonly class LoanListHandler implements RequestHandler
{
    public const int MAX_SHOWN = 500;

    public function __construct(private Clock $clock = new SystemClock())
    {
    }

    /**
     * Einträge von `in_returns` wie GET devices plus `returned` (G13): wer die Ausrüstung in die Rückgabe brachte
     * {by, at, comment, without_login} aus dem neuesten übernommenen Eintrag, der sie dorthin brachte (bei der
     * Rückgabe ohne Anmeldung der genannte Name mit „(ohne Anmeldung)“), sonst null.
     *
     * @param list<Device> $devices
     *
     * @return list<array<string, mixed>>
     */
    private function inReturns(Tenant $tenant, \PDO $pdo, RequestContext $context, array $devices): array
    {
        $arrivals = new DeviceEventRepository($pdo, $context->visibility())
            ->latestArrivals($tenant, array_map(static fn (Device $device): int => $device->id, $devices));

        return array_map(static function (Device $device) use ($arrivals): array {
            $event = $arrivals[$device->id] ?? null;

            return [
                ...DeviceJson::listItem($device),
                'returned' => $event === null ? null : [
                    'by' => $event->userName,
                    'at' => AuthJson::time($event->occurredAt()),
                    'comment' => $event->comment,
                    'without_login' => $event->userId === null,
                ],
            ];
        }, $devices);
    }

    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');
        $pdo = $context->db->get();
        $loans = new LoanRepository($pdo);
        $devices = new DeviceRepository($pdo, $context->visibility(), null, $context->channel());
        $locations = new LocationRepository($pdo, $context->visibility());
        $today = LocalDate::today($this->clock);

        $items = [];
        foreach ($loans->listOpen($tenant, self::MAX_SHOWN) as $row) {
            $device = $devices->find($tenant, (int) $row['device_id']);
            if ($device === null) {
                continue;
            }
            $due = $row['due_back_on'] === null ? null : (string) $row['due_back_on'];
            $overdue = $due !== null && $due < $today;
            $items[] = [
                'id' => (int) $row['id'],
                'device' => DeviceJson::listItem($device),
                'borrower' => ['id' => (int) $row['borrower_id'], 'name' => (string) $row['borrower']],
                'contact' => $row['contact'] === null ? null : (string) $row['contact'],
                'due_back_on' => $due,
                'overdue' => $overdue,
                'days_overdue' => $overdue ? LocalDate::daysBetween($due, $today) : 0,
                'comment' => $row['comment'] === null ? null : (string) $row['comment'],
                'reason' => $row['reason'] === null ? null : (string) $row['reason'],
                'away' => (int) $row['away'] === 1,
                'lent_at' => str_replace(' ', 'T', (string) $row['lent_at']) . 'Z',
                'lent_by' => ['id' => (int) $row['lent_by_id'], 'name' => (string) $row['lent_by_name']],
            ];
        }
        $since = new ReturnPointRepository($pdo)->activeSince($tenant);
        $returnPlaces = array_map(
            static fn (array $place): array => [...$place, 'kind' => 'returns', 'link_created_at' => $since[$place['id']] ?? null],
            $locations->withTask($tenant, LocationTask::Returns),
        );
        $collectionPlaces = array_map(
            static fn (array $place): array => [...$place, 'kind' => 'collection', 'link_created_at' => $since[$place['id']] ?? null],
            $locations->withTask($tenant, LocationTask::Collection),
        );
        $inReturns = [];
        foreach ($returnPlaces as $place) {
            $page = $devices->list($tenant, new DeviceFilter(locationId: $place['id'], includeSublocations: true), DeviceSort::Identifier, SortDirection::Asc, 200, 0);
            array_push($inReturns, ...$page->devices);
        }
        usort($inReturns, static fn (Device $a, Device $b): int => ($a->stateChangedAt ?? $a->updatedAt) <=> ($b->stateChangedAt ?? $b->updatedAt) ?: strnatcasecmp($a->identifier->value, $b->identifier->value) ?: $a->id <=> $b->id);
        $labels = [];
        foreach (new LocationTaskRepository($pdo)->list($tenant) as $task) {
            $labels[$task['task']->value] = $task['label'];
        }

        $away = $loans->awayLocation($tenant);
        $awayId = $away['id'] ?? null;
        $borrowers = array_values(array_filter(
            $locations->withTask($tenant, LocationTask::Borrower),
            static fn (array $place): bool => $place['id'] !== $awayId,
        ));
        $reasons = array_map(
            static fn (LoanReason $reason): array => LoanReasonHandler::json($reason),
            new LoanReasonRepository($pdo)->list($tenant),
        );

        return new JsonResponse([
            'today' => $today,
            'summary' => $loans->counts($tenant, $today),
            'shown' => count($items),
            'loans' => $items,
            'borrowers' => $borrowers,
            'away_location' => $away,
            'reasons' => $reasons,
            'returns' => [...$returnPlaces, ...$collectionPlaces],
            'in_returns' => $this->inReturns($tenant, $pdo, $context, array_slice($inReturns, 0, 200)),
            'labels' => ['borrower' => $labels[LocationTask::Borrower->value] ?? LocationTask::Borrower->label(), 'returns' => $labels[LocationTask::Returns->value] ?? LocationTask::Returns->label()],
        ]);
    }
}
