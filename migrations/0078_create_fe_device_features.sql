-- Merkmale einer Ausrüstung (docs/PLAN-MERKMALE.md, 09.12.2026): beliebig viele je Ausrüstung statt genau einer
-- Spezifikation (fe_devices.spec_id). Der Fremdschlüssel über (spec_id, tenant_id, device_type_id) erzwingt, dass das
-- Merkmal zum hier gespeicherten Typ gehört; der Code hält device_type_id gleich dem Typ der Ausrüstung (ein
-- Typwechsel entfernt die Merkmale). fe_devices.spec_id bleibt vorerst und zeigt auf das Merkmal mit der kleinsten ID.
-- Die Startwerte kommen aus fe_devices.spec_id (nur hinzugefügt, nichts geändert).
CREATE TABLE fe_device_features (
    tenant_id      INT UNSIGNED NOT NULL,
    device_id      INT UNSIGNED NOT NULL,
    spec_id        INT UNSIGNED NOT NULL,
    device_type_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (device_id, spec_id),
    KEY idx_fe_device_features_spec (spec_id, tenant_id, device_type_id),
    KEY idx_fe_device_features_device (device_id, tenant_id),
    CONSTRAINT fk_fe_device_features_device FOREIGN KEY (device_id, tenant_id) REFERENCES fe_devices (id, tenant_id),
    CONSTRAINT fk_fe_device_features_spec FOREIGN KEY (spec_id, tenant_id, device_type_id)
        REFERENCES fe_device_type_specs (id, tenant_id, device_type_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO fe_device_features (tenant_id, device_id, spec_id, device_type_id)
    SELECT tenant_id, id, spec_id, device_type_id FROM fe_devices WHERE spec_id IS NOT NULL;
