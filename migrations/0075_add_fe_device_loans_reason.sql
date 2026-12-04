-- Grund eines Verleihs außer Haus (04.12.2026, docs/PLAN-VERLEIH-AUSSER-HAUS.md), z. B. "Lehrgang ATS" oder
-- "Reparatur". Pflicht prüft die API beim Verleihen an den Standort "Außer Haus"; eine gewöhnliche Buchung dorthin
-- legt den Verleih ohne Grund an. Bestehende Verleihe bleiben ohne Grund.
ALTER TABLE fe_device_loans
    ADD COLUMN reason VARCHAR(100) NULL AFTER comment,
    ADD CONSTRAINT chk_fe_device_loans_reason CHECK (reason IS NULL OR CHAR_LENGTH(TRIM(reason)) > 0);
