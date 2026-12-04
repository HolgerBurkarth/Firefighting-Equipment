-- Verleih außer Haus (04.12.2026, Wunsch Phil, docs/PLAN-VERLEIH-AUSSER-HAUS.md): Ein Standort mit der Aufgabe
-- "Ausgeliehen an" kann der Standort "Außer Haus" sein (Lehrgang, Übung, Reparatur …; keine Standorte je Lehrgang).
-- Verleihe dorthin verlangen einen Grund (fe_device_loans.reason). Höchstens einer je Stadt (away_key + UNIQUE),
-- nur bei task = borrower. Bestehende Standorte bleiben ohne Kennzeichen.
ALTER TABLE fe_locations
    ADD COLUMN is_away TINYINT(1) NOT NULL DEFAULT 0 AFTER collection_accepts,
    ADD COLUMN away_key INT UNSIGNED AS (IF(is_away = 1, tenant_id, NULL)) STORED AFTER is_away,
    ADD UNIQUE KEY uq_fe_locations_away (away_key),
    ADD CONSTRAINT chk_fe_locations_away CHECK (is_away IN (0, 1) AND (is_away = 0 OR task <=> 'borrower'));
