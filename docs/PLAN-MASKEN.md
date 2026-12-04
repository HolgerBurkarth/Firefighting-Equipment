# Plan: Maskenverwaltung (Anmerkungen Phil, 04.12.2026)

Stand: umgesetzt (M1–M5, live seit 04.12.2026, Build `c676650dea74`; Live-Test `docs/frontend/LIVETEST-MASKEN.md`). Quelle: Mail „NEUE Änderungen“ von Phil vom 04.12.2026.

## Ausgangslage im Code
- Es gibt Konten mit Rollen (Phase 1), aber keine Personalakte und keine Zuordnung Ausrüstung → Person.
- „benutzt“ ist in Immendingen ein Standort mit der Aufgabe Sammelstelle, „ASW TUT“ einer mit der Aufgabe Werkstatt.
- Regel Werkstatt (01.12.2026): wer in eine Werkstatt bucht, kann nicht „einsatzbereit“ wählen.

## Vorschlag (Standardannahmen, ohne Rückfrage geändert nur bei Widerspruch)
1. **Spezifikation** je Ausrüstungstyp: Kästchen „Hat Spezifikationen“ und eine frei pflegbare Liste von Werten
   (z. B. Standard, Maskenbrille, Gelbe Maske) im Fenster des Ausrüstungstyps; je Wert „nur mit Freigabe“.
   Feld an der Ausrüstung (Neu, Bearbeiten, Detailseite, Liste, Karte, Suche, Filter der Liste, CSV-Export und
   -Import als Spalte „Spezifikation“). Neue Tabellen bzw. Spalten, keine Änderung bestehender Daten.
2. **Zugeordnet an**: Feld an der Ausrüstung (Konto der Stadt), nur bei Typen mit dem Kästchen „Persönlich
   zuordenbar“. Der Standort bleibt unberührt. Je Konto und Typ höchstens eine zugeordnete Ausrüstung.
   - **Freigaben** (Personalakte): im Fenster „Bearbeiten“ der Benutzerverwaltung je Wert „nur mit Freigabe“ ein
     Haken (z. B. „Maskenbrille“, „Gelbe Maske“), unabhängig voneinander.
   - **Selbstzuordnung**: neue Aktion „Mir zuordnen“ (Recht der Rolle, Gruppe Buchen) auf der Seite der
     Ausrüstung, nur online, nur einsatzbereite Ausrüstung, nur mit passender Freigabe (Werte ohne „nur mit
     Freigabe“ braucht keine). Eine bisher zugeordnete Ausrüstung desselben Typs wird dabei „benutzt“ gemeldet.
   - **Ende der Zuordnung**: jede Buchung auf benutzt oder defekt (auch Tausch, Rückgabe, Sammelaktion, offline),
     jeder Verleih (auch Buchung auf einen Leihnehmer) und Aussondern.
   - **Admins** (Stammdaten ändern) setzen und entfernen die Zuordnung im Fenster „Bearbeiten“.
   - **Übersicht „Zuordnungen“** (Menü unter Ausrüstung, Bereich Ausrüstung Ansehen): je Konto eine Karte mit
     Nummer, Spezifikation, Status; Filter nach Ausrüstungstyp und Spezifikation; auch Konten ohne Zuordnung.
   - Verlauf: „Zugeordnet an …“ bzw. „Zuordnung beendet“ als Eintrag der Ausrüstung.
3. **Statusregeln**
   - Buchung in eine Sammelstelle (wie Werkstatt): „einsatzbereit“ nicht wählbar (online 409, offline → benutzt).
   - Neue Einschränkung der Rolle „Darf „in Wartung“ nicht setzen“ (Super-Admin, Rollen-Editor „3 ·
     Einschränkungen“): gilt bei Status setzen, Tauschen (Zustand der alten) und Sammelaktionen; Admin nie.
- Rückgabe ohne Anmeldung und Verleih bleiben, wie sie sind.
- Claude-Werkzeuge: Felder lesend in `get_equipment`/`list_equipment`; Zuordnen über Claude zunächst nicht.
- API nur erweitert (`X-Client-Api` bleibt 3, `ClientApi::MIN` unverändert).

## Entschieden (Holger, 04.12.2026)
- F1 Spezifikation: je Ausrüstungstyp pflegbar (wie oben unter 1).
- F2 Personen: Konten der App; Freigaben stehen am Konto.
- F3 „in Wartung“: Einschränkung der Rolle, gilt bei jeder Buchung (Status setzen, Tauschen, Sammelaktionen).
- F4 Bisherige Maske: wie „Benutzt melden“ (Status benutzt, in die Sammelstelle; ohne Sammelstelle bleibt der Standort).
- Damit gilt der Vorschlag oben unverändert.

## Schritte (nach den Antworten)
M1 Spezifikation (Backend, App, CSV) · M2 Statusregeln · M3 Freigaben und Zuordnung (Backend) ·
M4 Zuordnung in der App (Mir zuordnen, Admin, Übersicht) · M5 Anleitungen · Ende der Runde: alle Tests, CI, Deploy,
Live-Test in der Test-Stadt, Bericht je Regel 1–3.
