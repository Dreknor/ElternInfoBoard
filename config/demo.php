<?php

/*
 | Demo-Server (H-5): nächtliches Zurücksetzen per `demo:setup`, damit die App-Store-Prüfung
 | immer funktionierende Demo-Konten vorfindet.
 |
 | ACHTUNG: `demo:setup --existing=neu` leert die GESAMTE Datenbank (migrate:fresh --seed).
 | Nur auf einem reinen Demo-Server einschalten – auf Schulservern bleibt es aus (Standard).
 */
return [
    'nightly_reset' => (bool) env('DEMO_NIGHTLY_RESET', false),
    // Uhrzeit des Zurücksetzens (Serverzeit)
    'reset_at' => env('DEMO_RESET_AT', '03:30'),
    // Admin-Konto, das nach dem Zurücksetzen angelegt wird (Pflicht, sonst kein Zurücksetzen)
    'admin_name' => env('DEMO_ADMIN_NAME', 'Administrator'),
    'admin_email' => env('DEMO_ADMIN_EMAIL'),
    'admin_password' => env('DEMO_ADMIN_PASSWORD'),
    // Domain der Demo-Konten (Passwort ändern/Konto löschen gesperrt, solange nightly_reset aktiv ist)
    'account_domain' => 'ev-schulzentrum-demo.de',
];
