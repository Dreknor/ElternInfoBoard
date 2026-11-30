# Beitragserstellung: umgesetzte Vormerkungen und offene Punkte

## Umgesetzt

### 1. Dringende Nachricht: Versand erst nach Freigabe und Schritt 2

- `App\Services\UrgentPostMailer` merkt den Versand in `posts.urgent_pending` vor
  (Migration `2026_11_30_000001_add_urgent_pending_to_posts`) und versendet erst, wenn
  - der Beitrag freigegeben ist und
  - eine in Schritt 2 einzurichtende Rückmeldung (Abfrage, Text, Terminliste, Umfrage) gespeichert ist.
- Schritt 2 gilt als erledigt, sobald irgendeine Rückmeldung oder Umfrage am Beitrag hängt.
- Auslöser für den Nachversand: `NachrichtenController::release()`, `update()`,
  `RueckmeldungenController::store()/storeAbfrage()/storeTerminliste()` (über `afterStep2()`),
  `createDiskussionRueckmeldung()`, `createImageRueckmeldung()`, `PollController::store()`.
- `store()` und `update()` prüfen gemeinsam über `rejectUrgent()`: Recht, „nur Schüler“
  (wird abgelehnt) und Passwort. Bei Fehlern bleiben die Eingaben erhalten (`withInput`).
- Versand und Statusmail laufen über die Warteschlange (`queue()`), auch beim Bearbeiten.
- Weiterhin nur E-Mail, kein Push.
- Tests: `tests/Feature/UrgentPostMailTest.php`.

### 2. Terminvorschlag aus einem Datum im Beitrag

- `App\Support\PostDateDetector` findet `TT.MM.JJJJ` und `TT.MM.` (dann das nächste
  Vorkommen) im Fließtext von Überschrift und HTML-Text; ungültige Daten werden ignoriert.
- Der Termin ist mit Name (Überschrift ohne Datum), Datum und „ganztägig“ vorbelegt.
- Der Vorschlag kommt nach dem Speichern ohne Rückmeldung, bei sofort fertigen Rückmeldungen
  und nach Abschluss von Schritt 2 – jeweils nur mit dem Recht, Termine anzulegen.
- Keine Dubletten: Gibt es am Tag schon einen Termin mit demselben Namen (Groß-/Kleinschreibung
  egal), wird nichts vorgeschlagen; auch der direkte Aufruf von `termine/create/{post}` verweist
  dann auf den vorhandenen Termin. `TerminController::store()` legt einen Termin mit gleichem Namen,
  Beginn, Ende und gemeinsamer Gruppe nicht ein zweites Mal an (z. B. bei doppeltem Absenden).
- Tests: `tests/Unit/PostDateDetectorTest.php`, `tests/Feature/TerminVorschlagTest.php`.

### 3. Neue Standardansicht „Neue Mitteilung“

- `resources/views/nachrichten/create.blade.php` (neu), bisherige Ansicht als
  `create_classic.blade.php`.
- Wechsel dauerhaft je Nutzer über `PUT /einstellungen/beitragsansicht`
  (`UserPostEditorController`, gespeichert in `user_app_settings.settings.post_editor`).
- Felder erscheinen nur mit den passenden Rechten bzw. Einstellungen; „Text (E-Mail)“
  nur mit `manage rueckmeldungen`, weil `RueckmeldungenController::store()` es verlangt.
- Tests: `tests/Feature/PostEditorViewTest.php`.

## Offen (Schritt 2, siehe Mockup „Schritt 2 – Rückmeldung einrichten“)

- Text (E-Mail): Terminlisten-Felder in `createRueckmeldung.blade.php` sind Pflicht,
  obwohl keine Liste übergeben wird – das Formular lässt sich nicht absenden.
- Text (E-Mail): Standard-Empfänger ist eine fest eingetragene Schuladresse.
- Text (E-Mail): `pflicht` und `multiple` fehlen in `createRueckmeldungRequest::rules()`
  und werden von `validated()` verworfen.
- Weg „Ohne Rückmeldung zur Mitteilung“ mit Entscheidung über eine vorgemerkte dringende E-Mail.
- Einheitliches Ziel nach Schritt 2 (heute `/home`, `/` bzw. der Beitrag).
- Ohne Freigabe kann ein Nutzer `released=1` senden (`createNachrichtRequest` prüft das Recht nicht).
