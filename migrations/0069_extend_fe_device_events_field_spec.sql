-- Stammdatenfelder spec (Spezifikation) und assigned_to (Zuordnung an ein Konto, Schritt M3) in der Historie
-- (Ereignis field_changed; Maskenverwaltung, docs/PLAN-MASKEN.md); sonst unverändert wie in 0020.
ALTER TABLE fe_device_events
    DROP CONSTRAINT chk_fe_device_events_field,
    ADD CONSTRAINT chk_fe_device_events_field CHECK (IF(event_type = 'field_changed',
        field IS NOT NULL AND field IN ('identifier', 'scan_code', 'device_type', 'spec', 'serial_number',
            'manufacturer', 'model', 'procured_on', 'note', 'assigned_to') AND NOT (old_value <=> new_value),
        field IS NULL AND old_value IS NULL AND new_value IS NULL));
