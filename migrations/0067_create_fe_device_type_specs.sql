-- Spezifikationen eines Ausrüstungstyps (Maskenverwaltung, Plan docs/PLAN-MASKEN.md, 04.12.2026): frei pflegbare
-- Werte wie „Standard“, „Maskenbrille“, „Gelbe Maske“. Nie gelöscht, nur deaktiviert (active = 0). Der Name ist je
-- Typ eindeutig (utf8mb4_unicode_ci: ohne Groß- und Kleinschreibung). requires_release = 1: sich selbst zuordnen darf
-- nur ein Konto mit Freigabe für diesen Wert (Schritt M3). (id, tenant_id, device_type_id) ist Ziel des
-- Fremdschlüssels aus fe_devices: Die Spezifikation einer Ausrüstung gehört immer zu ihrem Typ.
CREATE TABLE fe_device_type_specs (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id        INT UNSIGNED NOT NULL,
    device_type_id   INT UNSIGNED NOT NULL,
    name             VARCHAR(50)  NOT NULL,
    requires_release TINYINT(1)   NOT NULL DEFAULT 0,
    active           TINYINT(1)   NOT NULL DEFAULT 1,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fe_device_type_specs_ref (id, tenant_id, device_type_id),
    UNIQUE KEY uq_fe_device_type_specs_type_name (tenant_id, device_type_id, name),
    KEY idx_fe_device_type_specs_type (device_type_id, tenant_id),
    CONSTRAINT fk_fe_device_type_specs_type FOREIGN KEY (device_type_id, tenant_id)
        REFERENCES fe_device_types (id, tenant_id),
    CONSTRAINT chk_fe_device_type_specs_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
    CONSTRAINT chk_fe_device_type_specs_release CHECK (requires_release IN (0, 1)),
    CONSTRAINT chk_fe_device_type_specs_active CHECK (active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
