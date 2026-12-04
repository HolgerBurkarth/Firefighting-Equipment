<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Zahlen für die Startseite, ohne ausgesonderte Geräte.
 */
final readonly class DeviceSummary
{
    /**
     * @param array<string, int> $byStatus Anzahl je Statuswert (ready, maintenance, defective, used;
     *                                     immer alle vier, auch 0)
     */
    public function __construct(
        public InspectionWindow $window,
        public array $byStatus,
        public int $overdue,
        public int $dueSoon,
        public int $withoutDate,
        /** davon verliehen (bei einem Leihnehmer, 04.12.2026) */
        public int $onLoan = 0,
        /** davon einsatzbereit und verliehen: zählt nicht als einsatzbereit am Standort */
        public int $readyOnLoan = 0,
    ) {
    }

    public function total(): int
    {
        return array_sum($this->byStatus);
    }
}
