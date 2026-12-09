<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Device;

use FirefightingEquipment\Api\V1\DeviceTypes\DeviceTypeActionHandler;
use FirefightingEquipment\Api\V1\Devices\DeviceFields;
use FirefightingEquipment\Device\DeviceFeature;
use FirefightingEquipment\Device\DeviceFeatureStore;
use FirefightingEquipment\Device\DeviceRepository;
use FirefightingEquipment\Device\SwapRule;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Mehrere Merkmale je Ausrüstung mit Tauschregel je Merkmal (docs/PLAN-MERKMALE.md, Wunsch Phil 09.12.2026):
 * spec_ids beim Anlegen und Bearbeiten (spec_id bleibt für alte Apps), features in jeder Antwort, spec = Merkmal mit
 * der kleinsten ID, Verlauf mit allen Namen, Filter „hat das Merkmal“, Suche, Typwechsel leert, Tauschregeln
 * match/keep/any, Export „Merkmale“.
 */
#[CoversClass(DeviceFeature::class)]
#[CoversClass(DeviceFeatureStore::class)]
#[CoversClass(SwapRule::class)]
#[CoversClass(DeviceFields::class)]
#[CoversClass(DeviceTypeActionHandler::class)]
#[CoversClass(DeviceRepository::class)]
final class DeviceFeatureTest extends DeviceApiTestCase
{
    private int $yellow;
    private int $glasses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->yellow = $this->addFeature('gelb', 'keep');
        $this->glasses = $this->addFeature('Maskenbrille', 'any');
    }

    private function addFeature(string $name, ?string $rule = null): int
    {
        $body = ['name' => $name, ...($rule === null ? [] : ['swap_rule' => $rule])];
        $response = $this->api('POST', 'device-types/' . $this->typeId . '/specs', $body);
        self::assertSame(201, $response->statusCode(), $response->body());
        foreach (self::json($response)['device_type']['specs'] as $spec) {
            if ($spec['name'] === $name) {
                return $spec['id'];
            }
        }
        self::fail('Merkmal fehlt: ' . $name);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function swap(int $outId, int $inId, array $extra = []): \FirefightingEquipment\Http\Response
    {
        return $this->api('POST', 'devices/swap', [
            'out' => ['id' => $outId, 'version' => $this->device($outId)['version']],
            'in' => ['id' => $inId, 'version' => $this->device($inId)['version']],
            ...$extra,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function device(int $id): array
    {
        return self::json($this->api('GET', 'devices/' . $id))['device'];
    }

    /**
     * @param array<string, mixed> $device
     *
     * @return list<string>
     */
    private static function names(array $device): array
    {
        return array_map(static fn (array $f): string => $f['name'], $device['features']);
    }

    public function testSwapRuleIsMaintainedAtTheFeature(): void
    {
        $type = self::json($this->api('GET', 'device-types'))['device_types'];
        $specs = array_merge(...array_map(static fn (array $t): array => $t['specs'], $type));
        self::assertSame(
            [['gelb', 'keep', 'Ersatz muss es auch haben'], ['Maskenbrille', 'any', 'Beim Tausch egal']],
            array_map(static fn (array $s): array => [$s['name'], $s['swap_rule'], $s['swap_rule_label']], $specs),
        );
        self::assertSame('match', self::json($this->api('POST', 'device-types/' . $this->typeId . '/specs', ['name' => 'Standard']))['device_type']['specs'][2]['swap_rule']);

        $changed = $this->api('POST', 'device-types/' . $this->typeId . '/specs/' . $this->glasses, ['swap_rule' => 'match']);
        self::assertSame(200, $changed->statusCode(), $changed->body());
        self::assertSame(400, $this->api('POST', 'device-types/' . $this->typeId . '/specs/' . $this->glasses, ['swap_rule' => 'egal'])->statusCode());
        self::assertSame(400, $this->api('POST', 'device-types/' . $this->typeId . '/specs', ['name' => 'gelb, groß'])->statusCode(), 'Komma trennt die CSV-Spalte');
        self::assertSame(400, $this->api('POST', 'device-types/' . $this->typeId . '/specs/' . $this->glasses, ['name' => 'a,b'])->statusCode());
    }

    public function testEquipmentHasSeveralFeatures(): void
    {
        $device = $this->createViaApi('MA-01', ['spec_ids' => [$this->glasses, $this->yellow]]);
        self::assertSame(['gelb', 'Maskenbrille'], self::names($device), 'nach Name');
        self::assertSame(['keep', 'any'], array_map(static fn (array $f): string => $f['swap_rule'], $device['features']));
        self::assertSame(['id' => $this->yellow, 'name' => 'gelb'], $device['spec'], 'kleinste ID für alte Apps');

        $one = $this->createViaApi('MA-02', ['spec_id' => $this->glasses]);
        self::assertSame(['Maskenbrille'], self::names($one), 'spec_id gilt als ein Merkmal');
        self::assertSame([], $this->createViaApi('MA-03', ['spec_id' => null])['features']);

        foreach ([
            ['spec_id' => $this->yellow, 'spec_ids' => [$this->yellow]],
            ['spec_ids' => $this->yellow],
            ['spec_ids' => ['x']],
            ['spec_ids' => [0]],
        ] as $body) {
            $response = $this->api('POST', 'devices', ['identifier' => 'MA-09', 'device_type_id' => $this->typeId, 'location_id' => $this->g1, ...$body]);
            self::assertSame(400, $response->statusCode(), json_encode($body, JSON_THROW_ON_ERROR));
        }
        $foreign = $this->api('POST', 'device-types/' . $this->otherTypeId . '/specs', ['name' => 'Fremd']);
        $response = $this->api('POST', 'devices', ['identifier' => 'MA-09', 'device_type_id' => $this->typeId, 'location_id' => $this->g1, 'spec_ids' => [$this->yellow, 999999]]);
        self::assertSame(400, $response->statusCode(), $foreign->body());
    }

    public function testFeaturesChangeWithHistoryFilterAndSearch(): void
    {
        $device = $this->createViaApi('MA-01', ['spec_ids' => [$this->glasses]]);
        $this->createViaApi('MA-02', ['spec_ids' => [$this->yellow]]);

        $response = $this->api('POST', 'devices/' . $device['id'] . '/fields', ['version' => $device['version'], 'spec_ids' => [$this->yellow, $this->glasses]]);
        self::assertSame(200, $response->statusCode(), $response->body());
        $after = self::json($response)['device'];
        self::assertSame(['gelb', 'Maskenbrille'], self::names($after));
        self::assertSame($device['version'] + 1, $after['version']);

        $same = $this->api('POST', 'devices/' . $device['id'] . '/fields', ['version' => $after['version'], 'spec_ids' => [$this->glasses, $this->yellow]]);
        self::assertSame($after['version'], self::json($same)['device']['version'], 'gleiche Merkmale ändern nichts');

        $field = self::json($this->api('GET', 'devices/' . $device['id'] . '/events'))['events'][0]['field'];
        self::assertSame(['spec', 'Merkmale', 'Maskenbrille', 'gelb, Maskenbrille'], [$field['name'], $field['label'], $field['old'], $field['new']]);

        $withYellow = self::json($this->api('GET', 'devices?spec_id=' . $this->yellow))['devices'];
        self::assertSame(['MA-01', 'MA-02'], array_column($withYellow, 'identifier'));
        $withGlasses = self::json($this->api('GET', 'devices?spec_id=' . $this->glasses))['devices'];
        self::assertSame(['MA-01'], array_column($withGlasses, 'identifier'));
        self::assertSame(['MA-01'], array_column(self::json($this->api('GET', 'devices?q=brille'))['devices'], 'identifier'));

        $csv = self::responseBody($this->sendAny('GET', self::url('immendingen', 'devices/export'), cookie: $this->admin));
        self::assertStringContainsString(';Merkmale;', $csv);
        self::assertStringContainsString('MA-01;;Atemschutzmaske;gelb, Maskenbrille;', $csv);

        $radio = $this->createDeviceType($this->tenantId, ['name' => 'Funkgerät']);
        $typeChange = $this->api('POST', 'devices/' . $device['id'] . '/fields', ['version' => $after['version'] + 0, 'device_type_id' => $radio]);
        self::assertSame(200, $typeChange->statusCode(), $typeChange->body());
        self::assertSame([], self::json($typeChange)['device']['features'], 'Typwechsel leert die Merkmale');
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM fe_device_features WHERE device_id = ' . $device['id'])->fetchColumn());
    }

    public function testSwapFollowsTheRuleOfEachFeature(): void
    {
        // gelb: Ersatz muss es auch haben; Maskenbrille: beim Tausch egal; Standard: muss gleich sein
        $standard = $this->addFeature('Standard');
        $inGlasses = $this->createViaApi('MA-01', ['location_id' => $this->hlf, 'spec_ids' => [$this->glasses]]);
        $inYellow = $this->createViaApi('MA-02', ['location_id' => $this->hlf, 'spec_ids' => [$this->yellow]]);
        $inPlain = $this->createViaApi('MA-03', ['location_id' => $this->hlf]);
        $spareYellow = $this->createViaApi('MA-11', ['location_id' => $this->room, 'spec_ids' => [$this->yellow, $this->glasses]]);
        $sparePlain = $this->createViaApi('MA-12', ['location_id' => $this->room]);
        $spareStandard = $this->createViaApi('MA-13', ['location_id' => $this->room, 'spec_ids' => [$standard]]);

        $denied = $this->swap($inYellow['id'], $sparePlain['id']);
        self::assertSame(409, $denied->statusCode());
        self::assertSame('MA-02 (gelb) lässt sich nicht durch MA-12 (ohne Merkmale) ersetzen: Der Ersatz muss auch „gelb“ haben.', self::json($denied)['message']);
        $deniedStandard = $this->swap($inPlain['id'], $spareStandard['id']);
        self::assertSame(409, $deniedStandard->statusCode(), 'Standard muss gleich sein');
        self::assertStringContainsString('Beim Merkmal „Standard“ müssen beide gleich sein.', self::json($deniedStandard)['message']);

        self::assertSame(200, $this->swap($inGlasses['id'], $sparePlain['id'])->statusCode(), 'Maskenbrille gegen ohne');
        self::assertSame(200, $this->swap($inPlain['id'], $spareYellow['id'])->statusCode(), 'ohne gegen gelb mit Maskenbrille');
    }
}
