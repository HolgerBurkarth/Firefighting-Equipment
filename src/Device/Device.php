<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Gerät einer Stadt mit Namen von Gerätetyp und Standort (samt übergeordnetem Standort für den
 * Pfad „HLF 20 / G1“). Geräte werden nie gelöscht; ausgesondert = Status retired.
 */
final readonly class Device
{
    public function __construct(
        public int $id,
        public DeviceIdentifier $identifier,
        public int $deviceTypeId,
        public string $deviceTypeName,
        public int $locationId,
        public string $locationName,
        /** null = Standort der Ebene 1 */
        public ?string $parentLocationName,
        public DeviceStatus $status,
        public ?string $serialNumber,
        public ?string $manufacturer,
        public ?string $model,
        public ?DeviceDate $procuredOn,
        public ?DeviceDate $nextInspectionDue,
        public ?string $note,
        /** Versionszähler gegen gleichzeitige Änderungen, ab 1 */
        public int $version,
        /** UTC */
        public \DateTimeImmutable $createdAt,
        /** UTC */
        public \DateTimeImmutable $updatedAt,
        public ?ScanCode $scanCode = null,
        /** Aktionszeit der Änderung, die Standort und Status bestimmt (UTC); null = updatedAt */
        public ?\DateTimeImmutable $stateChangedAt = null,
        /** Version nach der letzten Änderung von Standort oder Status; null = version */
        public ?int $stateVersion = null,
        /** Der Gerätetyp ist ein Einmalgerät (Phase 2, P2.3) */
        public bool $deviceTypeSingleUse = false,
        /** Merkmal mit der kleinsten ID (fe_devices.spec_id, für alte Apps); null = keine */
        public ?int $specId = null,
        public ?string $specName = null,
        /** Konto, dem die Ausrüstung zugeordnet ist (Maskenverwaltung, M3); null = niemandem */
        public ?int $assignedToId = null,
        /** dessen Anzeigename (anonymisiert „Gelöschter Benutzer #ID“) */
        public ?string $assignedToName = null,
        /** Der Gerätetyp ist persönlich zuordenbar (Maskenverwaltung, M3) */
        public bool $deviceTypePersonal = false,
        /** steht bei einem Leihnehmer (Standort mit der Aufgabe „Ausgeliehen an“ oder dessen Fach): „verliehen“ (04.12.2026) */
        public bool $onLoan = false,
        /** @var list<DeviceFeature> Merkmale nach Name (docs/PLAN-MERKMALE.md) */
        public array $features = [],
    ) {
    }

    /**
     * Standort als Pfad, z. B. „HLF 20 / G1“ (Ebene 1: nur der Name).
     */
    public function locationPath(): string
    {
        return $this->parentLocationName === null
            ? $this->locationName
            : $this->parentLocationName . ' / ' . $this->locationName;
    }

    /**
     * IDs der Merkmale, aufsteigend.
     *
     * @return list<int>
     */
    public function featureIds(): array
    {
        $ids = array_map(static fn (DeviceFeature $f): int => $f->id, $this->features);
        sort($ids);

        return $ids;
    }

    public function isRetired(): bool
    {
        return $this->status === DeviceStatus::Retired;
    }

    /**
     * Wert eines Stammdatenfelds als Text für die Historie (beim Gerätetyp dessen Name).
     */
    public function fieldText(DeviceField $field): ?string
    {
        return match ($field) {
            DeviceField::Identifier => $this->identifier->value,
            DeviceField::ScanCode => $this->scanCode?->value,
            DeviceField::DeviceType => $this->deviceTypeName,
            DeviceField::Spec => DeviceFeature::text($this->features) ?? $this->specName,
            DeviceField::SerialNumber => $this->serialNumber,
            DeviceField::Manufacturer => $this->manufacturer,
            DeviceField::Model => $this->model,
            DeviceField::ProcuredOn => $this->procuredOn?->value,
            DeviceField::Note => $this->note,
            DeviceField::AssignedTo => $this->assignedToName,
        };
    }
}
