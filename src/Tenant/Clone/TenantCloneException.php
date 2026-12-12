<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tenant\Clone;

/**
 * Klon nicht möglich (Ziel nicht leer, Schema unbekannt, Bezug ohne Gegenstück …); deutsche Meldung.
 */
final class TenantCloneException extends \RuntimeException
{
}
