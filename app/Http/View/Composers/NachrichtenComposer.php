<?php

namespace App\Http\View\Composers;

use App\Model\Post;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class NachrichtenComposer
{
    public function compose($view): void
    {
        if (!auth()->check()) {
            $view->with([
                'nachrichten' => collect([]),
                'user' => null,
            ]);
            return;
        }

        $expire = 30;

        $cacheKey = 'posts_'.auth()->id().'_v'.Post::cacheVersion();

        $nachrichten = Cache::remember($cacheKey, $expire, function () {
            $user = auth()->user();

            if (! $user->can('view all')) {
                $Nachrichten = $user->visiblePosts()
                    ->where('archiv_ab', '>', now())
                    ->where('external', 0)
                    ->orderByDesc('sticky')
                    ->orderByDesc('updated_at')
                    ->whereDate('archiv_ab', '>', $user->created_at)
                    ->with('media', 'autor', 'groups')
                    ->withCount('users')->get();

                if ($user->can('create posts')) {
                    $eigenePosts = Post::query()
                        ->where('author', $user->id)
                        ->whereDate('archiv_ab', '>', Carbon::now()->startOfDay())
                        ->where('external', 0)
                        ->get();
                    $Nachrichten = $Nachrichten->concat($eigenePosts);
                }
            } else {

                $Nachrichten = Post::withoutForeignConfidential($user)
                    ->releasedFor($user)
                    ->whereDate('archiv_ab', '>', Carbon::now()->startOfDay())
                    ->where('external', 0)
                    ->orderByDesc('sticky')
                    ->orderByDesc('updated_at')
                    ->with('media', 'autor', 'groups', 'rueckmeldung')
                    ->withCount('users')
                    ->get();

            }

            // Beiträge „nur für Schüler“ sehen nur Autor und Berechtigte, mit Hinweis im Beitrag
            if (\App\Support\StudentAccounts::enabled()) {
                $Nachrichten = $Nachrichten->concat(Post::query()
                    ->studentOnlyManagedBy($user)
                    ->whereDate('archiv_ab', '>', Carbon::now()->startOfDay())
                    ->where('external', 0)
                    ->with('media', 'autor', 'groups')
                    ->get());
            }

            $Nachrichten = $Nachrichten->unique('id');
            $Nachrichten = $Nachrichten->load('userRueckmeldung');
            $Nachrichten = $Nachrichten->load('reactions');
            $Nachrichten = $Nachrichten->load('poll', 'poll.options', 'poll.votes', 'poll.answers');

            return $Nachrichten;
        });
        $view->with([
            'nachrichten' => $nachrichten,
            'user' => auth()->user(),
        ]);
    }
}
