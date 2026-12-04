<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device\Loan;

/**
 * Vorschlag für den Grund eines Verleihs außer Haus (fe_loan_reasons, 04.12.2026, Wunsch Phil): z. B. „Lehrgang“.
 * Der Admin pflegt die Liste auf der Seite „Verleih“; ein Freitext bleibt beim Verleihen immer möglich.
 */
final readonly class LoanReason
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $active,
    ) {
    }
}
