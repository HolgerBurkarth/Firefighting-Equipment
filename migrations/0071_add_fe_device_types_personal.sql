-- Persönlich zuordenbar (Maskenverwaltung, Schritt M3, docs/PLAN-MASKEN.md): Ausrüstung dieses Typs lässt sich einem
-- Konto zuordnen („Zugeordnet an“, z. B. die eigene Maske). Standard 0, bestehende Typen bleiben unverändert.
ALTER TABLE fe_device_types
    ADD COLUMN personal TINYINT(1) NOT NULL DEFAULT 0 AFTER single_use,
    ADD CONSTRAINT chk_fe_device_types_personal CHECK (personal IN (0, 1));
