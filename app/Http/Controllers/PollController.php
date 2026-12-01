<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePollRequest;
use App\Http\Requests\UpdatePollRequest;
use App\Model\Poll;
use App\Model\Post;
use App\Services\PollService;
use App\Support\PostDateDetector;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
    public function store(Post $post, StorePollRequest $request, PollService $polls)
    {
        $poll = new Poll([
            'poll_name' => $request->input('poll_name'),
            'description' => $request->input('description'),
            'ends' => $request->input('ends'),
            'anonymous' => $request->boolean('anonymous', true),
            'max_number' => 1,
        ]);
        $poll->author_id = auth()->id();
        $poll->post_id = $post->id;
        $poll->save();

        $polls->saveQuestions($poll, PollService::questionsFromInput($request->all()));

        $meldung = 'Umfrage erstellt.';

        return PostDateDetector::suggestionRedirect($post, $meldung)
            ?? redirect(url('/'))->with([
                'type' => 'success',
                'Meldung' => $meldung,
            ]);
    }

    public function vote(Post $post, Request $request, PollService $polls)
    {
        // Abstimmen nur für sichtbare Beiträge (vorher: jeder Beitrag per ID)
        abort_unless($request->user()->can('view', $post), 403);

        $poll = $post->poll;
        abort_if($poll === null, 404);

        // Neu: answers[question_id][]; alt: {poll_id}_answers[] (eine Frage)
        $answers = PollService::normalizeAnswers($poll, $request->input('answers'), $request->input($poll->id.'_answers'));

        try {
            $polls->vote($poll, $request->user(), $answers);
        } catch (HttpException $e) {
            return redirect()->back()->with([
                'type' => 'warning',
                'Meldung' => $e->getMessage(),
            ]);
        }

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
    public function update(UpdatePollRequest $request, Poll $poll, PollService $polls)
    {
        // Nur die eigene Umfrage (oder mit „edit posts“) – vorher jede Umfrage mit „create polls“
        abort_unless((int) $poll->author_id === $request->user()->id || $request->user()->can('edit posts'), 403);

        $poll->fill([
            'poll_name' => $request->input('poll_name'),
            'description' => $request->input('description'),
            'ends' => $request->input('ends'),
        ]);

        // Fragen, Antworten und „anonym/namentlich“ nur ändern, solange noch niemand abgestimmt hat
        if ($poll->votes()->exists()) {
            $poll->save();

            return redirect()->back()->with([
                'type' => 'info',
                'Meldung' => 'Titel, Beschreibung und Ende geändert. Fragen und Antworten bleiben, weil bereits abgestimmt wurde.',
            ]);
        }

        $poll->anonymous = $request->boolean('anonymous', $poll->anonymous);
        $poll->save();
        $polls->saveQuestions($poll, PollService::questionsFromInput($request->all()));

        return redirect()->back()->with([
            'type' => 'success',
            'Meldung' => 'Umfrage geändert',
        ]);
    }
}
