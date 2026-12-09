<?php

declare(strict_types=1);

namespace FirefightingEquipment\Tests\Integration\Import;

use FirefightingEquipment\Device\Import\DeviceImport;
use FirefightingEquipment\Device\Import\DeviceImportPlanner;
use FirefightingEquipment\Device\Import\ImportRow;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Spalte „Spezifikation“ im CSV-Import (Maskenverwaltung, M1): Wert über den Namen innerhalb des Typs der Zeile
 * (ohne Groß- und Kleinschreibung), leer = keine, ohne Spalte bleibt sie, ein Typwechsel ohne Angabe leert sie;
 * unbekannt oder deaktiviert ist ein Fehler der Zeile; der Export liefert sie wieder.
 */
#[CoversClass(DeviceImport::class)]
#[CoversClass(DeviceImportPlanner::class)]
#[CoversClass(ImportRow::class)]
final class DeviceImportSpecTest extends ImportApiTestCase
{
    private const string SPEC_HEADER = 'Nummer;Ausrüstungstyp;Spezifikation;Standort';

    private function spec(int $typeId, string $name, bool $active = true): int
    {
        return $this->insert('fe_device_type_specs', ['tenant_id' => $this->tenantId, 'device_type_id' => $typeId, 'name' => $name, 'active' => (int) $active]);
    }

    private function deviceWithFeature(string $identifier, int $specId): int
    {
        $id = $this->createDevice($this->tenantId, $this->typeId, $this->hlf, ['identifier' => $identifier, 'spec_id' => $specId]);
        $this->insert('fe_device_features', ['tenant_id' => $this->tenantId, 'device_id' => $id, 'spec_id' => $specId, 'device_type_id' => $this->typeId]);

        return $id;
    }

    public function testNewAndChangedDevicesGetSpecByName(): void
    {
        $standard = $this->spec($this->typeId, 'Standard');
        $yellow = $this->spec($this->typeId, 'Gelbe Maske');
        $this->deviceWithFeature('MA-01', $standard);

        $preview = $this->previewOk(self::csv([
            ['MA-01', 'Atemschutzmaske', 'gelbe maske', 'HLF 20'],
            ['MA-02', 'Atemschutzmaske', 'Standard', 'HLF 20'],
            ['MA-03', 'Atemschutzmaske', '', 'HLF 20'],
        ], self::SPEC_HEADER));
        self::assertSame([['spec', 'Standard', 'Gelbe Maske']], self::changes(self::row($preview, 2)));
        self::assertContains(['spec', null, 'Standard'], self::changes(self::row($preview, 3)));

        $this->import(self::csv([
            ['MA-01', 'Atemschutzmaske', 'gelbe maske', 'HLF 20'],
            ['MA-02', 'Atemschutzmaske', 'Standard', 'HLF 20'],
            ['MA-03', 'Atemschutzmaske', '', 'HLF 20'],
        ], self::SPEC_HEADER));

        self::assertSame($yellow, (int) $this->deviceRow($this->deviceIdOf('MA-01'))['spec_id']);
        self::assertSame($standard, (int) $this->deviceRow($this->deviceIdOf('MA-02'))['spec_id']);
        self::assertNull($this->deviceRow($this->deviceIdOf('MA-03'))['spec_id']);

        [, $export] = $this->download('devices/export');
        self::assertStringContainsString(';Atemschutzmaske;Gelbe Maske;', $export);
        $again = $this->previewOk($export);
        self::assertSame(0, $again['summary']['changed']);
    }

    public function testUnknownInactiveAndForeignSpecsAreErrors(): void
    {
        $radio = $this->createDeviceType($this->tenantId, ['name' => 'Funkgerät']);
        $this->spec($radio, 'Handfunk');
        $this->spec($this->typeId, 'Alt', active: false);

        $preview = $this->previewOk(self::csv([
            ['MA-01', 'Atemschutzmaske', 'Handfunk', 'HLF 20'],
            ['MA-02', 'Atemschutzmaske', 'Alt', 'HLF 20'],
        ], self::SPEC_HEADER));

        self::assertSame(2, $preview['summary']['errors']);
        self::assertSame(['Das Merkmal „Handfunk“ gibt es beim Ausrüstungstyp „Atemschutzmaske“ nicht.'], self::row($preview, 2)['messages']);
        self::assertSame(['Das Merkmal „Alt“ ist deaktiviert.'], self::row($preview, 3)['messages']);
    }

    public function testTypeChangeWithoutSpecClearsIt(): void
    {
        $standard = $this->spec($this->typeId, 'Standard');
        $this->createDeviceType($this->tenantId, ['name' => 'Funkgerät']);
        $id = $this->deviceWithFeature('MA-01', $standard);

        $this->import(self::csv([['MA-01', 'Funkgerät']], 'Nummer;Ausrüstungstyp'));

        self::assertNull($this->deviceRow($id)['spec_id']);
        $fields = $this->pdo()->query("SELECT field, old_value, new_value FROM fe_device_events WHERE event_type = 'field_changed' ORDER BY id")->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([['device_type', 'Atemschutzmaske', 'Funkgerät'], ['spec', 'Standard', null]], $fields);
    }

    public function testSeveralFeaturesSeparatedByComma(): void
    {
        $yellow = $this->spec($this->typeId, 'gelb');
        $glasses = $this->spec($this->typeId, 'Maskenbrille');
        $id = $this->deviceWithFeature('MA-01', $glasses);

        $old = 'Nummer;Ausrüstungstyp;Spezifikation;Standort';
        $preview = $this->previewOk(self::csv([['MA-01', 'Atemschutzmaske', 'maskenbrille, GELB', 'HLF 20']], $old));
        self::assertSame([['spec', 'Maskenbrille', 'gelb, Maskenbrille']], self::changes(self::row($preview, 2)));

        $this->import(self::csv([
            ['MA-01', 'Atemschutzmaske', 'maskenbrille, GELB', 'HLF 20'],
            ['MA-02', 'Atemschutzmaske', 'gelb,gelb', 'HLF 20'],
        ], 'Nummer;Ausrüstungstyp;Merkmale;Standort'));

        $features = $this->pdo()->query('SELECT device_id, spec_id FROM fe_device_features ORDER BY device_id, spec_id')->fetchAll(\PDO::FETCH_NUM);
        $second = $this->deviceIdOf('MA-02');
        self::assertSame([[$id, $yellow], [$id, $glasses], [$second, $yellow]], array_map(static fn (array $r): array => array_map('intval', $r), $features));
        self::assertSame($yellow, (int) $this->deviceRow($id)['spec_id'], 'spec_id = kleinste ID');

        $export = self::responseBody($this->sendAny('GET', self::url('immendingen', 'devices/export'), cookie: $this->admin));
        self::assertStringContainsString(';Atemschutzmaske;gelb, Maskenbrille;', $export);
        self::assertSame(0, $this->previewOk($export)['summary']['changed']);
    }
}
