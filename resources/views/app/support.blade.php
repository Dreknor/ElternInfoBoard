<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hilfe und Kontakt – ElternInfo-App</title>
    <style>
        body { font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; background: #f3f4f6; color: #111827;
               margin: 0; padding: 16px; line-height: 1.6; }
        main { background: #fff; border-radius: 12px; padding: 32px 24px; max-width: 760px; margin: 0 auto;
               box-shadow: 0 2px 8px rgba(0,0,0,.06); }
        h1 { font-size: 24px; margin: 0 0 4px; }
        h2 { font-size: 18px; margin: 28px 0 8px; }
        p, li { color: #374151; }
        a { color: #1d4ed8; }
        .muted { color: #6b7280; font-size: 14px; }
        address { font-style: normal; white-space: pre-line; background: #f9fafb; border-radius: 8px; padding: 12px 16px; }
        .todo { color: #b45309; }
    </style>
</head>
<body>
<main>
    <h1>Hilfe zur ElternInfo-App</h1>
    <p class="muted">Die ElternInfo-App ist die App für Eltern zum ElternInfoBoard Ihrer Schule.</p>

    <h2>Wie verbinde ich die App mit meiner Schule?</h2>
    <p>Sie haben zwei Möglichkeiten:</p>
    <ul>
        <li><strong>QR-Code:</strong> Melden Sie sich im Browser am ElternInfoBoard Ihrer Schule an und öffnen Sie
            „Einstellungen“. Unter „ElternInfo-App einrichten“ wählen Sie „QR-Code anzeigen“. Tippen Sie in der App auf
            „QR-Code scannen“ – die App verbindet sich mit der Schule und meldet Sie direkt an.</li>
        <li><strong>Adresse eingeben:</strong> Geben Sie in der App die Adresse des ElternInfoBoards Ihrer Schule ein
            (die Adresse, die Sie auch im Browser verwenden) und melden Sie sich mit Ihren Zugangsdaten an.</li>
    </ul>

    <h2>Passwort vergessen?</h2>
    <p>Öffnen Sie das ElternInfoBoard Ihrer Schule im Browser und wählen Sie bei der Anmeldung „Passwort vergessen?“.
        Sie erhalten dann eine E-Mail mit einem Link zum Zurücksetzen. Die Seite finden Sie unter
        <em>Adresse Ihrer Schule</em>/password/reset @if(Route::has('password.request')) – für diesen Server:
        <a href="{{ route('password.request') }}">Passwort zurücksetzen</a>@endif.</p>

    <h2>Zugangsdaten und Konto</h2>
    <p>Ihr Konto und Ihre Zugangsdaten erhalten Sie von Ihrer Schule. In der App werden keine Konten angelegt.
        Auch das Löschen Ihres Kontos beantragen Sie bei Ihrer Schule – wie das geht, steht in der
        <a href="{{ route('app.privacy') }}#loeschen">Datenschutzerklärung</a>.</p>

    <h2>Missbrauch im Chat melden oder Personen blockieren</h2>
    <p>Tippen Sie im Chat auf eine Nachricht, um sie zu melden. Die Meldung geht an die Verantwortlichen Ihrer Schule,
        die die Nachricht prüfen. Dort können Sie die Person auch blockieren: Ihre Nachrichten werden Ihnen dann nicht mehr
        angezeigt und Sie können sich gegenseitig keine Direktnachrichten mehr schreiben. Die Blockierung können Sie jederzeit aufheben.</p>

    <h2>Beiträge und Kommentare melden</h2>
    <p>Ist ein Beitrag anstößig oder falsch, öffnen Sie ihn in der App und wählen oben rechts im Menü „Beitrag melden“.
        Bei einem Kommentar tippen Sie auf die Fahne daneben. Die Meldung geht an die Verantwortlichen Ihrer Schule;
        sie prüfen den Inhalt und löschen ihn bei Bedarf.</p>

    <h2>Datenschutz</h2>
    <p>Wie die App mit Ihren Daten umgeht, lesen Sie in der <a href="{{ route('app.privacy') }}">Datenschutzerklärung der ElternInfo-App</a>.</p>

    <h2>Herausgeber</h2>
    @if($publisher)
        <address>{{ $publisher }}</address>
    @else
        <p class="todo">Angaben zum Herausgeber folgen.</p>
    @endif

    <h2>Kontakt</h2>
    <p>Bei Fragen zu Inhalten, Ihrem Konto oder Ihren Kindern wenden Sie sich bitte an Ihre Schule.</p>
    @if($contact)
        <p>Bei Fragen zur App selbst:</p>
        <address>{{ $contact }}</address>
    @endif
</main>
</body>
</html>
