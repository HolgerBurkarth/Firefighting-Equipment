# Plan: Bestand einer Stadt in die Test-Stadt klonen

Wunsch Holger (12.12.2026): „Den aktuellen Datenbestand von Immendingen auf Test-Feuerwehr übertragen, so dass wir (auch Phil)
mit nachvollziehbaren Daten in Test arbeiten können. Alles übertragen; eine Art Klon soll entstehen.“ Entschieden: Skript auf dem
Server, die Test-Stadt vorher mit `purge-device-data` leeren.

## Ablauf (Holger auf dem Server)

1. `php85 bin/tenant.php purge-device-data --slug=test` (Probelauf), dann mit `--execute --confirm=test` (legt eine Sicherung an).
2. `php85 bin/clone-to-test.php --from=immendingen` (Probelauf: zeigt, was übernommen bzw. zusammengeführt wird).
3. `php85 bin/clone-to-test.php --from=immendingen --execute` (legt vorher eine Sicherung `vor-klon-test` an).
4. Claude legt danach in der Test-Stadt die Live-Testausrüstung LT1–LT10 (seit 12.12.2026; M90–M93 gibt es in Immendingen) („Live-Testtyp 2“) und die Aufgaben der Abläufe wieder an
   und trägt die neuen Namen der Standorte in CLAUDE.md ein.

## Was übernommen wird

- Ausrüstungstypen mit Merkmalen und Tauschregeln (gleicher Name in der Test-Stadt: zusammengeführt, Einstellungen aus der Quelle).
- Standorte mit Fächern, Aufgaben (Lager, Sammelstelle, Werkstatt, Rückgabe, Ausgeliehen an, außer Haus); freigeschaltete Aufgaben.
- Rollen mit Rechten, Einschränkungen und „Sieht nur …“ (gleicher Name: Rechte aus der Quelle; Admin bleibt).
- Konten mit Namen, Rolle, Status, E-Mail und Passwort (dieselbe Anmeldung wie in der Quelle), Freigaben. Gleiche E-Mail wie ein
  Konto der Test-Stadt: das Konto der Test-Stadt bleibt unverändert und übernimmt die Einträge.
- Alle Ausrüstungen (Nummer, Scan-Code, Status, Wartungsdatum, Stammdaten, Merkmale, Zuordnung an Personen, Versionen).
- Verlauf, Quittungen der Buchungen, Hinweise samt Verlauf, Verleihe, Sollbestand, Gründe für „Außer Haus“; Zeiten unverändert.

## Was nicht übernommen wird (Sicherheit, Datenschutz, Mails)

- Sitzungen, Einmal-Links, Einladungscodes, Bremse der Anmeldung, Claude-Verbindungen und -Registrierungen.
- Rückgabe-Aushänge (Schlüssel gelten je Stadt; in der Test-Stadt neu erzeugen).
- Benachrichtigung „Log“ und Mail-Auswahl: in der Test-Stadt aus, damit Tests keine Mails an echte Personen auslösen. Claude-Zugang aus.
- Name, Kürzel, Farbe, Logo und Claude-Schalter der Test-Stadt bleiben (sie soll als Test erkennbar bleiben).

## Sicherheit

- Ziel fest im Code (`test`, exakter Vergleich, keine Option); Quelle jede andere Stadt außer `service`.
- Nur in eine Test-Stadt ohne Ausrüstung, Standorte, Verlauf, Quittungen und Hinweise (sonst Abbruch mit Hinweis auf `purge-device-data`).
- Die Quelle wird nur gelesen. Alles in EINER Transaktion (Fehler → nichts geändert); vorher Sicherung (`DatabaseBackup`).
- Jede Spalte jeder kopierten Tabelle ist dem Klon bekannt; eine neue Spalte (spätere Migration) bricht ab, bis sie eingeordnet ist
  (Test gegen das echte Schema).
- Agenten führen den Befehl nur in Tests gegen die Testdatenbank aus; live nur Holger.
