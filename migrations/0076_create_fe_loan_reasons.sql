-- Vorschläge für den Grund eines Verleihs außer Haus (04.12.2026, docs/PLAN-VERLEIH-AUSSER-HAUS.md), gepflegt
-- vom Admin auf der Seite "Verleih". Nur Vorschläge: der Verleih speichert den Text (fe_device_loans.reason),
-- Freitext bleibt möglich. Nie gelöscht, nur deaktiviert. Name je Stadt eindeutig (ohne Groß-/Kleinschreibung).
CREATE TABLE fe_loan_reasons (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id  INT UNSIGNED NOT NULL,
    name       VARCHAR(100) NOT NULL,
    active     TINYINT(1)   NOT NULL DEFAULT 1,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fe_loan_reasons_tenant_name (tenant_id, name),
    CONSTRAINT fk_fe_loan_reasons_tenant FOREIGN KEY (tenant_id) REFERENCES fe_tenants (id),
    CONSTRAINT chk_fe_loan_reasons_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
    CONSTRAINT chk_fe_loan_reasons_active CHECK (active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
