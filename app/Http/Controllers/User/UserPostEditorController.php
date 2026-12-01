<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Support\PostEditorPreference;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Wechsel zwischen neuer und klassischer Ansicht für „Neue Mitteilung“.
 */
class UserPostEditorController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'post_editor' => ['required', 'string', Rule::in([PostEditorPreference::NEW, PostEditorPreference::CLASSIC])],
        ]);

        PostEditorPreference::set($request->user(), $request->input('post_editor'));

        return redirect(url('posts/create'))->with([
            'type' => 'success',
            'Meldung' => $request->input('post_editor') === PostEditorPreference::CLASSIC
                ? 'Sie nutzen jetzt die klassische Ansicht. Zurück zur neuen Ansicht geht es oben auf dieser Seite.'
                : 'Sie nutzen jetzt die neue Ansicht.',
        ]);
    }
}
