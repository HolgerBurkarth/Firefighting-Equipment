# Plan: Verleih außer Haus und Übersicht „Unterwegs“ (04.12.2026)

Wunsch Phil (Immendingen, Mail „weiter änderungen verlieh und Asurüstung unterwegs“ vom 04.12.2026).
Entscheidungen Holger (04.12.2026):

- **Kein neuer Status „verliehen“** (keine inkompatible Änderung der API, `X-Client-Api` bleibt 3).
  „verliehen“ wird angezeigt, sobald Ausrüstung bei einem Leihnehmer steht (Standort mit der Aufgabe
  „Ausgeliehen an“ oder dessen Fach). Der Status (einsatzbereit, benutzt …) bleibt erhalten; das Dashboard
  zählt verliehene Ausrüstung nicht als einsatzbereit. Der Sollbestand zählt ohnehin nur am Standort.
- **Ein Standort „Außer Haus“**: ein Standort mit der Aufgabe „Ausgeliehen an“ und dem Kennzeichen
  „für Verleih außer Haus“ (`fe_locations.is_away`, höchstens einer je Stadt). Keine Standorte je Lehrgang.
- **Gründe** (Lehrgang, Übung, Reparatur …) pflegt der Admin auf der Seite „Verleih“ (Bereich `loans`
  Ändern); Freitext bleibt immer möglich.
- **QR-Scan der Rückgabe**: Die Kamera auf der Rückgabeseite gibt es seit 01.12.2026. Ich prüfe den Ablauf
  mit Test-Codes; was genau bei Phil nicht ging, fragt die Antwort an ihn nach.

## Abbildung der Anforderungen

| Phil | Umsetzung |
| --- | --- |
| a) Verleih an Standort, kein Pflichtfeld Grund | wie bisher (`POST loans` an einen Leihnehmer) |
| b) Verleih außer Haus, Grund Pflicht, Rückgabedatum optional | `POST loans` an den Standort „Außer Haus“, `reason` Pflicht (höchstens 100 Zeichen) |
| Auswahl der Art beim Verleihen | Fenster „Verleihen“: „An Standort“ / „Außer Haus“ |
| Mehrere Teile per Scan/Nummer | gibt es schon (Liste, Kamera-Dauerscan) |
| Status „verliehen“, nicht einsatzbereit am alten Standort | Anzeige „verliehen“; Ausrüstung steht beim Leihnehmer, zählt am alten Standort nicht |
| Übersicht „Unterwegs“ | Abschnitt der Seite „Verleih“: außer Haus nach Grund, sonst nach Leihnehmer; Nummer, Typ, ausgegeben am, Rückgabe bis, „seit N Tagen“ |
| Rot bei überschrittenem Rückgabedatum | gibt es schon (`overdue`), ohne Datum keine Markierung |
| Rückgabe 1) per Scan/Nummer, mehrere | gibt es schon (Rückgabeseite), gilt für beide Arten |
| Rückgabe 2) direkte Umbuchung | gibt es schon (Umbuchen beendet den Verleih, Statusregeln des Ziels); zusätzlich wird der Verleih dabei geschlossen (`returned_at`) |
| Verlauf zeigt wo und warum | Eintrag „Verliehen“ mit Kommentar „Grund: …“ |
| keine Standorte je Lehrgang | ein Standort „Außer Haus“ |

## Schritte

1. **Backend** (ein Commit): Migrationen 0074 `fe_locations.is_away`, 0075 `fe_device_loans.reason`,
   0076 `fe_loan_reasons`; `POST locations/{id}/task` mit `is_away`; `POST loans` mit `reason`
   (Pflicht beim Standort „Außer Haus“); `GET loans` mit `reason`, `away`, `reasons`, `away_location`;
   `GET`/`POST loan-reasons`; Buchung weg vom Leihnehmer schließt den Verleih; `on_loan` an jeder
   Ausrüstung; `device-summary` mit `devices.on_loan`, `ready` ohne verliehene; Claude-Werkzeug
   `lend_equipment` mit `reason`. Tests.
2. **App** (ein Commit): Fenster „Verleihen“ mit Art und Grund; „Unterwegs“; Gründe pflegen; Kästchen
   „für Verleih außer Haus“ im Standort-Fenster; Kennzeichen „verliehen“ in Listen und Karten;
   Dashboard. Tests.
3. **Abschluss**: CLAUDE.md, `docs/UEBERGABE-BACKEND.md`, Anleitungen, Push, CI, Deploy, Live-Test in der
   Test-Stadt, Antwort an Phil.

## Stand

- 04.12.2026: Schritte 1 und 2 umgesetzt (Commits „Verleih außer Haus und verliehen (Backend)“, „Verleih außer Haus und
  Unterwegs (App)“); Kamera-Scan der Rückgabe mit QR-Code und GS1-DataMatrix per Browser-Test geprüft (funktioniert).
