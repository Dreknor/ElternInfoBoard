# MCP-Server (Eltern, readonly)

Endpoint: `POST /api/v1/mcp` (Streamable HTTP, basiert auf `laravel/mcp`, Registrierung in `routes/ai.php`).

## Freischaltung

Der Server ist standardmäßig **aus** und antwortet dann mit 404. Freischaltung je Instanz in der `.env`
(`config/mcp_server.php`):

```dotenv
MCP_ENABLED=true
MCP_TOKEN_LIFETIME=60          # Minuten, 5–1440
MCP_DISABLED_TOOLS=            # z. B. list_krankmeldungen,list_krankmeldungen_history,get_messenger_messages
```

Mit `MCP_DISABLED_TOOLS` lassen sich einzelne Werkzeuge abschalten, etwa wenn Gesundheitsdaten (Krankmeldungen)
oder private Nachrichten nicht an einen Chatbot-Anbieter gehen sollen.

## Zugriff

- **Nur Bearer-Token.** Sitzungs-Cookies werden abgelehnt (401). Ohne Token → 401, bei erzwungenem Passwortwechsel → 403,
  deaktivierte Konten → 401.
- **Erlaubte Tokens:** App-Tokens (`*`), kurzlebige **MCP-Tokens** (`mcp`, `mcp:read`) und Integrations-Tokens mit
  dem Bereich **„MCP-Server (KI-Assistent, nur lesen)“** (`integration:mcp`). Andere Integrations-Tokens
  (Home Assistant u. ä.) sind ausgeschlossen (403, `mcp_scope`).
- **Integrations-Token für den MCP-Server:** Profil → Integrationen → „Neues Integrations-Token“, Bereich
  „MCP-Server“ anhaken (nur sichtbar bei `MCP_ENABLED`). Für einen festen Zugang, z. B. einen KI-Assistenten ohne
  Anmeldung im Browser. Laufzeit 90 Tage, 1 Jahr oder unbegrenzt, jederzeit löschbar. Das Token liest über den
  MCP-Server alles, was der Nutzer sieht, und an der übrigen API wie jedes Integrations-Token nur lesend; der Bereich
  gibt keine Schreibrechte. Liegt es bei einem Anbieter, ist es dort so lange gültig wie seine Laufzeit.
- **MCP-Token für einen Chatbot:** `POST /chat/mcp-token` (Web-Route, angemeldete Sitzung + CSRF-Token) liefert
  `{token, token_type: "Bearer", expires_at, mcp_url}`. Das Token
  - gilt nur für `POST /api/v1/mcp` – jede andere API-Route antwortet mit 403 `mcp_token_scope`
    (`App\Http\Middleware\RestrictMcpTokens`), auch `auth/web-link` und `token/refresh`;
  - läuft nach `MCP_TOKEN_LIFETIME` Minuten ab; je Nutzer bleiben höchstens fünf gültig, abgelaufene werden beim
    nächsten Abruf gelöscht;
  - kann nur aus einer Web-Sitzung erzeugt werden, nicht mit einem anderen Token.
- **Rate-Limit:** 60 MCP-Anfragen pro Minute und Nutzer (`throttle:mcp`); die internen Lese-Aufrufe zählen zusätzlich
  zum normalen API-Limit des Nutzers.

Beispiel im Snippet (läuft auf der eigenen Seite, z. B. `/chat`):

```js
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const res = await fetch('/chat/mcp-token', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' } });
const { token, mcp_url, expires_at } = await res.json();
// token + mcp_url an den Chatbot-Anbieter übergeben; vor expires_at neu abrufen.
```

## Nutzerkontext und Schreibschutz

- Jedes Werkzeug (`app/Mcp/ToolCatalog.php`) bildet genau eine GET-Route der App-API ab und wird über
  `App\Mcp\ReadOnlyApiGateway` intern als der angemeldete Nutzer ausgeführt – inklusive Route-Middleware, Berechtigungen,
  Module und Policies. Sichtbar ist nur, was der Nutzer auch in App/Web sieht.
- Das Gateway lässt nur GET-Routen unter `api/` zu; alle Werkzeuge sind mit `readOnlyHint` annotiert. Jeder interne Aufruf
  läuft in einer Datenbank-Transaktion, die immer zurückgerollt wird – schreibt eine GET-Route doch etwas, wird es verworfen.
- Messenger-Nachrichten (`get_messenger_messages`) werden gelesen, ohne die Unterhaltung als gelesen zu markieren
  (Request-Attribut `read_only`). Anhänge erscheinen mit Name, Typ und Größe; Dateiinhalte werden nicht ausgeliefert.
- **Neues Werkzeug:** Eintrag in `ToolCatalog::all()` (die Route muss GET-only sein; `McpServerTest` prüft das).

## Sprach-Chat (ElevenLabs)

Ein Sprachassistent von ElevenLabs (Conversational AI) kann auf der Chat-Seite (`/chat`) laufen und über diesen
MCP-Server die Daten des angemeldeten Nutzers lesen. Freischaltung in der `.env` (zusätzlich zu `MCP_ENABLED=true`):

```dotenv
ELEVENLABS_API_KEY=…           # bleibt auf dem Server
ELEVENLABS_AGENT_ID=…
#ELEVENLABS_API_BASE=https://api.elevenlabs.io   # z. B. EU-Residency-Host
MCP_TOKEN_LIFETIME=30          # Tokens für den Sprach-Chat höchstens 30 Minuten
```

- `POST /chat/voice-session` (Web-Route, angemeldete Sitzung + CSRF-Token, 10 Aufrufe/Minute) holt mit dem API-Key
  eine signierte Gesprächs-URL (`GET /v1/convai/conversation/get-signed-url`, 15 Minuten gültig) und erzeugt danach ein
  MCP-Token wie `POST /chat/mcp-token`. Antwort: `{signedUrl, token, expires_at}`.
- Ohne `MCP_ENABLED`, API-Key oder Agent-ID antwortet die Route mit 404. Liefert ElevenLabs keine URL, kommt 502
  („Der Sprach-Chat ist gerade nicht erreichbar.“) und es wird kein Token angelegt.
- Das Token wird beim Logout nicht widerrufen; es läuft nach `MCP_TOKEN_LIFETIME` Minuten ab.
- Im ElevenLabs-Agenten wird dieser MCP-Server (`https://<schule>/api/v1/mcp`) mit dem Header
  `Authorization: {{secret__elterninfo_auth}}` eingetragen. Der Server muss für ElevenLabs aus dem Internet erreichbar sein.

Snippet unter *Einstellungen → Eigene Skripte* mit „Auf der Chat-Seite verwenden“ (für die App zusätzlich
„Chat auch in der App anbieten“). Das Token bleibt nur im Arbeitsspeicher – nicht in `localStorage`, nicht im HTML:

```html
<button id="voice-chat" type="button">Sprachassistent starten</button>
<script type="module">
  import { Conversation } from 'https://cdn.jsdelivr.net/npm/@elevenlabs/client/+esm';

  const button = document.getElementById('voice-chat');
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  let conversation = null;

  button.addEventListener('click', async () => {
    if (conversation) {
      await conversation.endSession();
      conversation = null;
      button.textContent = 'Sprachassistent starten';
      return;
    }
    await navigator.mediaDevices.getUserMedia({ audio: true });
    const res = await fetch('/chat/voice-session', {
      method: 'POST',
      headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
    });
    if (!res.ok) { button.textContent = 'Sprach-Chat nicht erreichbar'; return; }
    const { signedUrl, token } = await res.json();
    conversation = await Conversation.startSession({
      signedUrl,
      dynamicVariables: { secret__elterninfo_auth: 'Bearer ' + token },
      onDisconnect: () => { conversation = null; button.textContent = 'Sprachassistent starten'; },
    });
    button.textContent = 'Gespräch beenden';
  });
</script>
```

**Textchat:** Mit `textOnly: true` in `startSession` läuft dasselbe Gespräch nur mit Text (kein Mikrofon, keine
Tonausgabe), Nachrichten über `conversation.sendUserMessage(text)`. Dafür muss im ElevenLabs-Agenten unter
*Security → Overrides* „Text only“ erlaubt sein. Das vollständige Snippet mit Sprach- und Textchat, Zustimmungshinweis
und Theme-Farben ist größer als 20000 Zeichen: `CUSTOM_SCRIPTS_MAX_LENGTH=40000` in der `.env` setzen.

In der App öffnet sich `/chat` im In-App-Browser (Safari View Controller / Chrome Custom Tabs); ob das Mikrofon dort
freigegeben wird, auf echten Geräten prüfen.

## Hinweise für den Chatbot-Betrieb

- Ein Snippet, das in die Weboberfläche eingebunden ist, läuft mit allen Rechten der Sitzung des Nutzers
  (gleicher Ursprung). Die Beschränkung auf „nur lesen“ gilt für den MCP-Weg, nicht für fremdes JavaScript im Layout.
  Bevorzugt den Chatbot nur auf `/chat` laden bzw. als `<iframe>` von der Domain des Anbieters einbinden und nur das
  MCP-Token übergeben.
- Inhalte anderer Nutzer (Beiträge, Kommentare, Nachrichten) erreichen das Sprachmodell. Der Chatbot sollte keine
  weiteren Werkzeuge mit Außenwirkung haben und keine Bilder/Links aus Werkzeug-Antworten automatisch laden
  (Schutz vor Prompt-Injection und Datenabfluss).
- Beim Sprach-Chat erhält ElevenLabs zusätzlich Audio und das MCP-Token (bis zu dessen Ablauf nutzbar).
- Die abgefragten Daten (bei Krankmeldungen Gesundheitsdaten nach Art. 9 DSGVO) gehen an den Chatbot-Anbieter –
  Auftragsverarbeitung klären oder Werkzeuge per `MCP_DISABLED_TOOLS` abschalten.
