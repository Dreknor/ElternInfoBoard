<?php

namespace App\Mcp\Tools;

use App\Mcp\ReadOnlyApiGateway;
use App\Services\Security\SecurityLog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Lesendes Werkzeug, das genau eine GET-Route der App-API abbildet.
 *
 * `$path` enthält Platzhalter für Pfadparameter (`{post}`); alle weiteren Parameter gehen als Query-String
 * an die Route. Parameter: name => [type (string|integer|boolean), description, in (path|query), required,
 * enum, min, max, pattern].
 */
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ApiEndpointTool extends Tool
{
    private const MAX_CHARS = 100000;

    /** @param  array<string, array<string, mixed>>  $params */
    public function __construct(
        string $name,
        string $description,
        private readonly string $path,
        private readonly array $params = [],
    ) {
        $this->name = $name;
        $this->description = $description;
        $this->title = $name;
    }

    public function schema(JsonSchema $schema): array
    {
        $properties = [];

        foreach ($this->params as $name => $spec) {
            $type = match ($spec['type']) {
                'integer' => $schema->integer(),
                'boolean' => $schema->boolean(),
                default => $schema->string(),
            };
            $type = $type->description($spec['description']);
            if (isset($spec['enum'])) {
                $type = $type->enum($spec['enum']);
            }
            if (isset($spec['min'])) {
                $type = $type->min($spec['min']);
            }
            if (isset($spec['max'])) {
                $type = $type->max($spec['max']);
            }
            $properties[$name] = $this->isRequired($spec) ? $type->required() : $type;
        }

        return $properties;
    }

    /**
     * Einheitliche Hülle aller Antworten: `data` enthält die Nutzdaten, daneben stehen ggf. `meta`
     * (Pagination), `settings` o. Ä. – unabhängig vom Aufbau der zugrunde liegenden API-Route.
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'data' => $schema->union(['object', 'array'])
                ->description('Nutzdaten der Antwort (Objekt oder Liste).')
                ->required(),
        ];
    }

    public function handle(Request $request, ReadOnlyApiGateway $gateway): Response|ResponseFactory
    {
        $user = $request->user('sanctum') ?? $request->user();
        if (! $user) {
            return Response::error('Fehler 401: Nicht angemeldet.');
        }

        $arguments = $request->all();
        if ($unknown = array_diff(array_keys($arguments), array_keys($this->params))) {
            return Response::error('Fehler 422: Unbekannte Parameter: '.implode(', ', $unknown));
        }

        $validator = Validator::make($arguments, $this->rules());
        if ($validator->fails()) {
            return Response::error('Fehler 422: '.$validator->errors()->first());
        }

        $uri = $this->path;
        $query = [];
        foreach ($this->params as $name => $spec) {
            if (! array_key_exists($name, $arguments) || $arguments[$name] === null) {
                continue;
            }
            $value = $spec['type'] === 'boolean' ? ((bool) $arguments[$name] ? '1' : '0') : (string) $arguments[$name];
            if (($spec['in'] ?? 'query') === 'path') {
                $uri = str_replace('{'.$name.'}', rawurlencode($value), $uri);
            } else {
                $query[$name] = $value;
            }
        }

        // Protokoll NACH dem Gateway: dieses rollt seine Transaktion zurück und würde einen früheren Eintrag verwerfen.
        // Kontext nur Werkzeugname, Statuscode und Token-Kennung – keine Parameterwerte, keine Antwortinhalte.
        // (Schlüssel „token“ filtert das Protokoll aus, daher „pat_id“ = ID des persönlichen Zugriffstokens.)
        $patId = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken()?->id : null;

        try {
            $result = $gateway->get($user, $uri, $query);
        } catch (\Throwable $e) {
            SecurityLog::record('mcp.tool_call', $user->id, ['tool' => $this->name, 'status' => 0, 'pat_id' => $patId]);

            throw $e;
        }

        SecurityLog::record('mcp.tool_call', $user->id, ['tool' => $this->name, 'status' => $result['status'], 'pat_id' => $patId]);

        if ($result['status'] >= 400) {
            $message = json_decode($result['body'], true)['message'] ?? 'Die Anfrage konnte nicht ausgeführt werden.';

            return Response::error("Fehler {$result['status']}: {$message}");
        }

        $decoded = json_decode($result['body'], true);
        if (! is_array($decoded)) {
            return $this->text($result['body']);
        }

        $normalized = self::normalize($decoded);
        $json = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Zu große Antworten nur gekürzt als Text – gekürztes JSON wäre kein gültiger structuredContent.
        return mb_strlen((string) $json) > self::MAX_CHARS ? $this->text((string) $json) : Response::structured($normalized);
    }

    /**
     * Bringt die unterschiedlichen Antwortformen der API (`{success, data}`, `{data}`, `{losung}`,
     * Felder direkt auf oberster Ebene, reine Listen) auf `{data, …}`.
     *
     * @param  array<mixed>  $body
     * @return array<string, mixed>
     */
    public static function normalize(array $body): array
    {
        if (array_is_list($body) || ! array_key_exists('data', $body)) {
            return ['data' => $body];
        }

        unset($body['success']);
        $body['data'] ??= [];
        if (! is_array($body['data'])) {
            $body['data'] = ['value' => $body['data']];
        }

        return $body;
    }

    private function text(string $body): Response
    {
        if (mb_strlen($body) > self::MAX_CHARS) {
            $body = mb_substr($body, 0, self::MAX_CHARS)."\n[Antwort gekürzt – bitte mit Filtern oder Pagination eingrenzen.]";
        }

        return Response::text($body);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        $rules = [];

        foreach ($this->params as $name => $spec) {
            $rule = [$this->isRequired($spec) ? 'required' : 'nullable'];
            $rule[] = $spec['type'] === 'string' ? 'string' : $spec['type'];
            $rule[] = $spec['type'] === 'string' ? 'max:200' : null;
            if (isset($spec['min'])) {
                $rule[] = 'min:'.$spec['min'];
            }
            if (isset($spec['max']) && $spec['type'] === 'integer') {
                $rule[] = 'max:'.$spec['max'];
            }
            if (isset($spec['enum'])) {
                $rule[] = Rule::in($spec['enum']);
            }
            if (isset($spec['pattern'])) {
                $rule[] = 'regex:'.$spec['pattern'];
            }
            $rules[$name] = array_values(array_filter($rule));
        }

        return $rules;
    }

    /** @param  array<string, mixed>  $spec */
    private function isRequired(array $spec): bool
    {
        return ($spec['in'] ?? 'query') === 'path' || ! empty($spec['required']);
    }
}
