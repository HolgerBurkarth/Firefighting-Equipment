<?php

declare(strict_types=1);

namespace FirefightingEquipment\Device;

/**
 * Der Name ist bereits vergeben: Gerätetyp je Stadt, Standort je Stadt und übergeordnetem
 * Standort (ohne Groß- und Kleinschreibung, „Straße“ = „Strasse“; entscheidet die Datenbank).
 */
final class DuplicateDeviceNameException extends DeviceException
{
    public static function deviceType(DeviceTypeName $name): self
    {
        return new self(sprintf('Es gibt bereits einen Ausrüstungstyp „%s“.', $name->value));
    }

    public static function spec(DeviceSpecName $name, DeviceTypeName $type): self
    {
        return new self(sprintf('Der Ausrüstungstyp „%s“ hat bereits eine Spezifikation „%s“.', $type->value, $name->value));
    }

    public static function loanReason(string $name): self
    {
        return new self(sprintf('Den Grund „%s“ gibt es bereits.', $name));
    }

    /**
     * @param LocationName|null $parent null = Ebene 1
     */
    public static function location(LocationName $name, ?LocationName $parent): self
    {
        return new self($parent === null
            ? sprintf('Es gibt bereits einen Standort „%s“ auf oberster Ebene.', $name->value)
            : sprintf('Unter „%s“ gibt es bereits einen Standort „%s“.', $parent->value, $name->value));
    }
}
