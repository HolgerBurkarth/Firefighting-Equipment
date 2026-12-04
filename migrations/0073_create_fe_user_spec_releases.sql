-- Freigaben eines Kontos für Spezifikationen „nur mit Freigabe“ (Maskenverwaltung, Schritt M3, docs/PLAN-MASKEN.md),
-- z. B. „Maskenbrille“ oder „Gelbe Maske“: Nur mit Freigabe darf sich ein Konto solche Ausrüstung selbst zuordnen.
-- Eine Zeile = Freigabe erteilt; Entziehen löscht die Zeile (keine Historie). Konto und Spezifikation aus derselben
-- Stadt (zusammengesetzte Fremdschlüssel).
CREATE TABLE fe_user_spec_releases (
    tenant_id  INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    spec_id    INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, spec_id),
    KEY idx_fe_user_spec_releases_user (user_id, tenant_id),
    KEY idx_fe_user_spec_releases_spec (spec_id, tenant_id),
    CONSTRAINT fk_fe_user_spec_releases_user FOREIGN KEY (user_id, tenant_id) REFERENCES fe_users (id, tenant_id),
    CONSTRAINT fk_fe_user_spec_releases_spec FOREIGN KEY (spec_id, tenant_id) REFERENCES fe_device_type_specs (id, tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
