<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Device;

use FirefightingEquipment\Api\V1\DeviceTypes\DeviceTypeActionHandler;
use FirefightingEquipment\Api\V1\DeviceTypes\DeviceTypeJson;
use FirefightingEquipment\Device\DeviceRepository;
use FirefightingEquipment\Device\DeviceTypeRepository;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Spezifikation je Ausrüstungstyp (Maskenverwaltung, M1): Werte am Typ pflegen (anlegen, umbenennen,
 * „nur mit Freigabe“, deaktivieren), an der Ausrüstung setzen (nur Werte des eigenen Typs), Typwechsel
 * leert sie, Filter und Suche der Liste, Verlauf field_changed mit Feld spec.
 */
#[CoversClass(DeviceTypeActionHandler::class)]
#[CoversClass(DeviceTypeJson::class)]
#[CoversClass(DeviceTypeRepository::class)]
#[CoversClass(DeviceRepository::class)]
final class DeviceSpecTest extends DeviceApiTestCase
{
    /**
     * @return array<string, mixed> Typ nach dem Anlegen
     */
    private function addSpec(int $typeId, string $name, bool $release = false): array
    {
        $response = $this->api('POST', 'device-types/' . $typeId . '/specs', ['name' => $name, 'requires_release' => $release]);
        self::assertSame(201, $response->statusCode(), $response->body());

        return self::json($response)['device_type'];
    }

    private function specId(int $typeId, string $name): int
    {
        foreach (self::json($this->api('GET', 'device-types?include_inactive=1'))['device_types'] as $type) {
            foreach ($type['id'] === $typeId ? $type['specs'] : [] as $spec) {
                if ($spec['name'] === $name) {
                    return $spec['id'];
                }
            }
        }
        self::fail('Spezifikation fehlt: ' . $name);
    }

    public function testSpecsAreMaintainedPerType(): void
    {
        $this->addSpec($this->typeId, 'Standard');
        $type = $this->addSpec($this->typeId, 'Maskenbrille', true);
        self::assertSame([['Maskenbrille', true, true], ['Standard', false, true]], array_map(
            static fn (array $s): array => [$s['name'], $s['requires_release'], $s['active']],
            $type['specs'],
        ));

        $duplicate = $this->api('POST', 'device-types/' . $this->typeId . '/specs', ['name' => 'standard']);
        self::assertSame(409, $duplicate->statusCode());
        self::assertSame('name_taken', self::json($duplicate)['error']);

        $id = $this->specId($this->typeId, 'Maskenbrille');
        $updated = $this->api('POST', 'device-types/' . $this->typeId . '/specs/' . $id, ['name' => 'Gelbe Maske', 'requires_release' => false, 'active' => false]);
        self::assertSame(200, $updated->statusCode(), $updated->body());
        self::assertSame(['Gelbe Maske', false, false], [
            self::json($updated)['device_type']['specs'][0]['name'],
            self::json($updated)['device_type']['specs'][0]['requires_release'],
            self::json($updated)['device_type']['specs'][0]['active'],
        ]);

        self::assertSame(400, $this->api('POST', 'device-types/' . $this->typeId . '/specs/' . $id, [])->statusCode());
        self::assertSame(400, $this->api('POST', 'device-types/' . $this->typeId . '/specs/' . $id, ['x' => 1])->statusCode());
        $radio = $this->createDeviceType($this->tenantId, ['name' => 'Funkgerät']);
        self::assertSame(404, $this->api('POST', 'device-types/' . $radio . '/specs/' . $id, ['active' => true])->statusCode());
        self::assertSame(404, $this->api('POST', 'device-types/' . $this->otherTypeId . '/specs', ['name' => 'X'])->statusCode());
        self::assertSame(403, $this->api('POST', 'device-types/' . $this->typeId . '/specs', ['name' => 'X'], $this->user)->statusCode());
    }

    public function testDeviceGetsSpecOfItsOwnTypeOnly(): void
    {
        $this->addSpec($this->typeId, 'Standard');
        $standard = $this->specId($this->typeId, 'Standard');
        $radio = $this->createDeviceType($this->tenantId, ['name' => 'Funkgerät']);
        $this->addSpec($radio, 'Handfunk');
        $foreign = $this->specId($radio, 'Handfunk');

        $device = $this->createViaApi('MA-01', ['spec_id' => $standard]);
        self::assertSame(['id' => $standard, 'name' => 'Standard'], $device['spec']);

        $wrong = $this->api('POST', 'devices', ['identifier' => 'MA-02', 'device_type_id' => $this->typeId, 'location_id' => $this->g1, 'spec_id' => $foreign]);
        self::assertSame(400, $wrong->statusCode());

        $this->addSpec($this->typeId, 'Maskenbrille');
        $glasses = $this->specId($this->typeId, 'Maskenbrille');
        $changed = $this->api('POST', 'devices/' . $device['id'] . '/fields', ['version' => 1, 'spec_id' => $glasses]);
        self::assertSame(200, $changed->statusCode(), $changed->body());
        self::assertSame('Maskenbrille', self::json($changed)['device']['spec']['name']);

        // Typwechsel leert die Spezifikation (eigener Eintrag im Verlauf).
        $retyped = $this->api('POST', 'devices/' . $device['id'] . '/fields', ['version' => 2, 'device_type_id' => $radio]);
        self::assertSame(200, $retyped->statusCode(), $retyped->body());
        self::assertNull(self::json($retyped)['device']['spec']);

        $events = array_slice($this->events($device['id']), 1);
        self::assertSame([
            ['spec', 'Standard', 'Maskenbrille'],
            ['device_type', 'Atemschutzmaske', 'Funkgerät'],
            ['spec', 'Maskenbrille', null],
        ], array_map(static fn (array $e): array => [$e['field'], $e['old_value'], $e['new_value']], $events));
    }

    public function testInactiveSpecIsNoNewTargetButMayStay(): void
    {
        $this->addSpec($this->typeId, 'Standard');
        $standard = $this->specId($this->typeId, 'Standard');
        $device = $this->createViaApi('MA-01', ['spec_id' => $standard]);
        $this->api('POST', 'device-types/' . $this->typeId . '/specs/' . $standard, ['active' => false]);

        $new = $this->api('POST', 'devices', ['identifier' => 'MA-02', 'device_type_id' => $this->typeId, 'location_id' => $this->g1, 'spec_id' => $standard]);
        self::assertSame(409, $new->statusCode());
        self::assertSame('rule_violation', self::json($new)['error']);

        $keep = $this->api('POST', 'devices/' . $device['id'] . '/fields', ['version' => 1, 'spec_id' => $standard, 'note' => 'x']);
        self::assertSame(200, $keep->statusCode(), $keep->body());

        $clear = $this->api('POST', 'devices/' . $device['id'] . '/fields', ['version' => 2, 'spec_id' => null]);
        self::assertSame(200, $clear->statusCode(), $clear->body());
        self::assertNull(self::json($clear)['device']['spec']);
    }

    public function testListFiltersAndSearchesBySpec(): void
    {
        $this->addSpec($this->typeId, 'Standard');
        $this->addSpec($this->typeId, 'Gelbe Maske');
        $this->createViaApi('MA-01', ['spec_id' => $this->specId($this->typeId, 'Standard')]);
        $this->createViaApi('MA-02', ['spec_id' => $this->specId($this->typeId, 'Gelbe Maske')]);
        $this->createViaApi('MA-03');

        $filtered = self::json($this->api('GET', 'devices?spec_id=' . $this->specId($this->typeId, 'Gelbe Maske')));
        self::assertSame(['MA-02'], array_column($filtered['devices'], 'identifier'));

        $found = self::json($this->api('GET', 'devices?q=gelbe'));
        self::assertSame(['MA-02'], array_column($found['devices'], 'identifier'));
        self::assertSame('Gelbe Maske', $found['devices'][0]['spec']['name']);
    }
}
