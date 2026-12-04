<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Devices;

use FirefightingEquipment\Device\DeviceRepository;
use FirefightingEquipment\Device\DeviceStatus;
use FirefightingEquipment\Device\InspectionWindow;
use FirefightingEquipment\Device\Notice\DeviceNoticeRepository;
use FirefightingEquipment\Http\JsonResponse;
use FirefightingEquipment\Http\RequestContext;
use FirefightingEquipment\Http\RequestHandler;
use FirefightingEquipment\Time\Clock;
use FirefightingEquipment\Time\SystemClock;
use FirefightingEquipment\Permission\Area;
use FirefightingEquipment\Permission\AreaLevel;

/**
 * GET api/v1/device-summary (angemeldet): Zahlen für die Startseite ohne ausgesonderte Geräte,
 * Antwort {today, devices {total, by_status [{status, status_label, count}], on_loan, ready_on_loan}, inspection {overdue,
 * due_soon, due_soon_days, without_date}}. Fenster wie bei inspection-due mit Standard 30 Tage;
 * keine Parameter, eine Abfrage. Nur für Admins zusätzlich notices {open} (offene Hinweise, zweite
 * Abfrage); bei user fehlt das Feld. on_loan = verliehen (bei einem Leihnehmer), ready_on_loan = davon
 * einsatzbereit; die App zählt sie nicht als einsatzbereit (04.12.2026, Wunsch Phil; by_status bleibt nach Status).
 */
final readonly class DeviceSummaryHandler implements RequestHandler
{
    public function __construct(private Clock $clock = new SystemClock())
    {
    }

    public function handle(RequestContext $context): JsonResponse
    {
        $tenant = $context->tenant ?? throw new \LogicException('Nur unter einer Stadt.');

        $summary = new DeviceRepository($context->db->get(), $context->visibility())->summary($tenant, InspectionWindow::from($this->clock));
        $byStatus = [];
        foreach ($summary->byStatus as $status => $count) {
            $byStatus[] = ['status' => $status, 'status_label' => DeviceStatus::from($status)->label(), 'count' => $count];
        }

        $body = [
            'today' => $summary->window->today,
            'devices' => ['total' => $summary->total(), 'by_status' => $byStatus, 'on_loan' => $summary->onLoan, 'ready_on_loan' => $summary->readyOnLoan],
            'inspection' => [
                'overdue' => $summary->overdue,
                'due_soon' => $summary->dueSoon,
                'due_soon_days' => $summary->window->days,
                'without_date' => $summary->withoutDate,
            ],
        ];
        if ($context->permissions()->allows(Area::Log, AreaLevel::Read)) {
            $body['notices'] = ['open' => new DeviceNoticeRepository($context->db->get(), $context->visibility())->countOpen($tenant)];
        }

        return new JsonResponse($body);
    }
}
