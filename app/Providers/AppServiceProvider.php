<?php

namespace App\Providers;

use App\Model\PersonalAccessToken;
use App\Services\IntegrationTokens;
use App\Settings\GeneralSetting;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use App\Model\Conversation;
use App\Model\Liste;
use App\Policies\ConversationPolicy;
use App\Policies\TerminListenPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // exists:/unique:users,… ignorieren Schülerkonten (S-04)
        $this->app->extend('validation.presence', fn ($verifier, $app) => new \App\Validation\StudentAwarePresenceVerifier($app['db']));

        // Eigene Skripte einmal pro Request laden (Kopf und Ende der Seite teilen sich die Abfrage)
        $this->app->scoped(\App\Services\CustomScripts\CustomScriptRenderer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(GeneralSetting $settings): void
    {
        // PCRE JIT deaktivieren – verhindert "Allocation of JIT memory failed"-Fehler
        // in Umgebungen, in denen PHP keine ausführbaren Speicherbereiche allokieren darf.
        ini_set('pcre.jit', '0');

        // Gemerkte Spalte „account_type“ vergessen, sobald migriert wird (migrate:fresh im selben Prozess)
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Database\Events\MigrationStarted::class,
            fn () => \App\Model\Scopes\ExcludeStudentAccounts::forgetColumn()
        );

        // Sicherheitsprotokoll: Anmelde- und Kontoereignisse (nur Datensicherheit, keine Seitenaufrufe)
        \Illuminate\Support\Facades\Event::subscribe(\App\Services\Security\AuthEventSubscriber::class);

        // Keine ausführbaren bzw. im Browser aktiven Dateien in der (öffentlich gespeicherten) Medienbibliothek
        \Spatie\MediaLibrary\MediaCollections\Models\Media::creating(fn ($media) => \App\Support\UploadGuard::assertAllowed($media));

        // Eigene Skripte: begrenztes Skript ohne verbliebene Rolle deaktivieren
        config('permission.models.role', \Spatie\Permission\Models\Role::class)::deleting(
            fn ($role) => app(\App\Services\CustomScripts\DisableScriptsOnRoleDeletion::class)->handle($role)
        );

        // Editor-HTML bereinigt ausgeben: @safeHtml($post->news) statt {!! $post->news !!}
        \Illuminate\Support\Facades\Blade::directive('safeHtml', fn (string $expression) => "<?php echo \\App\\Support\\SafeHtml::clean({$expression}); ?>");

        // Schülerkonten haben keine Rechte: jede Berechtigung und jede Policy sagt „nein“
        // (docs/konzept-schuelerkonten.md §5.2). Was Schüler dürfen, regeln allein die `student.*`-Routen.
        Gate::before(function ($user, string $ability) {
            if ($user instanceof \App\Model\User && $user->isStudent()) {
                return false;
            }

            return null;
        });

        // Anmeldung stellt auch Sitzungen von Schülerkonten wieder her (globaler Scope auf User).
        \Illuminate\Support\Facades\Auth::provider('eloquent-students', fn ($app, array $config) => new \App\Auth\StudentAwareUserProvider($app['hash'], $config['model']));

        // Policy-Registrierung
        Gate::policy(Liste::class, TerminListenPolicy::class);
        Gate::policy(Conversation::class, ConversationPolicy::class);
        Gate::policy(\App\Model\Post::class, \App\Policies\PostPolicy::class);

        // Use custom PersonalAccessToken model with explicit MySQL connection
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Integrations-Tokens laufen nach eigener Laufzeit ab (auch unbegrenzt), nicht nach `sanctum.expiration`.
        // Deaktivierte Konten verlieren den Zugriff über alle Tokens (App, Integration, MCP) – wie im Web.
        Sanctum::authenticateAccessTokensUsing(function ($token, bool $isValid) {
            if ($token->tokenable?->is_active === false) {
                return false;
            }

            // Schülerkonten: nur Tokens mit der Fähigkeit `student`, nur bei aktivem Modul (§8, S-12)
            if ($token->tokenable instanceof \App\Model\User && $token->tokenable->isStudent()) {
                return $isValid && \App\Support\StudentAccounts::enabled() && $token->can(\App\Support\StudentAccounts::TOKEN_ABILITY);
            }

            if (! IntegrationTokens::isIntegration($token)) {
                return $isValid;
            }

            return $token->tokenable !== null && (! $token->expires_at || $token->expires_at->isFuture());
        });

        Paginator::useTailwind();

        View::share('settings', $settings);

        Schema::defaultStringLength(191);

        // Set Laravel locale
        app()->setLocale('de');

        setlocale(LC_TIME, 'de_DE');
        Carbon::setLocale('de_DE');

        // ModelEventObserver

        /**
         * Paginate a standard Laravel Collection.
         *
         * @param  int  $perPage
         * @param  int  $total
         * @param  int  $page
         * @param  string  $pageName
         * @return array
         */
        Collection::macro('paginate', function ($perPage, $total = null, $page = null, $pageName = 'page') {
            $page = $page ?: LengthAwarePaginator::resolveCurrentPage($pageName);

            return new LengthAwarePaginator(
                $this->forPage($page, $perPage),
                $total ?: $this->count(),
                $perPage,
                $page,
                [
                    'path' => LengthAwarePaginator::resolveCurrentPath(),
                    'pageName' => $pageName,
                ]
            );
        });

        /**
         * @param  array|string  $attributes
         * @param  string  $searchTerm
         * @return Builder $query
         */
        Builder::macro('whereLike', function ($attributes, string $searchTerm) {
            $this->where(function (Builder $query) use ($attributes, $searchTerm) {
                foreach (Arr::wrap($attributes) as $attribute) {
                    $query->when(
                        Str::contains($attribute, '.'),
                        function (Builder $query) use ($attribute, $searchTerm) {
                            [$relationName, $relationAttribute] = explode('.', $attribute);

                            $query->orWhereHas($relationName, function (Builder $query) use ($relationAttribute, $searchTerm) {
                                $query->where($relationAttribute, 'LIKE', "%{$searchTerm}%");
                            });
                        },
                        function (Builder $query) use ($attribute, $searchTerm) {
                            $query->orWhere($attribute, 'LIKE', "%{$searchTerm}%");
                        }
                    );
                }
            });

            return $this;
        });

        /**
         * @param  array|string  $attributes
         * @param  string  $searchTerm
         * @return Builder $query
         */
        Builder::macro('orWhereLike', function ($attributes, string $searchTerm) {
            $this->orWhere(function (Builder $query) use ($attributes, $searchTerm) {
                foreach (Arr::wrap($attributes) as $attribute) {
                    $query->when(
                        Str::contains($attribute, '.'),
                        function (Builder $query) use ($attribute, $searchTerm) {
                            [$relationName, $relationAttribute] = explode('.', $attribute);

                            $query->orWhereHas($relationName, function (Builder $query) use ($relationAttribute, $searchTerm) {
                                $query->where($relationAttribute, 'LIKE', "%{$searchTerm}%");
                            });
                        },
                        function (Builder $query) use ($attribute, $searchTerm) {
                            $query->orWhere($attribute, 'LIKE', "%{$searchTerm}%");
                        }
                    );
                }
            });

            return $this;
        });

        Collection::macro('sortByDate', function ($column = 'created_at', $order = SORT_DESC) {
            /* @var $this Collection */
            return $this->sortBy(fn ($datum) => strtotime($datum->$column), SORT_REGULAR, $order == SORT_DESC);
        });

        if (! Collection::hasMacro('sortByMulti')) {
            /**
             * An extension of the {@see Collection::sortBy()} method that allows for sorting against as many different
             * keys. Uses a combination of {@see Collection::sortBy()} and {@see Collection::groupBy()} to achieve this.
             *
             * @param  array  $keys  An associative array that uses the key to sort by (which accepts dot separated values,
             *                       as {@see Collection::sortBy()} would) and the value is the order (either ASC or DESC)
             */
            Collection::macro('sortByMulti', function (array $keys) {
                $currentIndex = 0;
                $keys = array_map(function ($key, $sort) {
                    return ['key' => $key, 'sort' => $sort];
                }, array_keys($keys), $keys);

                $sortBy = function (Collection $collection) use (&$currentIndex, $keys, &$sortBy) {
                    if ($currentIndex >= count($keys)) {
                        return $collection;
                    }

                    $key = $keys[$currentIndex]['key'];
                    $sort = $keys[$currentIndex]['sort'];
                    $sortFunc = $sort === 'DESC' ? 'sortByDesc' : 'sortBy';
                    $currentIndex++;

                    return $collection->$sortFunc($key)->groupBy($key)->map($sortBy)->ungroup();
                };

                return $sortBy($this);
            });
        }

        $this->bootRoute();
    }

    public function bootRoute()
    {
        // Scribe setzt das Kennzeichen nur für seine Beispielaufrufe (config/scribe*.php),
        // sonst bestünde die API-Doku aus „429 Too Many Attempts“.
        RateLimiter::for('api', function (Request $request) {
            return config('app.generating_api_docs')
                ? Limit::none()
                : Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('global', function (Request $request) {
            return config('app.generating_api_docs')
                ? Limit::none()
                : Limit::perMinute(80)->by($request->user()?->id ?: $request->ip());
        });

        // MCP-Server (Chatbot): eigenes Kontingent je Nutzer, damit ein Bot nicht unbegrenzt abfragt.
        RateLimiter::for('mcp', function (Request $request) {
            // 120/min: Ein Client, der einmal alle Werkzeuge aufruft (gut 30 plus tools/list), soll nicht ins Limit laufen.
            return Limit::perMinute(120)->by('mcp:'.($request->user()?->id ?: $request->ip()));
        });

        // Dediziertes, strenges Rate-Limit für externe API-Key-Endpunkte (Vertretungsplan, Stundenplan).
        // Verhindert Brute-Force-Angriffe auf den API-Key.
        RateLimiter::for('external-api', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Rate-Limit für Login-Endpunkt (Magic-Link-Anfragen + Passwort-Login).
        // Verhindert E-Mail-Bombing und Brute-Force auf Passwörter.
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        // Schülerkonten (Benutzername, Code): je Benutzername streng, je IP großzügig, damit eine
        // ganze Klasse hinter einer Schul-IP sich gleichzeitig anmelden kann (docs/konzept-schuelerkonten.md §6.2).
        RateLimiter::for('login-student', function (Request $request) {
            $name = mb_strtolower(trim((string) $request->input('username')));

            return [
                Limit::perMinute(5)->by('student-login:'.$name.'|'.$request->ip()),
                Limit::perMinute(150)->by('student-login-ip:'.$request->ip()),
            ];
        });

        // Rate-Limit für UCS OIDC-JIT-Callback (schützt vor Kellvin-API-Überlast).
        RateLimiter::for('ucs-jit', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        Route::model('event', \App\Model\ElternratEvent::class);
        Route::model('task', \App\Model\ElternratTask::class);

    }
}
