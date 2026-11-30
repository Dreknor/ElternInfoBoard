<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePollRequest;
use App\Http\Requests\UpdatePollRequest;
use App\Model\Poll;
use App\Model\Post;
use App\Services\UrgentPostMailer;
use App\Support\PostDateDetector;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;

class PollController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return RedirectResponse
     */
    public function index()
    {
        return redirect()->back();
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return RedirectResponse
     */
    public function create()
    {
        return redirect()->back();
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return Application|RedirectResponse|Redirector
     */
    public function store(Post $post, StorePollRequest $request)
    {
        $poll = new Poll($request->validated());
        $poll->author_id = auth()->id();
        $poll->post_id = $post->id;
        $poll->save();

        $options = [];
        foreach ($request->options as $option) {
            if ($option != '') {
                $options[] = [
                    'option' => $option,
                    'poll_id' => $poll->id,
                ];
            }

        }
        $poll->options()->insert($options);

        $meldung = 'Umfrage erstellt.';
        $mailer = app(UrgentPostMailer::class);
        $sent = $mailer->sendIfDue($post);
        if ($sent !== null) {
            $meldung .= ' Die dringende E-Mail wurde an '.$sent.' Benutzer versendet.';
        } elseif ($mailer->isPending($post)) {
            $meldung .= ' '.$mailer->pendingMessage($post);
        }

        return PostDateDetector::suggestionRedirect($post, $meldung)
            ?? redirect(url('/'))->with([
                'type' => 'success',
                'Meldung' => $meldung,
            ]);
    }

    public function vote(Post $post, Request $request)
    {
        // Abstimmen nur für sichtbare Beiträge (vorher: jeder Beitrag per ID)
        abort_unless($request->user()->can('view', $post), 403);

        $poll = $post->poll;
        abort_if($poll === null, 404);

        $string = $poll->id.'_answers';
        $answers = array_values(array_unique(array_map('intval', (array) $request->input($string, []))));

        // Nur Optionen dieser Umfrage zulassen (vorher: beliebige option_id)
        $validOptions = $poll->options()->whereIn('id', $answers)->count();
        if ($answers === [] || $validOptions !== count($answers)) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Ungültige Auswahl.',
            ]);
        }

        if ($poll->votes->firstWhere('author_id', auth()->id()) != null) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Stimme wurde bereits abgegeben.',
            ]);
        }

        if (count($answers) > $poll->max_number) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => 'Zuviele Antworten ausgewählt.',
            ]);
        }

        $poll->votes()->insert([
            'poll_id' => $poll->id,
            'author_id' => auth()->id(),
        ]);

        $query = [];
        foreach ($answers as $answer) {
            $query[] = [
                'poll_id' => $poll->id,
                'option_id' => $answer,
            ];
        }

        $poll->answers()->insert($query);

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Stimme wurde abgegeben.',
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @return RedirectResponse
     */
    public function update(UpdatePollRequest $request, Poll $poll)
    {
        $poll->update($request->validated());

        $options = [];
        foreach ($request->options as $option) {
            if ($option != '') {
                $options[] = [
                    'option' => $option,
                    'poll_id' => $poll->id,
                ];
            }
        }

        if (count($options) > 1) {
            $poll->options()->delete();
            $poll->options()->insert($options);
        }

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Umfrage geändert',
        ]);
    }
}
