# Live-Test Maskenverwaltung (Anmerkungen Phil, 04.12.2026)

Plan: `docs/PLAN-MASKEN.md`. Geprüft nur in der Test-Stadt `/firefighting/test/` mit „Live-Testtyp 2“ und M91, M92, M94.
Stand des Servers: Build `c676650dea74` (Commit „Anleitungen neu erzeugt (Maskenverwaltung, M5)“), Migrationen 0067–0073.

## Durchlauf 04.12.2026 (Claude, Konto Holger Burkarth, Rolle Admin, Chrome am PC)

### 1. Spezifikation
- ☑ Fenster „Bearbeiten“ von „Live-Testtyp 2“: Spezifikationen „Live-Brille“ (nur mit Freigabe) und „Live-Standard“ angelegt,
  Liste zeigt „Spezifikationen: Live-Brille (Freigabe) · Live-Standard“.
- ☑ Ausrüstung M91 = Live-Brille, M92 = Live-Standard (über `fields`).
- ☑ Ausrüstungsliste: Filter Typ + Spezifikation zeigt nur M91, Spalte „Live-Testtyp 2 · Live-Brille“.
- ☑ Suche `q=Live-Stand` findet M92.

### 2. Zuordnung Ausrüstung → Person
- ☑ Kästchen „Persönlich zuordenbar“, Chip „persönlich“ in der Liste.
- ☑ Umbuchen M92: Abschnitt „Zuordnung – Niemandem zugeordnet.“, „Mir zuordnen …“, Rückfrage „M92 Ihnen zuordnen?“,
  danach „Suchen“ mit „✓ M92 ist jetzt Ihnen zugeordnet.“
- ☑ M91 (nur mit Freigabe) ohne Freigabe: 409 „Für „Live-Brille“ fehlt Ihnen die Freigabe. Die Freigabe erteilt der Admin.“
- ☑ Freigabe erteilt (`users/4/releases`), dann M91 zugeordnet; die bisherige M92 wurde „benutzt“ gemeldet und kam in die
  Kleiderkammer (Sammelstelle), ihre Zuordnung endete.
- ☑ Seite „Zuordnungen“ (Link „Zuordnungen“ in der Ausrüstungsliste): Filter Typ + Spezifikation, „1 zugeordnete
  Ausrüstung · 1 Person“, Holger Burkarth mit M91.
- ☑ M91 auf „defekt“: Zuordnung endet.
- ☑ Admin setzt die Zuordnung (`assigned_to_id`) an M94.
- ☐ Freigaben im Fenster „Bearbeiten“ der Benutzer und „Zugeordnet an“ im Fenster der Detailseite nur per Browser-Test
  geprüft, live offen für Holger.

### 3. Status-Regeln
- ☑ M94 in die Kleiderkammer mit „einsatzbereit“ (auch ohne Statuswechsel): 409 „In die Sammelstelle kommt Ausrüstung nur
  „benutzt“, „defekt“ oder „in Wartung“, nicht „einsatzbereit“.“
- ☐ Einschränkung „Darf „in Wartung“ nicht setzen“: Rolle legt der Super-Admin an, live offen für Holger.

### Zurückgesetzt
M91, M92, M94 einsatzbereit im „Lager Gerätehaus“, ohne Spezifikation und Zuordnung; Freigaben von Holger leer;
„Live-Testtyp 2“ nicht persönlich, beide Spezifikationen deaktiviert (löschen geht nicht).
