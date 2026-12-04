<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device\Loan;

use FirefightingEquipment\Device\DeviceException;

/**
 * Zu einer ID gibt es in der Stadt keinen Grund (fremde und unbekannte IDs nicht unterscheidbar).
 */
final class LoanReasonNotFoundException extends DeviceException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Kein Grund mit der ID %d gefunden.', $id));
    }
}
