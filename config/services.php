<?php

return [

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    /*
    |--------------------------------------------------------------------------
    | FreeScout Support-Ticketsystem
    |--------------------------------------------------------------------------
    | Credentials für die FreeScout REST-API.
    | FREESCOUT_URL        – Basis-URL der FreeScout-Instanz (ohne /api)
    | FREESCOUT_API_KEY    – API-Key aus FreeScout → Account → API-Keys
    | FREESCOUT_MAILBOX_ID – ID der Ziel-Mailbox in FreeScout
    */
    'freescout' => [
        'url'        => env('FREESCOUT_URL'),
        'api_key'    => env('FREESCOUT_API_KEY'),
        'mailbox_id' => (int) env('FREESCOUT_MAILBOX_ID', 0),

        /*
         | queue_sync  – true  → Job läuft synchron im selben Prozess (kein Worker nötig)
         |             – false → Job wird in die Queue gestellt (Worker muss laufen)
         | queue_name  – Name der Queue, die der Worker abarbeitet
         */
        'queue_sync' => env('FREESCOUT_QUEUE_SYNC', false),
        'queue_name' => env('FREESCOUT_QUEUE_NAME', 'freescout'),
    ],

    'keycloak' => [
        'client_id' => env('KEYCLOAK_CLIENT_ID'),
        'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
        'redirect' => env('KEYCLOAK_REDIRECT_URI'),
        'base_url' => env('KEYCLOAK_BASE_URL'),     // https://auth.dllp.schule
        'realms' => env('KEYCLOAK_REALM', 'master'), // ucs (note: config key is 'realms' plural!)
        'enabled' => env('KEYCLOAK_ENABLED', false),
        'button_text' => env('KEYCLOAK_BUTTON_TEXT', 'Login mit SSO'),
        'mail_domain' => env('KEYCLOAK_MAILDOMAIN', '*'),
        // Konten werden über die E-Mail-Adresse zugeordnet. Deshalb nur Adressen akzeptieren, die der
        // IdP als bestätigt meldet (Claim „email_verified“). Nur abschalten, wenn im Realm niemand
        // seine E-Mail-Adresse selbst ändern oder sich selbst registrieren kann.
        'require_verified_email' => env('KEYCLOAK_REQUIRE_VERIFIED_EMAIL', false),
    ],


    /*
     | Native Push für die Eltern-App – ohne kostenpflichtige Dienste:
     | APNs direkt (Schlüssel aus dem Apple-Entwicklerkonto), FCM HTTP v1 (Firebase Spark, kostenlos).
     | Ohne Konfiguration wird still nichts gesendet.
     */
    'apns' => [
        'key_id' => env('APNS_KEY_ID'),
        'team_id' => env('APNS_TEAM_ID'),
        'key_path' => env('APNS_KEY_PATH'),          // Pfad zur .p8-Datei
        'bundle_id' => env('APNS_BUNDLE_ID', 'de.elterninfoapp.eltern'),
        'production' => env('APNS_PRODUCTION', true),
    ],

    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),     // Pfad zur Service-Account-JSON
    ],

    /*
     | Eltern-App: Kennung für Deep Links (SSO, Magic Link) und Mindestversion.
     */
    'app' => [
        'scheme' => env('APP_SCHEME', 'elterninfo'),
        'min_version' => env('APP_MIN_VERSION', '0.1.0'),
        // Datenschutzerklärung der App (/app/datenschutz, Pflicht-URL im Play Store / App Store).
        // Mehrzeilig mit \n, z. B. "Ev. Schulzentrum …\nMusterstraße 1\n01445 Radebeul\ndatenschutz@…"
        'privacy_publisher' => env('APP_PRIVACY_PUBLISHER'),
        // Freigabeliste der App (signiert vom Herausgeber): wird täglich abgeholt und über
        // /v1/instance an die App weitergereicht. Leere Einträge in der .env gelten als „nicht gesetzt“
        // (Standardwert). @see App\Services\App\AppServerList
        'server_list_url' => env('APP_SERVER_LIST_URL') ?: 'https://verwaltung.elterninfo.schule/servers.json',
        // Öffentlicher Ed25519-Schlüssel des Herausgebers (base64url, nicht geheim) – für den Hinweis
        // an Admins und gegen gefälschte Listen. Gleicher Schlüssel wie in der App (serverListKey.ts).
        'server_list_public_key' => env('APP_SERVER_LIST_PUBLIC_KEY') ?: 'tuI4ul6ggakwRERgs6mRqYzMkV8MZjvvn1uoGnWJEb0',
        'privacy_contact' => env('APP_PRIVACY_CONTACT'),
    ],

    /*
     | Sprach-Chat (ElevenLabs Conversational AI) auf der Chat-Seite, nur mit MCP_ENABLED.
     | Der API-Key bleibt auf dem Server: POST /chat/voice-session holt damit eine signierte URL.
     | Ohne Key oder Agent-ID ist der Sprach-Chat aus. @see docs/mcp-server.md
     */
    'elevenlabs' => [
        'api_key' => env('ELEVENLABS_API_KEY'),
        'agent_id' => env('ELEVENLABS_AGENT_ID'),
        // z. B. EU-Residency-Host von ElevenLabs
        'base_url' => env('ELEVENLABS_API_BASE') ?: 'https://api.elevenlabs.io',
    ],

];
