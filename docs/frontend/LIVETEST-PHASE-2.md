# Live-Test Phase 2 (Test-Stadt `/firefighting/test/`)

Ergebnis je Punkt: ☑ bestanden, ☒ Fehler, ☐ offen für Holger. Vom Agenten im Browser (Admin der
Test-Stadt, kein Super-Admin-Konto) am 08.11.2026 nach dem Deploy.

## P2.1 Status „benutzt“ (Build `aa6810cdc675`, danach `ClientApi::MIN` 3 mit `19352f468538`)

- ☑ Migrationen 0049–0051 ausgeführt, `health` ok.
- ☑ M91 per `POST devices/{id}/state` auf `used`: Antwort „benutzt“; `GET devices?status=used` 1
  Treffer; `device-summary` `by_status` mit vier Einträgen (`used` 1); Geräteliste zeigt „● benutzt“;
  danach auf „in Wartung“ zurückgesetzt.
- ☑ `X-Client-Api: 2` → 409 `client_outdated` (`min_client_api` 3), `3` → 200.
- ☑ Farbe und Symbol des Status „benutzt“ am iPhone, hell und dunkel gut lesbar (Holger, 09.11.2026).
- ☑ Eine alte, offene App (Version 2) aktualisiert sich selbst: entfällt, nicht mehr prüfbar (alle Geräte längst aktualisiert).

## P2.2 Standort-Aufgaben (Build `7e1a6873b531`)

- ☑ Migrationen 0052/0053 ausgeführt; `GET location-tasks` liefert die fünf Aufgaben, alle nicht
  freigeschaltet; Standorte tragen `task`, `is_default_store`, `collection_accepts`.
- ☑ `POST locations/{id}/task` ohne Freischaltung: 409 „Die Aufgabe „Lager“ ist für diese Stadt nicht
  freigeschaltet.“
- ☑ Reiter „Abläufe“ im Stadtdetail der Test-Stadt (Super-Admin): Lager, Sammelstelle, Werkstatt freigeschaltet,
  Sammelstelle in „Sammelstelle Wache“ umbenannt; Meldung „Die Abläufe sind gespeichert.“, Name bleibt nach dem
  Neuladen (geprüft von Claude im Browser, 09.11.2026, Antwort auf Runde 8b).
- ☑ „Standorte“ als Admin: Lager Gerätehaus = Lager (automatisch Standard-Lager), Kleiderkammer = Sammelstelle
  (Auswahl „Nimmt an“), Atemschutzwerkstatt = Werkstatt; Chips in der Liste; danach die Aufgaben wieder entfernt
  (geprüft von Claude im Browser, 09.11.2026).

## P2.3 Einmalgeräte und „Benutzt melden“ (Build `e737f630f9d8`, 09.11.2026)

- ☑ Migration 0054 ausgeführt, `health` ok; `GET device-types` liefert `single_use`.
- ☑ Typ „Live-Testtyp 2“ per `POST device-types/{id}/single-use` auf true und zurück auf false; die Geräte
  tragen `device_type.single_use`.
- ☑ M91 per `POST devices/{id}/used`: Status benutzt, Standort blieb (keine Sammelstelle eingerichtet);
  danach auf „in Wartung“ zurückgesetzt.
- ☑ Rollen-Editor: Abschnitt „3 · Einschränkungen“ vorhanden; Rolle „Live-Test Geräteträger“ (ID 23, Test-Stadt)
  angelegt mit Suchen Ansehen, Umbuchen, Status setzen, Benutzt melden und der Einschränkung (geprüft von Claude
  im Browser, 09.11.2026). Diese Rolle bleibt für den Test am iPhone stehen, nicht löschen.
- ☑ „Benutzt melden“ am Handy (Breite): M90 → Kleiderkammer · benutzt (geprüft von Claude im Browser, 09.11.2026).
- ☑ Ein Einmalgerät am echten iPhone zeigt nur „Benutzt melden“ (Holger, 09.11.2026): Konto „Holger (Test)“ mit Rolle „Live-Test Geräteträger“, Leiste nur „Suchen“ und „Profil“; M90 zeigt nur „Benutzt melden“; Rückfrage, „Abbrechen“ ändert nichts; HRT 13 zeigt die normale Umbuchen-Ansicht.
- ☒ Rückfrage „Benutzt melden“ bei M90 (iPhone, Holger, 09.11.2026): Der Tester wollte abbrechen, M90 wurde aber um 11:36 als benutzt gemeldet. Ursache unklar (Tipp auf den gefüllten Knopf oder Doppeltipp) → Doppeltipp-Schutz in Runde 11 (`ConfirmDialog`, 400 ms); am iPhone live noch zu prüfen.
- ☑ „Benutzt melden“ offline am iPhone (Flugmodus, Holger, 09.11.2026): Rückfrage „Es kommt in die Sammelstelle Kleiderkammer“, Eintrag in der Warteschlange, nach Verbindung angekommen; Aktionszeit vom iPhone übernommen (34 s vor Eingang).

## P2.4 Wartung (Build `e737f630f9d8`)

- ☑ `GET maintenance` ohne freigeschaltete Aufgaben: 403 (Bereich fehlt, Menü ohne „Wartung“ – wie vor Phase 2).
- ☑ Sammelstelle, Werkstatt und Lager freigeschaltet und zugewiesen; Seite „Wartung“: „Zur Werkstatt …“ →
  Atemschutzwerkstatt, in Wartung; „Zurück ins Lager …“ → Lager Gerätehaus, einsatzbereit; Verlauf stimmt;
  „Transportliste kopieren“ liefert eine saubere Liste; Menü „Wartung“ nur mit freigeschalteten Aufgaben;
  danach zurückgesetzt, Wartung 403, M90 wieder HLF 20 / G1, einsatzbereit (geprüft von Claude im Browser,
  09.11.2026).


## Runde 9: P2.5 bis P2.7 und Korrekturen (Build `715e960ad7be`, 09.11.2026)

Vom Agenten im Browser (Admin der Test-Stadt, kein Super-Admin-Konto). Die Aufgaben „Ausgeliehen an“ und „Rückgabe“
kann nur der Super-Admin freischalten; ohne sie gibt es den Bereich Verleih nicht (wie vor Phase 2).

- ☑ Migrationen 0055–0060 ausgeführt, `health` ok, `build.json` = `715e960ad7be`.
- ☑ `GET loans` ohne freigeschaltete Aufgabe: 403. `POST returns/check` mit erfundenem Schlüssel: 400 „Dieser
  Rückgabe-Link gilt nicht (mehr)“, ohne Anmeldung erreichbar.
- ☑ Sollbestand: Regel „mindestens 99 Atemschutzgerät“ an HLF 20 gesetzt; „Standorte“ zeigt das Panel „Sollbestand“
  mit „außer Betrieb“ und „6 vorhanden, 93 fehlen“; danach alle Regeln entfernt (`stock` null).
- ☑ „Benutzt melden“ an M90: Rückfrage „M90 als benutzt melden?“, Fokus auf „Abbrechen“, Abbrechen ändert nichts. (Direkt
  geöffnet, ohne vorherige Synchronisierung: Text „falls es eine gibt – sonst bleibt der Standort“.)
- ☐ Als Super-Admin „Ausgeliehen an“ und „Rückgabe“ freischalten, je einen Standort zuweisen; dann Seite „Verleih“:
  Verleihen mit Nummer, „Rückgabe bis“ überfällig rot, Kachel im Dashboard, roter Zähler im Menü (Holger; danach
  abschalten).
- ☑ Rückgabe ohne Anmeldung per QR-Code (Aushang am PC-Bildschirm mit dem iPhone gescannt, Holger, 09.11.2026): Seite ohne Anmeldung, Schlüssel sofort aus der Adresse, M92 „In Ordnung“ zurückgegeben; Verlauf „Rückgabe“ von „Holger IPhone (ohne Anmeldung)“, Hattingen → Ippingen. Alles danach zurückgesetzt (Aushang widerrufen, Aufgaben entfernt); Rolle ID 23 bleibt. Aushang drucken: offen.
- ☐ „In der Rückgabe“: „In Ordnung ins Lager“ und „Benutzte und Defekte in die Sammelstelle“ (Holger).
- ☐ Seite „Wartung“: gleiche Zeit sortiert natürlich nach Nummer (HRT 16 vor HRT 20), Rückfragen mit „Sie steht/Sie
  stehen“; Standort-Liste: Chip „Standard-Lager“; Rollen-Editor: Vorschau „Darf“ nennt „bei Einmalgeräten nur Benutzt
  melden“ (Holger, braucht freigeschaltete Aufgaben bzw. Super-Admin).

### Live-Prüfung Runde 9 durch Claude im Browser (Test-Stadt, 09.11.2026)

Geprüft mit freigeschalteten Aufgaben (danach alles zurückgesetzt: Abläufe abgeschaltet, Aufgaben entfernt, Aushang widerrufen, M92 und M93 wieder am Ausgangsort; die Rolle „Live-Test Geräteträger“ (ID 23) bleibt).

- ☑ Abläufe: alle fünf Aufgaben freigeschaltet und zugewiesen (Lager Gerätehaus = Lager, Kleiderkammer = Sammelstelle, Atemschutzwerkstatt = Werkstatt, Hattingen = Ausgeliehen an, Ippingen = Rückgabe); Standortliste zeigt „Standard-Lager“.
- ☑ Rollen-Editor: Vorschau „Darf“ nennt „bei Einmalgeräten nur Benutzt melden“.
- ☑ Wartung: Rückfragen in Einzahl/Mehrzahl richtig (HRT 16 nach HRT 20 war richtig: 1 s später gebucht).
- ☑ Verleihen: M92 an Hattingen mit Frist 08.11.2026 → „seit 1 Tag überfällig“ rot, roter Zähler „Verleih 1“ im Menü, Dashboard-Kachel „Verliehen 1, davon 1 überfällig“.
- ☑ Aushang erzeugen, erneuern (mit Rückfrage), widerrufen (mit Rückfrage); QR-Code vorhanden; der Schlüssel verschwindet sofort aus der Adresse.
- ☑ Rückgabe ohne Anmeldung: M92 „benutzt“ → Verlauf „Rückgabe“ von „Live-Test Claude (ohne Anmeldung)“ mit Hinweis; Enter prüft; nicht verliehene und unbekannte Nummer bekommen dieselbe Meldung.
- ☑ In der Rückgabe: „Benutzte und Defekte in die Sammelstelle …“ (M92 → Kleiderkammer, benutzt) und „In Ordnung ins Lager …“ (M93 → Lager Gerätehaus, einsatzbereit).
- ☒ → ☑ „Benutzt melden“ bei direkt geöffneter Seite (M94): Ersatztext „falls es eine gibt …“ trotz vorhandener Sammelstelle → behoben in Runde 10 (`client-config` wird vor der Rückfrage geladen), live bestätigt (siehe Runde 10).
- ☒ → ☑ Korrekturen aus der Prüfung, behoben in Runde 10, live bestätigt (siehe Runde 10): Meldung „1 Ausrüstung an „Hattingen“ verliehen.“; die Liste zeigt nach dem Verleihen nie kurz „Zurzeit ist nichts verliehen.“ („Liste wird aktualisiert …“); ein Verleih heißt im Verlauf, in „Letzte Aktivitäten“, im CSV und in der Log-Mail „Verliehen“; nach „Widerrufen“ steht „Kein gültiger Aushang“.

## Runde 10: P2.8 (Sollbestand bei Buchungen, Tausch; 09.11.2026)

Build `cc9926f979eb`. Vom Agenten im Browser geprüft nur: Knopf „Tauschen …“ erscheint im Gerätedetail (M23), `POST devices/swap` mit demselben Gerät zweimal → 400 „nicht gegen sich selbst getauscht“ (☑). Die fachlichen Abläufe unten brauchen Testdaten (Sollbestand, Sammelstelle) und sind offen.

Live-Prüfung Runde 10 durch Claude im Browser (Test-Stadt, Build `cc9926f979eb`, 09.11.2026):

- ☑ Sollbestand: Regel „mindestens 2 Live-Testtyp 2“ auf Live-Test Wagen (dort M90 und M93). M90 auf „in Wartung“ → „… blieben nach dieser Buchung nur 1 von mindestens 2 …“ mit „Tauschen …“ und „Trotzdem buchen …“; Panel zeigt „außer Betrieb, 1 fehlt“.
- ☑ Tauschen: M90 gegen M92 aus dem Lager → M90 benutzt in der Sammelstelle, M92 auf dem Wagen, Meldung „M90 ⇄ M92 · getauscht“.
- ☒ Verlauf nach dem Tausch zeigt keinen Tausch → behoben in Runde 11 („Getauscht gegen …“ / „Als Ersatz für …“, `swap_id`); live noch zu prüfen.
- ☑ Trotzdem buchen (M93): Rückfrage, Buchung, Hinweis „Sollbestand unterschritten“ im Protokoll, mit Notiz erledigt. (Runde 11: der Hinweis nennt die Regel; live noch zu prüfen.)
- ☑ Benutzt melden bei direkt geöffneter Seite: „Es kommt in die Sammelstelle Kleiderkammer.“
- ☑ Verleih: „1 Ausrüstung an „Hattingen“ verliehen.“, dazwischen „Liste wird aktualisiert …“, Verlauf „Verliehen“, nach Widerrufen „Kein gültiger Aushang“.
- ➖ Rolle „Live-Test Geräteträger“ ohne „Tauschen …“: Rolle hat `device.swap` nicht; Handy-Ansicht nicht erneut geprüft.
- Zurückgesetzt: M90 HLF 20 / G1 einsatzbereit, M91 Lager Gerätehaus in Wartung, M92 Lager Gerätehaus einsatzbereit, M93 HLF 20 einsatzbereit, Regel am Live-Test Wagen entfernt, nichts verliehen, „Holger (Test)“ wieder Rolle Benutzer, „Live-Testtyp 2“ kein Einmalgerät, Aushang widerrufen, Aufgaben entfernt, Abläufe abgeschaltet. Rolle ID 23 bleibt.

## Runde 11: Korrekturen, P2.9, P2.10 (Build `43425f65a020`, 09.11.2026)

Vom Agenten im Browser (Test-Stadt, Admin; ein Service Worker hielt anfangs die alte Version, Neuladen nach Abmelden des Service Workers). Migrationen 0063 und 0064 ausgeführt, `health` ok.

- ☑ Doppeltipp-Schutz: „Benutzt melden“ in der Rückfrage 50 ms nach dem Öffnen gesperrt, nach 650 ms frei; „Abbrechen“ immer bedienbar.
- ☑ Tauschen (M90 → M92, „in Wartung“): Ersatzliste zeigt nur M92 (gleicher Typ, Lager); M93 (gleiches Fahrzeug) fehlt, Meldung „M90 ⇄ M92 · getauscht“.
- ☑ Verlauf: M90 „Getauscht gegen M92“, M92 „Als Ersatz für M90“ (vor „Benutzt gemeldet“ bzw. „Umgebucht“).
- ☑ Mail-Auswahl: unter Einstellungen erscheint mit eingeschalteter Benachrichtigung „Mails zu diesen Vorgängen“ (Alle Vorgänge / Nur ausgewählte); Benachrichtigung danach wieder aus.
- ☐ „Andere Standorte anzeigen“ mit Warnung (braucht Sollbestand an einem zweiten Fahrzeug), Hinweis mit Regel im Protokoll (braucht „Trotzdem buchen“), CSV-Import-Warnung (Datei), „Benutzt gemeldet“ in CSV und Mail (Mail), Auswahl speichern und danach Mails (Holger).
- ☐ Tausch offline am iPhone (Flugmodus), Hinweis „Ersatz inzwischen woanders“ (Holger).
- Zurückgesetzt: M90 HLF 20 / G1 einsatzbereit, M92 Lager Gerätehaus einsatzbereit.

### Live-Prüfung Runde 11 durch Claude im Browser (Nachtrag, Test-Stadt, Build `43425f65a020`, 09.11.2026)

- ☑ „Andere Standorte anzeigen“ mit Warnung: Sollbestand „mindestens 1 Live-Testtyp 2“ auf Live-Test Wagen (M90) und HLF 20 (M93); Tausch von M90 zeigt M93 unter „Von anderen Fahrzeugen“ mit „(Sollbestand dort unterschritten)“.
- ☒ Ersatzliste nach direktem Öffnen der Seite (`geraete/134` neu geladen): veralteter Stand aus der Offline-Kopie, M92 stand angeblich auf HLF 20 / G1 mit Warnung, obwohl es im Lager Gerätehaus stand; auf der Seite gab es kein `GET devices`. → behoben in Runde 12 (Ersatzliste lädt beim Öffnen neu).
- ☑ Doppeltipp-Schutz: Klick 150 ms nach dem Öffnen auf „Trotzdem buchen“ ignoriert, späterer Klick bucht.
- ☑ Hinweis „Sollbestand unterschritten“ nennt die Regel („Live-Test Wagen: 0 von mindestens 1 Live-Testtyp 2 einsatzbereit“), mit Notiz erledigt.
- ☑ CSV-Import-Vorschau (nicht übernommen): „Sollbestand unterschritten – HLF 20: 0 von mindestens 1 Live-Testtyp 2 einsatzbereit. Die Zeile wird trotzdem übernommen.“
- ☑ CSV-Export der Historie enthält „Benutzt gemeldet“, „Getauscht gegen M92“, „Als Ersatz für M90“.
- ☒ CSV-Export der Historie: Verleihe standen als „Umgebucht“ (M91, M92, M93 nach Hattingen), obwohl JSON und App „Verliehen“ zeigten. → Runde 12: im Code stimmen CSV und JSON überein (Test `testOwnLabelsMatchTheJsonHistory` grün), Ursache lokal nicht nachzustellen; live nach dem Deploy erneut zu prüfen.
- ☑ Mail-Auswahl erscheint in den Einstellungen, sobald die Benachrichtigung an ist; danach wieder ausgeschaltet. Ankunft der Mails nicht geprüft (Holger).
- Zurückgesetzt: beide Regeln entfernt, M90 HLF 20 / G1 einsatzbereit, M91 und M94 Lager Gerätehaus in Wartung, M92 Lager Gerätehaus einsatzbereit, M93 HLF 20 einsatzbereit, Benachrichtigung aus.

## Runde 12: Ersatzliste, Tausch ohne Verbindung, CSV-Bezeichnungen, Claude-Werkzeuge (Build `d5640808c82b`, 09.11.2026)

Vom Agenten im Browser (Test-Stadt, Admin; `health` ok, keine Migration):

- ☑ Ersatzliste nach direktem Öffnen (`geraete/134` neu geladen, „Tauschen …“): erst „Wird geladen …“, dann der Stand vom Server (nur M92, Lager Gerätehaus); die Seite fragt `GET devices` und `GET locations` beim Öffnen. Dialog ohne Buchung geschlossen.
- ☑ Ursache des Befunds „Verleih steht im CSV als Umgebucht“: Die Bezeichnung „Verliehen“ wird beim Lesen aus der AKTUELLEN Aufgabe des Standorts gebildet. Nach dem Abschalten der Aufgabe „Ausgeliehen an“ (Rücksetzen nach dem Test) heißen alte Verleihe überall „Umgebucht“, im CSV wie im JSON und in der App (geprüft: `device-events` und Export zeigen für M91–M93 beide „Umgebucht“). CSV und JSON stimmen im Code überein (Test `testOwnLabelsMatchTheJsonHistory`). Offen als Frage an Holger: Soll der Verleih dauerhaft am Eintrag gespeichert werden (Migration)?
- ☑ Export enthält weiter „Benutzt gemeldet“, „Getauscht gegen M92“, „Als Ersatz für M90“, „Rückgabe“.
- ☐ Tausch bei Verbindungsabbruch in die Warteschlange (Flugmodus nach dem Antippen von „Tauschen“), nur am iPhone (Holger); im Browser-Test abgedeckt.
- ☑ Claude-Werkzeuge `report_used`, `swap_equipment`, `lend_equipment`, `list_loans`, `list_maintenance`: geprüft, Ergebnisse in `LIVETEST-MCP.md`, „Runde 12“ und „Runde 14“.
- Nichts verändert (nur gelesen, Dialog ohne Buchung geschlossen).

## Runde 13: Verleih dauerhaft im Verlauf (Build `5e108090795f`, 09.11.2026)

- ☑ Deploy: Migration 0065 (reine Erweiterung `fe_device_events.action`) lief auf dem Server, Build-Kennung stimmt, `health` ok.
- ☑ Bestehender Verlauf der Test-Stadt lässt sich über den Claude-Konnektor lesen (`list_city_history`); die früheren Verleihe (vor der Spalte, ohne Wert) heißen erwartungsgemäß „Umgebucht“.
- ☑ Verleih bleibt „Verliehen“ (Claude im Chat, 09.11.2026): M94 an Hattingen verliehen, zurückgebucht, dann Aufgabe „Ausgeliehen an“ abgeschaltet → Verlauf, „Letzte Aktivitäten“ und CSV-Export zeigen weiter „Verliehen“. Log-Mail nicht geprüft (lokal durch `LoanTest` abgedeckt).
- ☑ Claude-Werkzeuge der Abläufe aus Runde 12: geprüft, Ergebnisse in `LIVETEST-MCP.md`, „Runde 12“ und „Runde 14“.

## Live-Lauf Offline (Skript, 11.11.2026)

Siehe `LIVETEST-OFFLINE.md`, Abschnitt „Live-Lauf Offline“. Lauf 2 nach der Korrektur des Skripts, Test-Stadt, Build
des Standes vom 11.11.2026, beide Konten:
- ☑ Benutzt melden offline (C7) und Senden genau einmal (C9) mit Aktionszeit und `client_ref`.
- ☑ Tausch offline (C8) und Senden von Konto 2 genau einmal (C9).
- ☑ „Ersatz inzwischen woanders“: Hinweis `notice_id` im Ergebnis (C10).
- ☑ WebKit „iPhone 13“ (W1–W3, abgebrochene API-Anfragen, kein echtes Offline).
- ☑ Ausrüstung M90–M95 auf dem Anfangsstand (R1).

## Runde 14 (12.11.2026, Build 1ec8f212fd27, Test-Stadt, durch den Agenten im Browser)

- ☑ Dashboard ohne Sollbestand: keine Kachel „Außer Betrieb“.
- ☑ Regel „mindestens 50 Atemschutzmaske“ am „Live-Test Wagen“ gesetzt: Standortliste zeigt den Chip „außer Betrieb“, Dashboard die Kachel „Außer Betrieb · 1 · von 1 Standort mit Sollbestand“, ein Klick führt zu „Standorte“.
- ☑ Regel wieder entfernt (Chip und Kachel weg, „Noch kein Sollbestand festgelegt.“).
- ☑ Seite „Rückgabe“ (mit Platzhalter-Schlüssel, keine Buchung): vier gezeichnete Schritte über dem Formular.
- ☐ Offen für Holger: Aushänge drucken (Einladungscode und Rückgabe, eine A4-Seite), Listen am Tablet (768 und 1024 px) und am iPhone, PDFs in docs/anleitungen/ lesen.

## Runde 15: Verbesserungen aus dem Benutzertest (12.11.2026, Build `2923baad9b70`, Test-Stadt, Claude in Chrome)

Punkte nach `docs/usability/BENUTZERTEST-2026-11.md`.

- ☑ U5: „✓ Liste kopiert (8 Ausrüstungen)“ erscheint neben dem Knopf (Erfolgsfall im echten Browser; in der Wiederholung des Benutzertests scheiterte nur das Kopieren im Test-Browser).
- ☑ U3: Kästchen in der Wartung mit Tippfläche 44 × 44 px; Ersatz-Zeilen beim Tauschen 408 × 59 px, die ganze Zeile ist antippbar.
- ☑ U4: Sprunglink „Sollbestand ↓“ funktioniert, Erklärsatz im Fenster, Auswahl mit Pfaden („LF 10 / G1“).
- ☑ U7: Fenster „Bearbeiten“ der Benutzer: Speichern ohne Scrollen sichtbar, „Konto beenden“ mit Sperren/Löschen darunter, Claude-Zugang eingeklappt.
- ☑ U2: Fenster „Tauschen“ mit Titel „M90 ersetzen durch …“, Zustand ohne Vorauswahl, „Tauschen“ unten (nur Desktop-Breite).
- ☑ U11: Bestätigung nach „defekt“ mit Hinweis zum Herausnehmen und auf „Tauschen …“.
- ☑ U17: Protokoll „Buchung kam zu spät – Stand nicht geändert“.
- ☑ U20: Rückfrage „Es kommt zur Sammelstelle „Kleiderkammer“.“
- Teil 2 (13.11.2026, Build `2923baad9b70`, Holger): Abläufe Werkstatt, Rückgabe und Ausgeliehen an wieder eingeschaltet und dauerhaft vergeben (Atemschutzwerkstatt = Werkstatt, Hattingen = Ausgeliehen an, Ippingen = Rückgabe; CLAUDE.md „Abläufe der Test-Stadt“).
- ☑ U6: Sprunglinks „Verliehen / In der Rückgabe / Rückgabe-Aushang“ oben, Abschnitt „Rückgabe-Aushang“ mit Erklärung, „Aushang abschalten …“.
- ☑ U22: Formular zuerst, Bilder eingeklappt, Knopf „Nummer suchen“, nach „Weitere Ausrüstung zurückgeben“ Fokus im Nummernfeld.
- ☑ U1: M91 an Hattingen verliehen, über den Aushang als „m91“ gefunden, Beleg „Danke – Ihre Rückgabe ist angekommen“ mit Ausrüstung, Zustand, Zeit, Ablageort und „Sie müssen nichts weiter tun“; zweite Eingabe „M91 wurde bereits zurückgegeben (heute 06:15) …“; unbekannte Nummer: gemeinsame Meldung mit Beispiel „HRT 14“.
- ☑ U10: Werkstatt „Alle auswählen“ wählt 6 von 7, PA 11 (defekt) bleibt frei mit „defekt – bleibt in der Werkstatt“; Knopf „Ins Lager bringen … (6)“.
- Zurückgesetzt (Teil 2): M91 aus der Rückgabe ins Lager Gerätehaus (einsatzbereit), M90–M95 auf Anfangsstand, Testaushang Ippingen abgeschaltet; Abläufe und Aufgaben bleiben stehen.
- Wunsch (nach `docs/TODO-SPAETER.md`): Rückfrage zu „In Ordnung ins Lager …“ bzw. „… in die Sammelstelle …“ mit Knopf „Ins Lager bringen“ bzw. „In die Sammelstelle bringen“ statt nur „Bringen“.
- ☐ Offen für Holger: Fenster „Tauschen“ in Handy-Breite.
- Zurückgesetzt: M90 wieder einsatzbereit in HLF 20 / G1.

## Runde 16: Rückgabe direkt in die Sammelstelle (15.11.2026, Build `f5973aa3b9dc`, Test-Stadt, Claude in Chrome)

- ☑ Verleih: „Rückgabe-Aushang“ nennt Ippingen mit „Rückgabe“ und Kleiderkammer mit „Sammelstelle“, dazu der Hinweis „Mit dem Aushang einer Sammelstelle kommt die Ausrüstung direkt dorthin …“.
- ☑ Aushang an der Kleiderkammer erzeugt (Link und QR-Code einmal), Rückgabeseite in neuem Tab (Schlüssel aus der Adresszeile entfernt, übersteht Neuladen).
- ☑ M91 an Hattingen verliehen; Rückgabeseite: „✓ M91 · Live-Testtyp 2 – wird in „Kleiderkammer“ abgegeben.“, Zustand nur „Benutzt“ (vorgewählt) und „Defekt“, kein „In Ordnung“.
- ☑ Zurückgegeben als benutzt: Beleg mit Zustand „Benutzt“, Zeit, „Abgelegt in „Kleiderkammer““; M91 danach in Kleiderkammer, Status benutzt, Verlauf „Rückgabe“ von „Live-Test Runde 16 (ohne Anmeldung)“, auf der Seite Wartung unter der Sammelstelle, Verleih beendet, „In der Rückgabe“ 0.
- ☑ Zweite Eingabe „m91“: „M91 wurde bereits zurückgegeben. Sie müssen nichts weiter tun.“ (mit Zeit, ohne Namen); `condition` „ok“ am Sammelstellen-Aushang → 400 „Hier kann Ausrüstung nur als „benutzt“ oder „defekt“ zurückgegeben werden.“
- ☑ Aushang abgeschaltet (Rückfrage) → Link gilt nicht mehr.
- ☑ Rückgabe über den Aushang eines Rückgabe-Standorts (Ippingen) unverändert: „In Ordnung“ wählbar, Beleg „Abgelegt in „Ippingen““.
- ☑ Verleih → In der Rückgabe: Bestätigungsknöpfe „Ins Lager bringen“ bzw. „In die Sammelstelle bringen“; M91 per „Ins Lager bringen“ ins Lager Gerätehaus.
- Nicht live geprüft: Zustandsknöpfe im Tauschen-Fenster (Browser-Test in fünf Profilen grün, Bild in der Anleitung).
- ☐ Offen für Holger: Rückgabe am Handy über einen gedruckten Aushang an einer Sammelstelle; Fenster „Tauschen“ am Handy.
- Zurückgesetzt: M91 einsatzbereit im Lager Gerätehaus, Aushänge der Kleiderkammer und von Ippingen abgeschaltet, nichts verliehen; Abläufe und Aufgaben bleiben stehen.

## Runde 01.12.2026: Anmerkungen Phil (Build `77a89725442d`, Test-Stadt, Claude in Chrome)

- ☑ Verleihen: „9“ im Nummernfeld zeigt Vorschläge in der Reihenfolge der Suche (HRT 9, M9, PA 9, M90, M91, M92) mit Typ und Standort; Antippen von M90 nimmt sie in die Liste, das Feld ist danach leer. Fenster abgebrochen, nichts verliehen.
- ☑ Hattingen (Variante A): M90 per `POST devices/134/state` auf Hattingen umgebucht → `GET loans` zeigt den Verleih an „Hattingen“ ohne Ansprechpartner und Frist, Verlauf „Verliehen“.
- ☑ Werkstatt: M91 (einsatzbereit) ohne Status in die Atemschutzwerkstatt → 409 „In die Werkstatt kommt Ausrüstung nur „in Wartung“ oder „defekt“ …“; M91 blieb im Lager Gerätehaus.
- ☑ Rückgabe: Aushang Ippingen kurz erzeugt; `returns/suggest` mit „9“ → nur M90 (verliehen), falscher Schlüssel → 400; Rückgabeseite: Name, „9“ → Vorschlag M90, Antippen → Zeile in „Zurückgeben (1)“, „Zurückgeben“ → Fortschritt „0 von 1 gesendet …“, Beleg „Danke – Ihre Rückgabe ist angekommen“ mit „M90 (Live-Testtyp 2) · In Ordnung · heute 15:19“ und „Abgelegt in „Ippingen““.
- Nicht live prüfbar: Kamera (Dauer-Scan in Verleihen und Rückgabe), Handscanner, iPhone.
- ☐ Offen für Holger: mehrere Etiketten nacheinander mit der Handy-Kamera scannen (Verleihen und Rückgabe); Rückgabe mehrerer Teile am Handy; Werkstatt-Hinweis am Handy beim Umbuchen.
- Zurückgesetzt: M90 einsatzbereit in HLF 20 / G1 (Verleih damit beendet), Aushang Ippingen abgeschaltet, nichts verliehen, nichts in der Rückgabe; M91 unverändert.
- Nachtrag (Build `d52cac3d0422`): ☑ Verleihen, „95“ + Enter → M95 direkt in der Liste; „9“ + Enter → „3 Ausrüstungen passen zu „9“ – bitte unten antippen.“ mit den Vorschlägen. Fenster abgebrochen, nichts verliehen. Rückgabeseite mit Teilnummer nur im Browser-Test geprüft (ohne Aushang).

## 04.12.2026: Verleih außer Haus und „Unterwegs“ (Build `6a08853aa3b1`, Test-Stadt, Claude in Chrome)

- ☑ Standort „Außer Haus“ (Extern) angelegt, im Fenster „Bearbeiten“ Aufgabe „Ausgeliehen an“ mit Haken „für Verleih außer Haus“ → Chip „Ausgeliehen an · außer Haus“.
- ☑ Verleih → „Gründe für „Außer Haus““: „Lehrgang“ angelegt, Meldung „Grund „Lehrgang“ angelegt.“
- ☑ Verleihen: Frage „Art des Verleihs“, „An einen Standort“ vorgewählt; „Außer Haus“ ohne Grund → „Bitte geben Sie den Grund an (z. B. Lehrgang).“; Knopf „Lehrgang“ setzt den Grund.
- ☑ M91 und M92 per Nummer + Enter gesammelt und außer Haus verliehen → „2 Ausrüstungen an „Außer Haus“ verliehen.“; „Unterwegs“ zeigt die Gruppe „Außer Haus: Lehrgang“ (2) mit „ausgegeben 04.12.2026 · seit heute“, „keine Frist“, ohne Rot.
- ☑ `device-summary`: `on_loan` 2, `ready_on_loan` 2; Dashboard „56 von 70“ einsatzbereit (vorher 58), „6 defekt · 6 in Wartung · 2 verliehen“, Kachel „Verliehen 2“.
- ☑ Ausrüstungsliste: M91 und M92 „einsatzbereit · verliehen“ am Standort „Außer Haus“.
- ☑ Verlauf M91 und „Letzte Aktivitäten“: „Verliehen“, Lager Gerätehaus → Außer Haus, „Grund: Lehrgang“.
- ☑ Direkte Umbuchung beider auf Lager Gerätehaus → `on_loan` false, `GET loans` ohne offenen Verleih, `on_loan` der Stadt 0.
- Beobachtung: Ein Enter direkt nach dem automatisierten Tippen von „M92“ nahm die Nummer nicht auf, das zweite Enter schon (wohl nur die Geschwindigkeit der Automatisierung; von Hand prüfen, Punkt unten).
- Nicht live prüfbar: Kamera-Scan (QR-Code und GS1-DataMatrix nur im Browser-Test geprüft), Handy.
- ☐ Offen für Holger: am Handy mehrere Masken per Kamera sammeln und außer Haus verleihen; „M92“ tippen und sofort Enter (wird sie aufgenommen?); Rückgabe über den Aushang für außer Haus verliehene Ausrüstung.
- Zurückgesetzt: M91 und M92 einsatzbereit im Lager Gerätehaus, nichts verliehen. Standort „Außer Haus“ und Grund „Lehrgang“ bleiben (Abläufe der Test-Stadt).

## 04.12.2026: Sammeltausch auf „Suchen“ (Build `a707c85e8c0f`, Test-Stadt, Claude in Chrome)

- ☑ Nach dem Deploy lief zuerst die alte Version (`6a08853aa3b1`), der Knopf fehlte; nach einem Seitenwechsel neue Version, Knopf „Tauschen (mehrere Ausrüstungen)“ da (Update wie vorgesehen).
- ☑ M90 (HLF 20 / G1), M91 (Lager), M93 (HLF 20), M94 (Lager) und M7 (Atemschutzmaske, Lager) per Nummer + Enter erfasst → Paare M90 ⇄ M91 und M93 ⇄ M94; M7 „Ohne passenden Partner – Keine passende Ausrüstung auf einem Fahrzeug: Atemschutzmaske“, „Jetzt tauschen (2)“ gesperrt mit Satz „Eine Ausrüstung hat noch keinen Partner …“.
- ☑ M7 entfernt, Zustand „Benutzt“ → Knopf frei; Rückfrage „2 Paare tauschen?“ → Beleg „M90 ⇄ M91 · getauscht“, „M93 ⇄ M94 · getauscht“.
- ☑ Server: M90 und M93 benutzt in der Kleiderkammer („Getauscht gegen M91“ bzw. „M94“), M91 in HLF 20 / G1 und M94 in HLF 20 einsatzbereit („Als Ersatz für …“).
- Nicht live geprüft (keine Spezifikation und keine Zuordnung an Live-Testtyp 2; Browser- und PHP-Tests decken es ab): gelb nur gegen gelb, Zuordnung geht über mit Name im Beleg, Offline-Warteschlange, Kamera.
- ☐ Offen für Holger: am Handy mehrere Masken per Kamera erfassen und tauschen; mit einer gelben Maske und einer zugeordneten Maske prüfen (Person im Beleg).
- Zurückgesetzt: M90 HLF 20 / G1, M93 HLF 20, M91 und M94 Lager Gerätehaus, alle einsatzbereit (Kommentar „Live-Test zurückgesetzt“).

## 09.12.2026: Mehrere Merkmale mit Tauschregel (Build `53e2b0415416`, Test-Stadt, Claude in Chrome)

- ☑ Migrationen 0077/0078 liefen beim Deploy (Sicherung vorher); bestehende Merkmale von „Live-Testtyp 2“ (Live-Brille, Live-Standard, beide deaktiviert) mit Regel „Muss gleich sein“.
- ☑ „Ausrüstungstypen“ → „Live-Testtyp 2 bearbeiten“: je Merkmal „Beim Tausch – <Name>“ mit „Muss gleich sein“, „Ersatz muss es auch haben“, „Beim Tausch egal“; Live-Brille egal, Live-Standard „Ersatz muss es auch haben“, beide aktiv → „Merkmale von „Live-Testtyp 2“ gespeichert.“, Zeile „Merkmale: Live-Brille (Freigabe, beim Tausch egal) · Live-Standard (Ersatz muss es auch haben)“.
- ☑ M93 „Bearbeiten“: Merkmale als Kästchen, beide gewählt → Stammdaten „Merkmale: Live-Brille, Live-Standard“; API `features` mit beiden, `spec` = Live-Brille (kleinste ID).
- ☑ Server: Tausch M93 → M94 (ohne Merkmale) abgelehnt, 409 „… Der Ersatz muss auch „Live-Standard“ haben.“ (nichts gebucht).
- ☑ Sammeltausch: M93 + M92 (ohne Merkmale) → kein Paar („Es fehlt ein Ersatz: Live-Testtyp 2 · Live-Brille, Live-Standard“); M94 mit nur Live-Standard dazu → Paar M93 ⇄ M94 (Brille egal), M92 ohne Partner. Nicht getauscht.
- ☐ Offen für Holger: am Handy Merkmale wählen; bei den Masken in Immendingen Merkmale und Regeln wie gewünscht einstellen (gelb „Ersatz muss es auch haben“, Maskenbrille „Beim Tausch egal“).
- Zurückgesetzt: M93 und M94 ohne Merkmale (Kommentar „Live-Test zurückgesetzt“), Live-Brille und Live-Standard wieder deaktiviert mit „Muss gleich sein“; alle M90–M95 einsatzbereit am bisherigen Standort.
