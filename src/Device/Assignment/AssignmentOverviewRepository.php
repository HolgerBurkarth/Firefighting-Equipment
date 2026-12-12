<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device\Assignment;

use FirefightingEquipment\Permission\Action;
use FirefightingEquipment\Permission\PermissionRepository;
use FirefightingEquipment\Tenant\Tenant;

/**
 * Zusatzangaben der Übersicht „Zuordnungen“ (Wunsch Holger 12.12.2026, T31): wo die zugeordnete Ausrüstung ist (Standort
 * der Ebene 1 mit Art und Aufgabe, für die Ansicht „Nach Ort“) und welche Geräteträger noch nichts zugeordnet haben.
 * Nur lesend.
 */
final readonly class AssignmentOverviewRepository
{
    public function __construct(private \PDO $pdo)
    {
    }

    /**
     * Standort der Ebene 1 je Standort (ein Fach gehört zu seinem Fahrzeug bzw. Raum).
     *
     * @param list<int> $locationIds
     *
     * @return array<int, array{id: int, name: string, kind: string, task: ?string}> Standort-ID → Ort
     */
    public function places(Tenant $tenant, array $locationIds): array
    {
        $ids = array_values(array_unique($locationIds));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT l.id AS location_id, p.id, p.name, p.kind, p.task FROM fe_locations l'
            . ' JOIN fe_locations p ON p.id = COALESCE(l.parent_id, l.id) AND p.tenant_id = l.tenant_id'
            . ' WHERE l.tenant_id = ? AND l.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
        );
        $stmt->execute([$tenant->id, ...$ids]);
        $places = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $places[(int) $row['location_id']] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'kind' => (string) $row['kind'],
                'task' => $row['task'] === null ? null : (string) $row['task'],
            ];
        }

        return $places;
    }

    /**
     * Geräteträger ohne Zuordnung: aktive, nicht gesperrte Konten der Kontoart `user`, deren Rolle „Mir zuordnen“ darf und
     * denen keine (nicht ausgesonderte) Ausrüstung zugeordnet ist. Gezählt wird über alle Ausrüstungen, nicht nur die
     * sichtbaren (sonst erschiene jemand mit Maske außerhalb des Datenfilters als „ohne“). Nach Name.
     *
     * @return list<array{id: int, name: string}>
     */
    public function wearersWithout(Tenant $tenant): array
    {
        [$grants, $params] = PermissionRepository::grantsActionSql('u', Action::DeviceAssignSelf);
        $stmt = $this->pdo->prepare(
            'SELECT u.id, COALESCE(u.display_name, u.name) AS name FROM fe_users u'
            . " WHERE u.tenant_id = ? AND u.role = 'user' AND u.status = 'active' AND u.locked_at IS NULL AND " . $grants
            . ' AND NOT EXISTS (SELECT 1 FROM fe_devices d WHERE d.tenant_id = u.tenant_id AND d.assigned_to = u.id'
            . " AND d.status <> 'retired')"
            . ' ORDER BY NATURAL_SORT_KEY(COALESCE(u.display_name, u.name)), u.id',
        );
        $stmt->execute([$tenant->id, ...$params]);

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $stmt->fetchAll(\PDO::FETCH_ASSOC),
        );
    }
}
