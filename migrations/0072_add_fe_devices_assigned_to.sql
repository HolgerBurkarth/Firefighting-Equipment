-- Zuordnung einer Ausrüstung an ein Konto derselben Stadt (Maskenverwaltung, Schritt M3, docs/PLAN-MASKEN.md):
-- NULL = niemandem zugeordnet. Je Konto und Ausrüstungstyp höchstens eine (UNIQUE; NULL zählt nicht). Ausgesonderte
-- Ausrüstung ist nie zugeordnet (Aussondern beendet die Zuordnung). Der Standort bleibt davon unberührt.
-- Bestehende Ausrüstung bleibt unverändert (NULL).
ALTER TABLE fe_devices
    ADD COLUMN assigned_to INT UNSIGNED NULL AFTER spec_id,
    ADD UNIQUE KEY uq_fe_devices_assigned (tenant_id, assigned_to, device_type_id),
    ADD KEY idx_fe_devices_assigned_user (assigned_to, tenant_id),
    ADD CONSTRAINT fk_fe_devices_assigned FOREIGN KEY (assigned_to, tenant_id) REFERENCES fe_users (id, tenant_id),
    ADD CONSTRAINT chk_fe_devices_assigned_retired CHECK (assigned_to IS NULL OR status <> 'retired');
