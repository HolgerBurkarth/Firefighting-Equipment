<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Device;

use FirefightingEquipment\Api\V1\Devices\DeviceBulkHandler;
use FirefightingEquipment\Api\V1\Devices\DeviceStateHandler;
use FirefightingEquipment\Api\V1\Devices\DeviceSwapHandler;
use FirefightingEquipment\Device\NoMaintenanceGuard;
use FirefightingEquipment\Permission\Restriction;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Einschränkung „Darf „in Wartung“ nicht setzen“ (Maskenverwaltung, M2, Anmerkung Phil): Eine Rolle mit
 * restrict_no_maintenance bekommt beim Buchen (online und offline), in der Sammelaktion und beim Tausch mit
 * „in Wartung“ 403 restricted_action; andere Status gehen, die Rolle Admin ist nie eingeschränkt.
 */
#[CoversClass(NoMaintenanceGuard::class)]
#[CoversClass(DeviceStateHandler::class)]
#[CoversClass(DeviceBulkHandler::class)]
#[CoversClass(DeviceSwapHandler::class)]
#[CoversClass(Restriction::class)]
final class NoMaintenanceRestrictionTest extends DeviceApiTestCase
{
    private function traeger(bool $restricted = true): string
    {
        $email = $restricted ? 'traeger@example.org' : 'frei@example.org';
        $roleId = $this->insert('fe_roles', ['tenant_id' => $this->tenantId, 'name' => 'Träger ' . $email, 'restrict_no_maintenance' => (int) $restricted]);
        foreach (['search' => 'read', 'devices' => 'write'] as $area => $level) {
            $this->insert('fe_role_areas', ['role_id' => $roleId, 'tenant_id' => $this->tenantId, 'area' => $area, 'level' => $level]);
        }
        foreach (['book.move', 'book.status', 'devices.bulk', 'device.swap'] as $action) {
            $this->insert('fe_role_actions', ['role_id' => $roleId, 'tenant_id' => $this->tenantId, 'action' => $action]);
        }
        $this->account('immendingen', $email, ['role_id' => $roleId]);

        return $this->loginCookie('immendingen', $email);
    }

    public function testBookingWithMaintenanceIsRejectedOtherStatusesWork(): void
    {
        $cookie = $this->traeger();
        $device = $this->createViaApi('MA-01');

        $online = $this->api('POST', 'devices/' . $device['id'] . '/state', ['version' => 1, 'status' => 'maintenance'], $cookie);
        self::assertSame(403, $online->statusCode(), $online->body());
        self::assertSame(['restricted_action', NoMaintenanceGuard::MESSAGE], [self::json($online)['error'], self::json($online)['message']]);

        $offline = $this->api('POST', 'devices/' . $device['id'] . '/state', [
            'version' => 1,
            'status' => 'maintenance',
            'client_ref' => '0b8f0c0e-1d2e-4f30-9a41-5b6c7d8e9f01',
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
        ], $cookie);
        self::assertSame(403, $offline->statusCode(), $offline->body());
        self::assertCount(1, $this->events($device['id']), 'nichts gebucht');

        $defective = $this->api('POST', 'devices/' . $device['id'] . '/state', ['version' => 1, 'status' => 'defective', 'comment' => 'Ventil undicht'], $cookie);
        self::assertSame(200, $defective->statusCode(), $defective->body());

        $free = $this->api('POST', 'devices/' . $device['id'] . '/state', ['version' => 2, 'status' => 'maintenance'], $this->traeger(false));
        self::assertSame(200, $free->statusCode(), 'ohne Einschränkung erlaubt');
        $admin = $this->api('POST', 'devices/' . $device['id'] . '/state', ['version' => 3, 'status' => 'ready']);
        self::assertSame(200, $admin->statusCode());
        self::assertSame(200, $this->api('POST', 'devices/' . $device['id'] . '/state', ['version' => 4, 'status' => 'maintenance'])->statusCode(), 'Admin darf');
    }

    public function testBulkRejectsOnlyTheMaintenanceEntries(): void
    {
        $cookie = $this->traeger();
        $a = $this->createViaApi('MA-01');
        $b = $this->createViaApi('MA-02');

        $response = $this->api('POST', 'devices/bulk/state', ['devices' => [
            ['id' => $a['id'], 'version' => 1, 'status' => 'maintenance'],
            ['id' => $b['id'], 'version' => 1, 'status' => 'defective'],
        ], 'comment' => 'Nach der Übung'], $cookie);

        self::assertSame(200, $response->statusCode(), $response->body());
        $results = self::json($response)['results'];
        self::assertSame(['error', 'applied'], array_column($results, 'outcome'));
        self::assertSame('restricted_action', $results[0]['error']['error']);
    }

    public function testSwapWithMaintenanceIsRejected(): void
    {
        $cookie = $this->traeger();
        $out = $this->createViaApi('MA-01');
        $in = $this->createViaApi('MA-02', ['location_id' => $this->room]);

        $response = $this->api('POST', 'devices/swap', [
            'out' => ['id' => $out['id'], 'version' => 1],
            'in' => ['id' => $in['id'], 'version' => 1],
            'out_status' => 'maintenance',
        ], $cookie);

        self::assertSame(403, $response->statusCode(), $response->body());
        self::assertSame('restricted_action', self::json($response)['error']);
        self::assertCount(1, $this->events($out['id']));

        $used = $this->api('POST', 'devices/swap', [
            'out' => ['id' => $out['id'], 'version' => 1],
            'in' => ['id' => $in['id'], 'version' => 1],
            'out_status' => 'used',
        ], $cookie);
        self::assertSame(200, $used->statusCode(), $used->body());
    }

    public function testPermissionsListTheRestrictionAndAdminNeverHasIt(): void
    {
        $me = self::json($this->api('GET', 'auth/me', null, $this->traeger()))['permissions'];
        self::assertSame(['no_maintenance'], $me['restrictions']);
        self::assertSame([], self::json($this->api('GET', 'auth/me'))['permissions']['restrictions']);

        $this->expectException(\PDOException::class);
        $this->pdo()->prepare("UPDATE fe_roles SET restrict_no_maintenance = 1 WHERE tenant_id = ? AND system_key = 'admin'")->execute([$this->tenantId]);
    }
}
