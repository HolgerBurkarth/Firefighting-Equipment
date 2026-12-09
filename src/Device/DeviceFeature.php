<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Merkmal einer Ausrüstung (fe_device_features, docs/PLAN-MERKMALE.md), z. B. „gelb“ oder „Maskenbrille“: ein Wert
 * aus der Liste des Ausrüstungstyps (fe_device_type_specs) mit seiner Tauschregel.
 */
final readonly class DeviceFeature
{
    /** Trennzeichen in Anzeige, Verlauf und CSV („gelb, Maskenbrille“) */
    public const string SEPARATOR = ', ';

    public function __construct(
        public int $id,
        public string $name,
        public SwapRule $swapRule = SwapRule::Match,
        public bool $requiresRelease = false,
    ) {
    }

    /**
     * Namen nach Name sortiert, durch Komma getrennt; null ohne Merkmale.
     *
     * @param list<self> $features
     */
    public static function text(array $features): ?string
    {
        if ($features === []) {
            return null;
        }
        $names = array_map(static fn (self $f): string => $f->name, $features);
        usort($names, static fn (string $a, string $b): int => strnatcasecmp($a, $b));

        return implode(self::SEPARATOR, $names);
    }

    /**
     * Warum der Ersatz $in nicht zu $out passt (Tauschregeln der Merkmale beider); null = passt. Der Typ wird nicht
     * geprüft.
     *
     * @param list<self> $out
     * @param list<self> $in
     */
    public static function swapMismatch(array $out, array $in): ?self
    {
        $outIds = array_map(static fn (self $f): int => $f->id, $out);
        $inIds = array_map(static fn (self $f): int => $f->id, $in);
        // zuerst die Merkmale der herausgehenden Ausrüstung (die Meldung nennt dann deren Merkmal), je nach ID
        $sorted = static function (array $features): array {
            usort($features, static fn (self $a, self $b): int => $a->id <=> $b->id);

            return $features;
        };
        $all = [];
        foreach ([...$sorted($out), ...$sorted($in)] as $feature) {
            $all[$feature->id] ??= $feature;
        }
        foreach ($all as $id => $feature) {
            if (!$feature->swapRule->allows(in_array($id, $outIds, true), in_array($id, $inIds, true))) {
                return $feature;
            }
        }

        return null;
    }
}
