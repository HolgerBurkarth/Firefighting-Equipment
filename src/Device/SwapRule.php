<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Tauschregel eines Merkmals (fe_device_type_specs.swap_rule, docs/PLAN-MERKMALE.md): wann der Ersatz beim Tausch
 * zur herausgehenden Ausrüstung passt.
 */
enum SwapRule: string
{
    /** beide haben das Merkmal oder beide nicht (Standard) */
    case Match = 'match';
    /** hat die herausgehende es, muss der Ersatz es haben */
    case Keep = 'keep';
    /** beim Tausch egal */
    case Any = 'any';

    public function label(): string
    {
        return match ($this) {
            self::Match => 'Muss gleich sein',
            self::Keep => 'Ersatz muss es auch haben',
            self::Any => 'Beim Tausch egal',
        };
    }

    /**
     * Erfüllen herausgehende ($out) und Ersatz ($in) die Regel?
     */
    public function allows(bool $out, bool $in): bool
    {
        return match ($this) {
            self::Match => $out === $in,
            self::Keep => !$out || $in,
            self::Any => true,
        };
    }
}
