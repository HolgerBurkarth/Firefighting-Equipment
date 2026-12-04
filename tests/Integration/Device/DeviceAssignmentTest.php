<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Device;

use FirefightingEquipment\Api\V1\Devices\AssignmentListHandler;
use FirefightingEquipment\Api\V1\Devices\DeviceAssignSelfHandler;
use FirefightingEquipment\Api\V1\Users\UserReleasesHandler;
use FirefightingEquipment\Device\Assignment\SpecReleaseRepository;
use FirefightingEquipment\Device\DeviceRepository;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Freigaben und Zuordnung Ausrüstung → Person (Maskenverwaltung, M3): „Mir zuordnen“ nur mit Freigabe, je Konto und
 * Typ eine Zuordnung (die bisherige wird „benutzt“ gemeldet), Ende bei benutzt, defekt, Verleih und Aussondern,
 * Zuordnung durch den Admin, Freigaben je Konto, Übersicht „Zuordnungen“.
 */
#[CoversClass(DeviceAssignSelfHandler::class)]
#[CoversClass(AssignmentListHandler::class)]
#[CoversClass(UserReleasesHandler::class)]
#[CoversClass(SpecReleaseRepository::class)]
#[CoversClass(DeviceRepository::class)]
final class DeviceAssignmentTest extends DeviceApiTestCase
{
    private int $standard;
    private int $glasses;
    private int $wearerId;
    private string $wearer;

    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame(200, $this->api('POST', 'device-types/' . $this->typeId . '/personal', ['personal' => true])->statusCode());
        $this->standard = $this->addSpec('Standard', false);
        $this->glasses = $this->addSpec('Maskenbrille', true);

        $roleId = $this->insert('fe_roles', ['tenant_id' => $this->tenantId, 'name' => 'Geräteträger']);
        $this->insert('fe_role_areas', ['role_id' => $roleId, 'tenant_id' => $this->tenantId, 'area' => 'search', 'level' => 'read']);
        foreach (['book.move', 'book.status', 'device.assign_self'] as $action) {
            $this->insert('fe_role_actions', ['role_id' => $roleId, 'tenant_id' => $this->tenantId, 'action' => $action]);
        }
        $this->wearerId = $this->account('immendingen', 'traeger@example.org', ['role_id' => $roleId, 'display_name' => 'Anna Träger']);
        $this->wearer = $this->loginCookie('immendingen', 'traeger@example.org');
    }

    private function addSpec(string $name, bool $release): int
    {
        $response = $this->api('POST', 'device-types/' . $this->typeId . '/specs', ['name' => $name, 'requires_release' => $release]);
        self::assertSame(201, $response->statusCode(), $response->body());
        foreach (self::json($response)['device_type']['specs'] as $spec) {
            if ($spec['name'] === $name) {
                return $spec['id'];
            }
        }
        self::fail('Spezifikation fehlt');
    }

    /**
     * @return array<string, mixed>
     */
    private function device(int $id): array
    {
        return self::json($this->api('GET', 'devices/' . $id))['device'];
    }

    /**
     * @return \FirefightingEquipment\Http\JsonResponse
     */
    private function assignSelf(int $id, ?string $cookie = null)
    {
        return $this->api('POST', 'devices/' . $id . '/assign-self', ['version' => $this->device($id)['version']], $cookie ?? $this->wearer);
    }

    public function testAssignSelfNeedsTheReleaseOfTheSpec(): void
    {
        $mask = $this->createViaApi('MA-01', ['spec_id' => $this->glasses]);

        $denied = $this->assignSelf($mask['id']);
        self::assertSame(409, $denied->statusCode());
        self::assertStringContainsString('Freigabe', self::json($denied)['message']);

        $released = $this->api('POST', 'users/' . $this->wearerId . '/releases', ['spec_ids' => [$this->glasses]]);
        self::assertSame(200, $released->statusCode(), $released->body());
        self::assertSame([$this->glasses], self::json($released)['user']['releases']);

        $ok = $this->assignSelf($mask['id']);
        self::assertSame(200, $ok->statusCode(), $ok->body());
        self::assertSame(['id' => $this->wearerId, 'name' => 'Anna Träger'], self::json($ok)['device']['assigned_to']);
        self::assertNull(self::json($ok)['previous']);
        $last = $this->events($mask['id'])[count($this->events($mask['id'])) - 1];
        self::assertSame(['field_changed', 'assigned_to', null, 'Anna Träger'], [$last['event_type'], $last['field'], $last['old_value'], $last['new_value']]);

        // Wiederholt: nichts geändert.
        $again = $this->assignSelf($mask['id']);
        self::assertSame(200, $again->statusCode());
        self::assertSame(self::json($ok)['device']['version'], self::json($again)['device']['version']);
    }

    public function testSpecWithoutReleaseNeedsNone(): void
    {
        $mask = $this->createViaApi('MA-01', ['spec_id' => $this->standard]);
        self::assertSame(200, $this->assignSelf($mask['id'])->statusCode());
        $plain = $this->createViaApi('MA-02');
        $replaced = $this->assignSelf($plain['id']);
        self::assertSame(200, $replaced->statusCode(), $replaced->body());
        self::assertSame($mask['id'], self::json($replaced)['previous']['id']);
    }

    public function testNewMaskReplacesTheOldOneWhichIsReportedUsed(): void
    {
        $collection = $this->createLocation($this->tenantId, ['name' => 'Sammelstelle', 'kind' => 'room']);
        $this->pdo()->prepare("UPDATE fe_locations SET task = 'collection', collection_accepts = 'both' WHERE id = ?")->execute([$collection]);
        $old = $this->createViaApi('MA-01', ['spec_id' => $this->standard]);
        $new = $this->createViaApi('MA-02', ['spec_id' => $this->standard]);
        self::assertSame(200, $this->assignSelf($old['id'])->statusCode());

        $response = $this->assignSelf($new['id']);
        self::assertSame(200, $response->statusCode(), $response->body());
        $previous = self::json($response)['previous'];
        self::assertSame([$old['id'], 'used', $collection, null], [$previous['id'], $previous['status'], $previous['location']['id'], $previous['assigned_to']]);
        self::assertSame($this->wearerId, self::json($response)['device']['assigned_to']['id']);
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_devices WHERE assigned_to IS NOT NULL')->fetchColumn());
    }

    public function testOnlyReadyUnassignedPersonalEquipment(): void
    {
        $other = $this->createViaApi('MA-01');
        self::assertSame(200, $this->assignSelf($other['id'], $this->admin)->statusCode());
        $taken = $this->assignSelf($other['id']);
        self::assertSame(409, $taken->statusCode());
        self::assertStringContainsString('schon', self::json($taken)['message']);

        $defective = $this->createViaApi('MA-02', ['status' => 'defective', 'comment' => 'Ventil kaputt']);
        self::assertSame(409, $this->assignSelf($defective['id'])->statusCode());

        $radio = $this->createDeviceType($this->tenantId, ['name' => 'Funkgerät']);
        $set = $this->createViaApi('FU-01', ['device_type_id' => $radio]);
        $notPersonal = $this->assignSelf($set['id']);
        self::assertSame(409, $notPersonal->statusCode());
        self::assertStringContainsString('nicht persönlich', self::json($notPersonal)['message']);

        self::assertSame(403, $this->assignSelf($set['id'], $this->user)->statusCode());
    }

    public function testAssignmentEndsOnDefectiveUsedAndRetire(): void
    {
        $a = $this->createViaApi('MA-01');
        $b = $this->createViaApi('MA-02');
        self::assertSame(200, $this->assignSelf($a['id'])->statusCode());
        $defect = $this->api('POST', 'devices/' . $a['id'] . '/state', ['version' => $this->device($a['id'])['version'], 'status' => 'defective', 'comment' => 'Riss im Glas']);
        self::assertSame(200, $defect->statusCode(), $defect->body());
        self::assertNull(self::json($defect)['device']['assigned_to']);

        self::assertSame(200, $this->assignSelf($b['id'])->statusCode());
        $retire = $this->api('POST', 'devices/' . $b['id'] . '/retire', ['version' => $this->device($b['id'])['version']]);
        self::assertSame(200, $retire->statusCode(), $retire->body());
        self::assertNull(self::json($retire)['device']['assigned_to']);
    }

    public function testAssignmentEndsWhenLent(): void
    {
        $borrower = $this->createLocation($this->tenantId, ['name' => 'Hattingen', 'kind' => 'external']);
        $this->insert('fe_tenant_location_tasks', ['tenant_id' => $this->tenantId, 'task' => 'borrower', 'enabled' => 1]);
        $this->pdo()->prepare("UPDATE fe_locations SET task = 'borrower' WHERE id = ?")->execute([$borrower]);
        $mask = $this->createViaApi('MA-01');
        self::assertSame(200, $this->assignSelf($mask['id'])->statusCode());

        $moved = $this->api('POST', 'devices/' . $mask['id'] . '/state', ['version' => $this->device($mask['id'])['version'], 'location_id' => $borrower]);
        self::assertSame(200, $moved->statusCode(), $moved->body());
        self::assertNull(self::json($moved)['device']['assigned_to']);
    }

    public function testAdminAssignsAndReassigns(): void
    {
        $mask = $this->createViaApi('MA-01', ['spec_id' => $this->glasses]);
        $response = $this->api('POST', 'devices/' . $mask['id'] . '/fields', ['version' => $mask['version'], 'assigned_to_id' => $this->wearerId]);
        self::assertSame(200, $response->statusCode(), $response->body());
        self::assertSame($this->wearerId, self::json($response)['device']['assigned_to']['id']);

        // Zweite Maske desselben Typs an dieselbe Person: die erste verliert die Zuordnung, Standort und Status bleiben.
        $second = $this->createViaApi('MA-02');
        $moved = $this->api('POST', 'devices/' . $second['id'] . '/fields', ['version' => $second['version'], 'assigned_to_id' => $this->wearerId]);
        self::assertSame(200, $moved->statusCode(), $moved->body());
        $first = $this->device($mask['id']);
        self::assertSame([null, 'ready'], [$first['assigned_to'], $first['status']]);

        $cleared = $this->api('POST', 'devices/' . $second['id'] . '/fields', ['version' => $this->device($second['id'])['version'], 'assigned_to_id' => null]);
        self::assertSame(200, $cleared->statusCode());
        self::assertNull(self::json($cleared)['device']['assigned_to']);

        $unknown = $this->api('POST', 'devices/' . $second['id'] . '/fields', ['version' => $this->device($second['id'])['version'], 'assigned_to_id' => 999999]);
        self::assertSame(400, $unknown->statusCode());
        self::assertSame(403, $this->api('POST', 'devices/' . $second['id'] . '/fields', ['version' => 1, 'assigned_to_id' => $this->userId], $this->user)->statusCode());
    }

    public function testTypeChangeEndsTheAssignment(): void
    {
        $mask = $this->createViaApi('MA-01');
        self::assertSame(200, $this->assignSelf($mask['id'])->statusCode());
        $radio = $this->createDeviceType($this->tenantId, ['name' => 'Funkgerät']);
        $changed = $this->api('POST', 'devices/' . $mask['id'] . '/fields', ['version' => $this->device($mask['id'])['version'], 'device_type_id' => $radio]);
        self::assertSame(200, $changed->statusCode(), $changed->body());
        self::assertNull(self::json($changed)['device']['assigned_to']);
    }

    public function testReleasesAreValidated(): void
    {
        self::assertSame(400, $this->api('POST', 'users/' . $this->wearerId . '/releases', ['spec_ids' => [$this->standard]])->statusCode());
        self::assertSame(400, $this->api('POST', 'users/' . $this->wearerId . '/releases', ['spec_ids' => 'x'])->statusCode());
        self::assertSame(400, $this->api('POST', 'users/' . $this->wearerId . '/releases', [])->statusCode());
        self::assertSame(404, $this->api('POST', 'users/999999/releases', ['spec_ids' => []])->statusCode());
        self::assertSame(403, $this->api('POST', 'users/' . $this->wearerId . '/releases', ['spec_ids' => []], $this->user)->statusCode());

        self::assertSame(200, $this->api('POST', 'users/' . $this->wearerId . '/releases', ['spec_ids' => [$this->glasses]])->statusCode());
        $emptied = $this->api('POST', 'users/' . $this->wearerId . '/releases', ['spec_ids' => []]);
        self::assertSame([], self::json($emptied)['user']['releases']);
    }

    public function testOverviewListsAssignmentsWithFilters(): void
    {
        $a = $this->createViaApi('MA-01', ['spec_id' => $this->standard]);
        $b = $this->createViaApi('MA-02', ['spec_id' => $this->glasses]);
        $this->createViaApi('MA-03');
        self::assertSame(200, $this->assignSelf($a['id'])->statusCode());
        // Auch der Admin braucht für sich selbst die Freigabe.
        self::assertSame(409, $this->assignSelf($b['id'], $this->admin)->statusCode());
        self::assertSame(200, $this->api('POST', 'users/' . $this->adminId . '/releases', ['spec_ids' => [$this->glasses]])->statusCode());
        self::assertSame(200, $this->assignSelf($b['id'], $this->admin)->statusCode());

        $all = self::json($this->api('GET', 'assignments'));
        self::assertSame(['MA-02', 'MA-01'], array_map(static fn (array $d): string => $d['identifier'], $all['devices']), 'nach Konto: Admin zuerst');
        self::assertSame(['Atemschutzmaske'], array_map(static fn (array $t): string => $t['name'], $all['device_types']));
        self::assertTrue($all['device_types'][0]['personal']);

        $glasses = self::json($this->api('GET', 'assignments?spec_id=' . $this->glasses));
        self::assertSame(['MA-02'], array_map(static fn (array $d): string => $d['identifier'], $glasses['devices']));
        self::assertSame(400, $this->api('GET', 'assignments?spec_id=x')->statusCode());
        self::assertSame(403, $this->api('GET', 'assignments', null, $this->user)->statusCode());
    }
}
