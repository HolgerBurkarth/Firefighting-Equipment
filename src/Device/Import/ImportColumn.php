<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device\Import;

use FirefightingEquipment\Device\DeviceField;

/**
 * Spalten des CSV-Imports, dieselben wie im Geräte-Export (DeviceCsv::DEVICE_HEADER, per Test
 * gesichert). Die Werte sind zugleich die Feldnamen der Änderungen in der Vorschau.
 */
enum ImportColumn: string
{
    case Identifier = 'identifier';
    case ScanCode = 'scan_code';
    case DeviceType = 'device_type';
    case Spec = 'spec';
    case Location = 'location';
    case Status = 'status';
    case NextInspectionDue = 'next_inspection_due';
    case SerialNumber = 'serial_number';
    case Manufacturer = 'manufacturer';
    case Model = 'model';
    case ProcuredOn = 'procured_on';
    case Note = 'note';

    /**
     * Überschrift in der Datei (wie im Export).
     */
    public function label(): string
    {
        return match ($this) {
            self::Identifier => 'Nummer',
            self::ScanCode => 'Scan-Code',
            self::DeviceType => 'Ausrüstungstyp',
            self::Spec => 'Merkmale',
            self::Location => 'Standort',
            self::Status => 'Status',
            self::NextInspectionDue => 'Nächste Wartung',
            self::SerialNumber => 'Seriennummer',
            self::Manufacturer => 'Hersteller',
            self::Model => 'Modell',
            self::ProcuredOn => 'Beschaffungsdatum',
            self::Note => 'Notiz',
        };
    }

    /**
     * Frühere Überschrift (bis zur Umstellung der Begriffe am 06.11.2026); der Import nimmt sie
     * weiter an, damit ältere Exporte und ausgefüllte Vorlagen lesbar bleiben.
     */
    public function formerLabel(): ?string
    {
        return match ($this) {
            self::Identifier => 'Kennung',
            self::DeviceType => 'Gerätetyp',
            self::NextInspectionDue => 'Nächste Prüfung',
            self::Spec => 'Spezifikation',
            default => null,
        };
    }

    /**
     * Spalte zu einer Überschrift (neue oder frühere): Leerraum am Rand und Groß-/Kleinschreibung
     * zählen nicht.
     */
    public static function fromHeader(string $header): ?self
    {
        $header = mb_strtolower(trim($header));
        foreach (self::cases() as $column) {
            $former = $column->formerLabel();
            if (mb_strtolower($column->label()) === $header || ($former !== null && mb_strtolower($former) === $header)) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Stammdatenfeld (Ereignis field_changed); null bei Standort, Status und Prüfdatum.
     */
    public function deviceField(): ?DeviceField
    {
        return match ($this) {
            self::Location, self::Status, self::NextInspectionDue => null,
            default => DeviceField::from($this->value),
        };
    }
}
