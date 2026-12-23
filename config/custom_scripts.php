<?php

/*
|--------------------------------------------------------------------------
| Eigene Skripte (z. B. Chatbot-Widget) pro Instanz
|--------------------------------------------------------------------------
|
| Erlaubt es, auf einer einzelnen Instanz eigene HTML/JavaScript-Snippets
| (z. B. Chatbot eines Drittanbieters) in die Weboberfläche einzubinden –
| beliebig viele, jeweils begrenzbar auf Seiten (Pfadmuster), Kontoarten
| (Gäste, angemeldete Konten, Schülerkonten) und Rollen.
|
| Standardmäßig ausgeschaltet: Ohne Freischaltung erscheint weder die
| Einstellungsseite noch wird etwas ausgegeben oder aus der Datenbank gelesen.
| Freischaltung in der .env der Instanz:
|
|   CUSTOM_SCRIPTS_ENABLED=true
|
| Danach können Nutzer mit der Berechtigung "edit settings" die Skripte unter
| Einstellungen → Eigene Skripte pflegen. Auf false setzen schaltet die
| Ausgabe sofort ab (Notaus), die gespeicherten Skripte bleiben erhalten.
|
*/

return [

    'enabled' => (bool) env('CUSTOM_SCRIPTS_ENABLED', false),

    /**
     * Maximale Länge eines Snippets in Zeichen (je Skript), per CUSTOM_SCRIPTS_MAX_LENGTH anpassbar
     * (1000–60000). Unabhängig davon höchstens 65535 Bytes (Datenbankspalte TEXT).
     * Aufgabe B-114 (Commit c475682f nennt versehentlich B-113, das ist „Kommentare melden“).
     */
    'max_length' => max(1000, min(60000, (int) env('CUSTOM_SCRIPTS_MAX_LENGTH', 20000))),

];
