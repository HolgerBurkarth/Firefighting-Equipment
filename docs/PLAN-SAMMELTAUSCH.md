# Plan: Sammeltausch auf „Suchen“ (Wunsch Holger, 04.12.2026)

Stand: Entwurf, Entscheidungen F1–F5 offen. Nichts umgesetzt.

## Wunsch
Auf „Suchen“ ein Knopf „Tauschen“. Er öffnet eine eigene Eingabe, in der beliebig viele Ausrüstungen per Scan
oder Nummer erfasst werden. Die App ordnet sie selbst zwei Gruppen zu („heraus“ und „Ersatz“), bildet Paare und
bucht mit „Jetzt tauschen“ alle Paare um. Was in keine der beiden Gruppen passt, ist als „nicht tauschbar“
gekennzeichnet. Besondere Masken (z. B. gelbe) tauschen nur gegen eine passende.

## Prüfung der Anforderung
- **Machbar mit dem, was es gibt:** Der Tausch eines Paars (`POST devices/swap`) ist fertig: eine Transaktion,
  gemeinsame `swap_id` im Verlauf, Ersatz an den Platz der alten, alte in die Sammelstelle, Prüfung des
  Sollbestands, offline über die Warteschlange. Der Sammeltausch ist im Kern „viele Paare nacheinander senden“,
  wie die Mehrfach-Rückgabe. Eine neue Sammelroute ist nicht nötig.
- **Lücke 1 – Spezifikation:** Der heutige Tausch prüft die Spezifikation nicht. Eine gelbe Maske lässt sich
  gegen eine Standard-Maske tauschen. Das muss der Server prüfen (gilt dann auch für den einzelnen Tausch).
- **Lücke 2 – Zuordnung der Gruppen:** „von“ und „nach“ muss die App aus dem Standort ableiten. Das geht
  zuverlässig nur mit einer klaren Regel (siehe unten) und einem Ausweg von Hand.
- **Lücke 3 – „immer Zweierpaare“:** Bleibt eine Ausrüstung ohne Partner, muss klar sein, ob „Jetzt tauschen“
  gesperrt ist oder nur die Paare bucht (F1).
- **Nicht Teil davon:** Zuordnung an Personen. Die herausgehende Maske verliert ihre Zuordnung wie heute bei
  „benutzt“/„defekt“, die neue bekommt keine (F5).

## Ablauf in der App
1. **Einstieg:** Auf „Suchen“ unter „Code scannen“ der Knopf „Tauschen“ (nur mit Aktion `device.swap`). Er öffnet
   die Ansicht `suchen?tauschen=1`, bildschirmfüllend wie der Scanner (`FocusHeader`, Zurück schließt nur die
   Ansicht, ungespeicherte Eingaben über `useUnsavedInput`).
2. **Erfassen:** Feld „Nummer oder Code“ mit Fokus (USB-Scanner und Enter wie auf der Rückgabeseite),
   Vorschläge beim Tippen (`rankDevices`), Knopf „Mit der Kamera scannen“ (`CodeScanner` mit `continuous`,
   Rückmeldung je Code unter dem Bild: „M5 → heraus“, „M14 → Ersatz“, „M7 nicht tauschbar: …“). Doppelt
   erfasst → Hinweis, nicht noch einmal. Höchstens 100 Ausrüstungen.
3. **Gruppen** (Regel, sobald erfasst; aus der lokalen Kopie):
   - **Heraus:** steht auf einem Fahrzeug (Standort der Ebene 1 der Art Fahrzeug ohne Aufgabe Lager, auch im
     Fach), Status beliebig außer ausgesondert.
   - **Ersatz:** einsatzbereit und steht nicht auf einem Fahrzeug, nicht in Sammelstelle, Werkstatt, Rückgabe
     und nicht bei einem Leihnehmer (also Lager, Räume, Extern).
   - **Nicht tauschbar** mit Grund: ausgesondert, verliehen, in Sammelstelle/Werkstatt/Rückgabe, außerhalb
     eines Fahrzeugs nicht einsatzbereit, unbekannt, Einmalgerät bei Rolle mit „nur Benutzt melden“.
   - Von Hand: je Zeile „In die andere Gruppe“ (z. B. Ersatz von einem anderen Fahrzeug, F2). Ein Ersatz von
     einem Fahrzeug, dessen Sollbestand dadurch unterschritten würde, bekommt die Warnung wie heute.
4. **Paare:** gleicher Ausrüstungstyp UND gleiche Spezifikation („ohne Spezifikation“ nur mit „ohne“). Je Typ
   und Spezifikation in der Reihenfolge des Erfassens. Anzeige je Paar: „M5 (HLF 20 / G1, gelb) ⇄ M14 (Lager)“.
   Ein Paar lässt sich lösen und neu bilden (Antippen einer anderen passenden Ausrüstung).
   - **Ohne Partner** (z. B. 3 heraus, 2 Ersatz derselben Art): eigene Liste „Ohne passenden Partner“ mit Grund
     „Es fehlt 1 Ersatz: Atemschutzmaske · gelb“. Behandlung siehe F1.
5. **Zustand der herausgehenden:** „Zustand für alle“ (benutzt, defekt, in Wartung; ohne Vorauswahl wie beim
   einzelnen Tausch; „in Wartung“ fehlt bei der Einschränkung `no_maintenance`), je Paar änderbar wie bei der
   Mehrfach-Rückgabe. Kommentar freiwillig, für alle.
6. **Jetzt tauschen (N Paare):** Rückfrage mit Zusammenfassung (N Paare, Ziel der alten: Sammelstelle bzw.
   „Standort bleibt“, ggf. „M7 bleibt unverändert“), dann je Paar `POST devices/swap` nacheinander („3 von 8
   getauscht …“). Offline (Streifen, Kopie nicht zu alt): je Paar ein Eintrag `swap` in der Warteschlange wie
   heute.
7. **Ergebnis:** Beleg je Paar „M5 ⇄ M14 · getauscht“; gescheiterte Paare bleiben mit Meldung des Servers in der
   Liste (Versionskonflikt, Sollbestand, Spezifikation), alles andere verschwindet. Mit `stock.override` bei
   Sollbestand „Trotzdem tauschen …“ je Paar wie heute.

## Backend
- `DeviceRepository::swap`: Typ und Spezifikation des Ersatzes müssen zu der herausgehenden passen
  (online 409 `rule_violation` „M5 ist „Atemschutzmaske · Gelbe Maske“, M14 „Atemschutzmaske · Standard“.“).
  Offline (Wirklichkeit gewinnt) wird gebucht, dazu Hinweis `swap_replacement_moved` mit Grund (keine neue Art).
  Heute erlaubt der einzelne Tausch gleichwertige Typen einer verletzten Regel des Sollbestands; diese Ausnahme
  bleibt nur, wenn beide keine Spezifikation haben (F3).
- Keine Migration, keine neue Route, `X-Client-Api` bleibt 3. Claude: `swap_equipment` prüft dasselbe.
- Einzeltausch (`SwapDialog`): Vorschläge nur mit gleicher Spezifikation.

## Offene Entscheidungen
- **F1 Ohne Partner:** (a) „Jetzt tauschen“ tauscht nur die Paare, die übrigen bleiben mit Hinweis in der Liste
  (Vorschlag), oder (b) gesperrt, bis jede Ausrüstung einen Partner hat oder entfernt ist.
- **F2 Gruppen:** Regel „auf einem Fahrzeug = heraus, sonst Ersatz“ passt? Oder zählen auch Räume (z. B.
  Kleiderkammer mit ausgegebenen Masken) als Einsatzort?
- **F3 Typen:** Nur derselbe Ausrüstungstyp (Vorschlag) oder auch gleichwertige Typen einer Sollbestand-Regel?
- **F4 Spezifikation:** Genau gleich (Vorschlag). Darf eine Maske „ohne Spezifikation“ gegen „Standard“ tauschen?
- **F5 Zuordnung an Personen:** Die herausgehende verliert sie; soll die neue sie übernehmen (Vorschlag: nein,
  „Mir zuordnen“ bleibt der Weg)?

## Schritte (nach den Antworten)
S1 Backend: Prüfung von Typ und Spezifikation beim Tausch, Tests (`StockSwapTest`, Claude-Werkzeug) ·
S2 App: Logik `src/data/bulkSwap.ts` (Gruppen, Paare, Gründe; Unit-Tests) · S3 App: Ansicht „Tauschen“ auf
„Suchen“ mit Senden, offline, Beleg; Browser-Test `bulkSwap.spec.ts` (auch Kamera, Handy-Breite) · S4 Einzeltausch
nach Spezifikation · S5 Anleitungen, CLAUDE.md · Ende der Runde: alle Tests, CI, Deploy, Live-Test (M90–M99).
