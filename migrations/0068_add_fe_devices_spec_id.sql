-- Spezifikation einer Ausrüstung (Maskenverwaltung, docs/PLAN-MASKEN.md): NULL = keine. Der Fremdschlüssel über
-- (spec_id, tenant_id, device_type_id) erzwingt, dass sie zum Typ der Ausrüstung gehört; wer den Typ ändert, muss
-- sie in derselben Anweisung leeren. Bestehende Ausrüstung bleibt unverändert (NULL).
ALTER TABLE fe_devices
    ADD COLUMN spec_id INT UNSIGNED NULL AFTER device_type_id,
    ADD KEY idx_fe_devices_spec (spec_id, tenant_id, device_type_id),
    ADD CONSTRAINT fk_fe_devices_spec FOREIGN KEY (spec_id, tenant_id, device_type_id)
        REFERENCES fe_device_type_specs (id, tenant_id, device_type_id);
