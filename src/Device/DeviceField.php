<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Stammdaten eines Geräts, die einzeln geändert und protokolliert werden (Ereignis field_changed,
 * Werte wie chk_fe_device_events_field). Standort und Status gehören nicht dazu (state_changed),
 * ebenso das Prüfdatum (due_changed).
 */
enum DeviceField: string
{
    case Identifier = 'identifier';
    case ScanCode = 'scan_code';
    case DeviceType = 'device_type';
    /** Merkmale (früher Spezifikation, Maskenverwaltung); im Body spec_ids (alt spec_id), in der Historie die Namen */
    case Spec = 'spec';
    case SerialNumber = 'serial_number';
    case Manufacturer = 'manufacturer';
    case Model = 'model';
    case ProcuredOn = 'procured_on';
    case Note = 'note';
    /** Zuordnung an ein Konto (Maskenverwaltung, M3); im Body assigned_to_id, in der Historie der Name */
    case AssignedTo = 'assigned_to';

    /**
     * Feld im JSON-Body (beim Gerätetyp die ID).
     */
    public function bodyKey(): string
    {
        return match ($this) {
            self::DeviceType => 'device_type_id',
            self::Spec => 'spec_id',
            self::AssignedTo => 'assigned_to_id',
            default => $this->value,
        };
    }

    /**
     * Deutsche Bezeichnung für die Historie, z. B. „Seriennummer“.
     */
    public function label(): string
    {
        return match ($this) {
            self::Identifier => 'Nummer',
            self::ScanCode => 'Scan-Code',
            self::DeviceType => 'Ausrüstungstyp',
            self::Spec => 'Merkmale',
            self::SerialNumber => 'Seriennummer',
            self::Manufacturer => 'Hersteller',
            self::Model => 'Modell',
            self::ProcuredOn => 'Beschaffungsdatum',
            self::Note => 'Notiz',
            self::AssignedTo => 'Zugeordnet an',
        };
    }

    /**
     * Subjekt für Meldungen, z. B. „Die Seriennummer“.
     */
    public function subject(): string
    {
        return match ($this) {
            self::Identifier => 'Die Nummer',
            self::ScanCode => 'Der Scan-Code',
            self::DeviceType => 'Der Ausrüstungstyp',
            self::Spec => 'Die Merkmale',
            self::SerialNumber => 'Die Seriennummer',
            self::Manufacturer => 'Der Hersteller',
            self::Model => 'Das Modell',
            self::ProcuredOn => 'Das Beschaffungsdatum',
            self::Note => 'Die Notiz',
            self::AssignedTo => 'Die Zuordnung',
        };
    }
}
