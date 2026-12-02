# Konzept: Pflichtstunden – Ermäßigungen, individuelle Sollstunden und Übertragskonten

## Zielbild
Das Pflichtstunden-Modul soll so erweitert werden, dass:
1. in den Settings neben dem Standard-Stundensatz ein **ermäßigter Stundensatz** gepflegt werden kann,
2. in der Pflichtstunden-Verwaltung pro Familie ein **Sollstunden-Modell** zugewiesen werden kann (Standard, ermäßigt, individuell),
3. ein **Pflichtstunden-Konto je Familie und Zeitraum** geführt wird, inkl. Übertrag in den Folgezeitraum, gesteuert per Setting.

## Ist-Zustand (relevante Basis)
- Globale Pflichtstunden-Settings sind in `PflichtstundenSetting` hinterlegt (u. a. `pflichtstunden_anzahl`, `pflichtstunden_betrag`).
- Berechnung von Soll/Offen/Beitrag erfolgt aktuell global über alle Familien hinweg (Web-Controller, API-Controller, Export).
- Familienbildung erfolgt über `users.sorg2` (Familien-Logik bereits vorhanden).
- Es gibt bereits Zeitraum-Logik inkl. Auswahl vergangener Zeiträume (`year`-Parameter).

## Soll-Konzept

### 1) Erweiterung der Settings
Neue Settings im Bereich `pflichtstunden`:
- `pflichtstunden_anzahl_ermaessigt` (int, min 0)
- `pflichtstunden_betrag_ermaessigt` (decimal, min 0)
- `konto_uebertrag_aktiv` (bool)

UI-Erweiterung im Pflichtstunden-Tab:
- Eingabefelder für ermäßigte Sollstunden und ermäßigten Satz
- Checkbox „Übertrag in neuen Zeitraum aktivieren“
- optional Feld „maximal übertragbare Stunden“

### 2) Familienbezogene Sollstunden-Zuweisung
Neue Tabelle: `pflichtstunden_family_rules` (zeitraumbezogen)
- `id`
- `family_key` (string/int; stabil aus vorhandener Familienlogik)
- `period_year` (int, Startjahr des Zeitraums)
- `mode` enum: `standard|reduced|custom`
- `custom_required_hours` decimal nullable
- `custom_hourly_rate` decimal nullable (optional für spätere Erweiterung)
- `created_by`, `updated_by`, timestamps

Regeln:
- `standard`: nutzt globale Standardwerte
- `reduced`: nutzt globale ermäßigte Werte
- `custom`: nutzt `custom_required_hours`; Stundensatz standardmäßig aus `pflichtstunden_betrag` (oder optional `custom_hourly_rate`)

Verwaltungs-UI:
- In der Familienübersicht je Familie: Sollstunden-Modus auswählbar
- Bei `custom`: zusätzlich Eingabe individuelle Sollstunden
- Sichtbar pro ausgewähltem Zeitraum (`year`), damit historische Korrektheit gewährleistet bleibt

### 3) Kontoführung und Übertrag
Neue Tabelle: `pflichtstunden_family_accounts`
- `id`
- `family_key`
- `period_year`
- `opening_balance_minutes` (Startsaldo)
- `earned_minutes` (bestätigte Minuten im Zeitraum)
- `required_minutes`
- `closing_balance_minutes`
- `carried_to_next_minutes`
- `carryover_applied` (bool)
- timestamps

Berechnungslogik pro Zeitraum:
1. `opening_balance_minutes` = Übertrag aus Vorperiode (wenn `konto_uebertrag_aktiv = true`)
2. `earned_minutes` = bestätigte Pflichtstunden der Familie im Zeitraum
3. `required_minutes` = gemäß zugewiesenem Modus (standard/reduced/custom)
4. `closing_balance_minutes = opening + earned - required`
5. `offene_minuten = max(0, -closing_balance_minutes)` (wenn Minus)
6. `beitrag = offene_stunden * angewandter_stundensatz`
7. Übertrag in Folgeperiode:
   - wenn aktiv: `max(0, closing_balance_minutes)` (oder inkl. Minusbetrag je fachlicher Entscheidung)
   - optional gedeckelt durch `konto_uebertrag_max_stunden`
   - **nur positives Guthaben übertragen**, keine Minusbeträge.


## Auswirkungen auf bestehende Komponenten
- `app/Settings/PflichtstundenSetting.php`: neue Felder
- `database/settings/*`: neue Settings-Migrationen
- `resources/views/settings/tabs/pflichtstunden-tab.blade.php`: neue Eingaben
- `app/Http/Controllers/SettingsController.php`: Validierung/Speichern der neuen Settings
- `app/Http/Controllers/PflichtstundeController.php`: Berechnungen auf familien-/zeitraumbezogene Regeln + Kontosalden umstellen
- `app/Http/Controllers/API/PflichtstundeController.php` + `PflichtstundeStatsResource`: neue Soll- und Konto-Logik in API-Antworten
- `app/Exports/PflichtstundenExport.php`: Export um Soll-Modus/Kontostand/Übertrag ergänzen

## Migrations- und Einführungsstrategie
1. DB-Strukturen + Settings ergänzen (ohne Verhalten zu ändern).
2. Fallback-Regeln aktivieren:
   - wenn keine Familienregel existiert => `standard`
   - wenn kein Konto existiert => `opening_balance_minutes = 0`
3. Verwaltungsmasken freischalten.
4. Kontosalden initial für laufenden Zeitraum neu berechnen.
5. Optionales Backfill für Vorjahre per Artisan-Command.

## Gelingensfaktoren
- **Periodensichere Datenhaltung**: Regeln und Kontostände müssen pro Zeitraum gespeichert werden, nicht nur global.
- **Deterministische Berechnung**: identische Ergebnisse in Verwaltung, Elternansicht, API und Export.
- **Nachvollziehbarkeit/Audit**: Änderungen an Familienregeln und Kontosalden müssen revisionierbar sein.
- **Saubere Fallbacks**: Ohne neue Zuordnung muss Bestandssystem unverändert funktionieren.
- **UI-Klarheit**: Modus und finanzielle Auswirkung müssen für Verwaltung sofort erkennbar sein.
- **Zeitraumwechsel**: Eine Veränderung des Start- oder Endezeitpunktes der Perioden muss ohne Probleme funktionieren. Erfordert keine manuelle Bearbeitung der Konten, sondern automatische Anpassung.

## Abnahmekriterien (fachlich)
- Ermäßigter Stundensatz ist in Settings pflegbar und wird korrekt verwendet.
- Pro Familie kann je Zeitraum Standard/Ermäßigt/Individuell gesetzt werden.
- Offene Stunden und Beitrag rechnen sich pro Familie gemäß zugewiesenem Modus korrekt.
- Bei aktivem Übertrag wird Guthaben in den Folgezeitraum übernommen; bei deaktiviertem Übertrag nicht.
- Historische Zeiträume bleiben unverändert reproduzierbar.

## Zusätzliche Verbesserungsvorschläge (mindestens 3)
1. **Massenbearbeitung für Familienregeln**  
   Bulk-Zuweisung (Filter + Mehrfachauswahl), damit z. B. alle Familien einer Gruppe schnell auf „ermäßigt“ gesetzt werden können.

2. **Regel-Historie mit Begründungspflicht**  
   Bei Wechsel auf `custom` verpflichtendes Begründungsfeld; Historie in der Verwaltung sichtbar.

3. **Stichtags-Simulation vor Periodenwechsel**  
   Vorschau „Wenn heute abgeschlossen würde“ mit Übertrag und Beitrag je Familie zur frühen Steuerung.

4. **Automatischer Jahresabschluss-Job**  
   Geplanter Job zum Periodenwechsel, der Konten fixiert, Überträge schreibt und einen Abschlussreport erzeugt.

5. **Transparenz für Elternansicht**  
   Anzeige von Soll-Modell, Startsaldo, aktuellem Stand und voraussichtlichem Übertrag in der persönlichen Pflichtstunden-Seite. Wenn der Übertrag aktiv ist, wird der Elternansicht klar angezeigt, wie viele Stunden ins nächste Jahr übernommen werden.
