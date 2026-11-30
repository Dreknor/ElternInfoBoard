# Vormerkungen: Beitragserstellung

Offene Korrekturen, die bei der Überarbeitung des Formulars „Neue Mitteilung“
(`resources/views/nachrichten/create.blade.php`) aufgefallen sind. Sie betreffen
das Verhalten der App, nicht nur die Oberfläche, und sind deshalb hier vorgemerkt.

## 1. Dringende Nachricht: Mailversand unabhängig von Freigabe und Schritt 2

**Ist-Verhalten** (`app/Http/Controllers/NachrichtenController.php`, `store()`):

- Nach Passwortprüfung ruft `store()` direkt nach dem Speichern
  `sendMailToRecipients()` auf (Z. 408). Die Mail geht sofort raus.
- `update()` hat denselben Weg (ca. Z. 600–621): Auch beim Bearbeiten geht die
  dringende Mail unabhängig von `released` raus. Dort wird die Statusmail zudem
  synchron mit `send()` statt `queue()` verschickt, und bei falschem Passwort
  fehlt `withInput()`, sodass Änderungen verloren gehen.
- Bei „nur Schüler“ läuft die Passwortprüfung trotzdem, `sendMailToRecipients()`
  liefert `[]`, und die Meldung lautet „Es wurden 0 Benutzer per Mail benachrichtigt.“
- `released` wird dabei nicht beachtet. Ein Beitrag, der noch auf die Freigabe
  durch die Leitung wartet oder „später veröffentlicht“ werden soll, wird trotzdem
  per Mail angekündigt. Eltern finden ihn im Board dann noch nicht.
- Ist eine Rückmeldung gewählt, die in Schritt 2 eingerichtet wird (Abfrage,
  Text/E-Mail, Terminliste, Umfrage), geht die Mail raus, bevor die Rückmeldung
  existiert.
- Es wird nur eine E-Mail versendet, kein Push (`sendMailToRecipients()`,
  ca. Z. 1145).

**Vorgeschlagene Korrektur:**

- Mailversand erst auslösen, wenn der Beitrag freigegeben ist
  (bei `released = 0` beim Freigeben in `release()` nachholen).
- Bei Rückmeldungen mit Schritt 2 den Versand erst nach Abschluss von Schritt 2
  auslösen (z. B. über ein Flag `urgent_pending` am Post).
- Beide Wege (`store()` und `update()`) gemeinsam korrigieren, z. B. über eine
  gemeinsame Methode; in `update()` `queue()` und `withInput()` ergänzen.
- Dringend bei „nur Schüler“ serverseitig ablehnen bzw. das Feld nicht anbieten.
- Prüfen, ob dringende Nachrichten zusätzlich per Push gehen sollen.
- Bis zur Korrektur weist das Formular auf beide Fälle hin (siehe Mockup).

## 2. Terminvorschlag aus Datum im Text greift praktisch nie

**Ist-Verhalten** (`NachrichtenController::store()`, `default`-Zweig, Z. 497):

```php
$pattern = '/^(0?[1-9]|[12]\d|3[01]).(0?[1-9]|1[0-2]).([12]\d{3})$/';
if (preg_match($pattern, $post->header) or preg_match($pattern, $post->news)) { … }
```

- Das Muster ist mit `^…$` verankert. Es trifft nur, wenn Überschrift oder Text
  **ausschließlich** aus einem Datum bestehen.
- `news` kommt aus TinyMCE als HTML (`<p>…</p>`) und trifft damit nie.
- Die Punkte sind nicht maskiert (`.` statt `\.`).
- Der Vorschlag erscheint nur ohne Rückmeldung.

**Vorgeschlagene Korrektur:**

- Datum im Fließtext suchen (ohne Anker, mit `\.`), `news` vorher mit
  `strip_tags()` bereinigen.
- Gefundenes Datum an `termine/create/{post}` übergeben und vorbelegen.
- Prüfen, ob der Vorschlag auch nach Schritt 2 (mit Rückmeldung) angeboten werden soll.
- Feature-Test ergänzen (Überschrift „Theaterbesuch am 18.12.2026“ → Weiterleitung).
