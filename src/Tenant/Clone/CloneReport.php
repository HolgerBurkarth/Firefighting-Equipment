<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tenant\Clone;

/**
 * Ergebnis eines Klons (bzw. Probelaufs): neu angelegte Zeilen je Tabelle, mit vorhandenen
 * zusammengeführte Einträge (Name), Nummern der Live-Testausrüstung in der Quelle.
 */
final class CloneReport
{
    /** @var array<string, int> Tabelle → neue Zeilen */
    public array $added = [];

    /** @var array<string, list<string>> Tabelle → Namen der zusammengeführten Einträge */
    public array $mergedNames = [];

    /** @var list<string> Nummern M90–M99 in der Quelle */
    public array $liveTestIdentifiers = [];

    public function add(string $table, int $count): void
    {
        $this->added[$table] = ($this->added[$table] ?? 0) + $count;
    }

    public function merged(string $table, string $name): void
    {
        $this->mergedNames[$table][] = $name;
    }

    public function count(string $table): int
    {
        return $this->added[$table] ?? 0;
    }
}
