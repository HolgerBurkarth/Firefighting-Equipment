-- Einschränkung „Darf „in Wartung“ nicht setzen“ (Maskenverwaltung, M2, Anmerkung Phil 04.12.2026): Eine Rolle
-- mit restrict_no_maintenance = 1 darf beim Buchen, Tauschen und in Sammelaktionen nicht den Status „in Wartung“
-- wählen. Standard 0, bestehende Rollen bleiben unverändert; die Rolle Admin hat sie nie.
ALTER TABLE fe_roles
    ADD COLUMN restrict_no_maintenance TINYINT(1) NOT NULL DEFAULT 0 AFTER restrict_single_use,
    ADD CONSTRAINT chk_fe_roles_restrict_no_maintenance CHECK (restrict_no_maintenance IN (0, 1)
        AND (NOT (system_key <=> 'admin') OR restrict_no_maintenance = 0));
