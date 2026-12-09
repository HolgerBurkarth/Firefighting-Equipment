# Plan: Mehrere Merkmale je Ausrüstung (Antwort Phil, 09.12.2026)

Stand: in Arbeit. Quelle: Antwort von Phil auf die Fragen zum Sammeltausch (`docs/PLAN-SAMMELTAUSCH.md`, F3/F4).

## Antworten von Phil
1. „Ohne Spezifikation“ und „Standard“ gelten beim Tausch als gleich (b).
2. Eine Maske hat mehrere Merkmale (heute zwei: gelb, Maskenbrille). Eine Maskenbrille darf gegen eine Standardmaske
   getauscht werden; eine gelbe Maske nur gegen eine gelbe. Die Regeln sollen in der App frei einstellbar sein.
3. Getauscht wird nur innerhalb desselben Ausrüstungstyps (bestätigt).

## Umsetzung
- Aus „Spezifikation“ (genau ein Wert) werden **Merkmale** (beliebig viele je Ausrüstung). Die Liste der Merkmale
  bleibt je Ausrüstungstyp pflegbar (Tabelle `fe_device_type_specs`, „nur mit Freigabe“ und Deaktivieren wie bisher).
- Je Merkmal eine **Tauschregel** (Spalte `swap_rule`, Migration 0077), wählbar im Fenster des Ausrüstungstyps:
  - `match` „Muss gleich sein“: herausgehende und Ersatz haben es beide oder beide nicht (Standard, wie bisher).
  - `keep` „Ersatz muss es auch haben“: hat die herausgehende es, muss der Ersatz es haben; umgekehrt egal.
  - `any` „Beim Tausch egal“.
  Für Phil: gelb = „Ersatz muss es auch haben“ (oder „Muss gleich sein“), Maskenbrille und Standard = „Beim Tausch
  egal“. Damit gilt auch Antwort 1 ohne Sonderfall: Eine Maske ohne Merkmale ist die Standardmaske.
- Zwei Ausrüstungen passen, wenn der Typ gleich ist und jedes Merkmal einer der beiden seine Regel erfüllt
  (Server `DeviceRepository::swap`, App `swapMismatch`). Der Sammeltausch bildet die Paare als größtmögliche
  Zuordnung (bei einseitigen Regeln ist „gleich“ nicht mehr symmetrisch), bei mehreren Möglichkeiten in der
  Reihenfolge des Erfassens.
- Speicher: Tabelle `fe_device_features` (Migration 0078, Ausrüstung ↔ Merkmal, Fremdschlüssel stellen sicher, dass
  das Merkmal zum Typ der Ausrüstung gehört); dieselbe Migration übernimmt den bisherigen Wert (`INSERT … SELECT`).
  `fe_devices.spec_id` bleibt vorerst und zeigt immer auf das Merkmal mit der kleinsten ID (alte Apps lesen `spec`);
  Entfernen der Spalte später nur nach Rückfrage (`docs/TODO-SPAETER.md`).
- API (nur erweitert, `X-Client-Api` bleibt 3): `features [{id, name, swap_rule}]` an jeder Ausrüstung (`spec` bleibt),
  `spec_ids` (Liste) beim Anlegen und Bearbeiten (`spec_id` gilt weiter als ein Merkmal), `swap_rule` an jedem Merkmal
  des Typs und beim Anlegen/Ändern eines Merkmals. Filter `spec_id` = hat dieses Merkmal.
- „Nur mit Freigabe“: Wer sich eine Ausrüstung selbst zuordnet, braucht die Freigabe für jedes ihrer Merkmale, das
  eine verlangt.
- Oberfläche: „Merkmale“ statt „Spezifikation“; Auswahl als Kästchen (Neu, Bearbeiten), Anzeige „gelb, Maskenbrille“,
  CSV-Spalte „Merkmale“ (Namen durch Komma getrennt, die alte Überschrift „Spezifikation“ gilt weiter), Verlauf
  „Merkmale: gelb → gelb, Maskenbrille“.

## Schritte
K1 Backend (Migrationen, Speichern, Tauschregeln, CSV, Claude-Werkzeuge) · K2 App (Pflege der Regeln, Auswahl,
Anzeige, Sammeltausch und Einzeltausch, Suche, Filter) · K3 Anleitungen und Dokumentation · Ende der Runde: alle
Tests, CI, Deploy, Live-Test in der Test-Stadt.
