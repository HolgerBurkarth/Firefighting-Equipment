# Plan: Sammeltausch auf „Suchen“ (Wunsch Holger, 04.12.2026)

> **Nachtrag 09.12.2026 (Antwort Phil):** Aus der Spezifikation wurden mehrere Merkmale je Ausrüstung mit Tauschregel
> je Merkmal („Muss gleich sein“, „Ersatz muss es auch haben“, „Beim Tausch egal“). Paare bildet der Sammeltausch
> seitdem nach diesen Regeln als größtmögliche Zuordnung; F4 unten gilt in dieser Form. Plan: `docs/PLAN-MERKMALE.md`.

Stand: Entscheidungen Holger 04.12.2026 (siehe unten), umgesetzt 04.12.2026 (Backend, App, Einzeltausch, Anleitungen).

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
- **Zuordnung an Personen (F5):** Die Zuordnung der herausgehenden geht auf den Ersatz über.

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
   - Kein Umschalten von Hand (F2: nur Fahrzeuge sind Einsatzort; Ersatz von einem anderen Fahrzeug bleibt dem
     einzelnen Tausch vorbehalten).
4. **Paare:** gleicher Ausrüstungstyp UND gleiche Spezifikation („ohne Spezifikation“ nur mit „ohne“). Je Typ
   und Spezifikation in der Reihenfolge des Erfassens. Anzeige je Paar: „M5 (HLF 20 / G1, gelb) ⇄ M14 (Lager)“.
   Paare bildet nur die App; wer andere Paare will, entfernt Ausrüstung und erfasst sie neu.
   - **Ohne Partner** (z. B. 3 heraus, 2 Ersatz derselben Art): eigene Liste „Ohne passenden Partner“ mit Grund
     „Es fehlt 1 Ersatz: Atemschutzmaske · gelb“. Behandlung siehe F1.
5. **Zustand der herausgehenden:** ein Zustand für alle (benutzt, defekt, in Wartung; ohne Vorauswahl wie beim
   einzelnen Tausch; „in Wartung“ fehlt bei der Einschränkung `no_maintenance`). Kommentar freiwillig, für alle.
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

## Entschieden (Holger, 04.12.2026)
- **Zustand:** immer einer für alle herausgehenden (kein Ändern je Paar).
- **F1 Ohne Partner:** „Jetzt tauschen“ ist gesperrt, bis jede erfasste Ausrüstung der Gruppen „heraus“ und
  „Ersatz“ einen Partner hat oder entfernt ist. Nicht tauschbare zählen nicht (sie werden nie gebucht, lassen
  sich aber entfernen).
- **F2 Gruppen:** nur Fahrzeuge sind Einsatzort („heraus“).
- **F3 Typen:** keine Antwort, es gilt der Vorschlag: nur derselbe Ausrüstungstyp.
- **F4 Spezifikation:** Eine gelbe Maske wird nur durch eine gelbe ersetzt. Ob „ohne Spezifikation“ und
  „Standard“ gegeneinander tauschen dürfen, ist noch offen; bis dahin gilt streng „genau gleich“ (lässt sich
  später lockern).
- **F5 Zuordnung:** Die Zuordnung an eine Person geht auf den Ersatz über. Die App meldet zurück, welche Person
  betroffen ist (in der Paarzeile, in der Rückfrage und im Beleg). Ein Ersatz, der einer anderen Person
  zugeordnet ist, ist nicht tauschbar (Server: 409).

## Schritte (nach den Antworten)
S1 Backend: Prüfung von Typ und Spezifikation beim Tausch, Tests (`StockSwapTest`, Claude-Werkzeug) ·
S2 App: Logik `src/data/bulkSwap.ts` (Gruppen, Paare, Gründe; Unit-Tests) · S3 App: Ansicht „Tauschen“ auf
„Suchen“ mit Senden, offline, Beleg; Browser-Test `bulkSwap.spec.ts` (auch Kamera, Handy-Breite) · S4 Einzeltausch
nach Spezifikation · S5 Anleitungen, CLAUDE.md · Ende der Runde: alle Tests, CI, Deploy, Live-Test (M90–M99).
