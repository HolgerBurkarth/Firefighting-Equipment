<?php

declare(strict_types=1);

namespace FirefightingEquipment\Permission;

/**
 * Einschränkungen einer Rolle (Phase 2, Plan Abschnitt 1; „3 · Einschränkungen“ im Editor der
 * Rollen). Eine Einschränkung nimmt einer Rolle etwas, das ihre Rechte sonst erlauben würden; sie
 * steht in permissions.restrictions von auth/me. Die Rolle Admin hat nie eine (CHECK
 * chk_fe_roles_admin).
 */
enum Restriction: string
{
    /** Bei Einmalgeräten nur „Benutzt melden“: kein Umbuchen und kein Status setzen (fe_roles.restrict_single_use). */
    case SingleUseUsedOnly = 'single_use_used_only';

    /** Darf den Status „in Wartung“ nicht setzen (fe_roles.restrict_no_maintenance, Maskenverwaltung, M2). */
    case NoMaintenance = 'no_maintenance';

    /**
     * Einschränkungen aus den Spalten von fe_roles, Reihenfolge der Fälle.
     *
     * @return list<self>
     */
    public static function fromFlags(bool $singleUseUsedOnly, bool $noMaintenance): array
    {
        return array_values(array_filter([
            $singleUseUsedOnly ? self::SingleUseUsedOnly : null,
            $noMaintenance ? self::NoMaintenance : null,
        ]));
    }

    public function label(): string
    {
        return match ($this) {
            self::SingleUseUsedOnly => 'Bei Einmalgeräten nur „Benutzt melden“',
            self::NoMaintenance => 'Darf „in Wartung“ nicht setzen',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::SingleUseUsedOnly => 'Einmalgeräte darf diese Rolle nicht umbuchen und nicht auf einen anderen Status setzen, nur als benutzt melden.',
            self::NoMaintenance => 'Beim Buchen und Tauschen gibt es für diese Rolle nur „einsatzbereit“, „defekt“ und „benutzt“; „in Wartung“ setzt der Gerätewart.',
        };
    }
}
