<?php

declare(strict_types=1);

namespace FirefightingEquipment\Api\V1\Loans;

/**
 * Routen der Gründe für den Verleih außer Haus (LoanReasonHandler).
 */
enum LoanReasonAction
{
    case List;
    case Create;
    case Update;
}
