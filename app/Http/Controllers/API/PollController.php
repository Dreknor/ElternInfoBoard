<?php

namespace App\Http\Controllers\API;

use App\Services\PollService;
use Symfony\Component\HttpKernel\Exception\HttpException;

use App\Http\Controllers\Controller;
use App\Model\Poll;
use App\Model\Post;
use Illuminate\Http\Request;

/**
 * Class PollController
 *
 * Controller for handling poll related API requests.
 */
class PollController extends Controller
{
    /**
     * Get poll details with options and results
     *
     * This method returns poll details including options and voting results.
     *
     * @group Umfragen
     *
     * @urlParam post required The ID of the post. Example: 1
     *
     * @responseField poll object Poll details including options and results.
     *
     * @authenticated
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function show(Request $request, Post $post)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['error' => 'User not found'], 404);
        }

        if (!$post) {
            return response()->json(['error' => 'Post not found'], 404);
        }

        // Check if user has access to this post
        if ($post->isHiddenFrom($user) || (!$post->hasRecipient($user) && !$user->can('view all'))) {
            return response()->json(['error' => 'User not allowed to view this poll'], 403);
        }

        $poll = $post->poll;

        if (!$poll) {
            return response()->json(['error' => 'No poll found for this post'], 404);
        }

        return response()->json(['poll' => $this->legacy($poll, $user->id)], 200);
    }

    /**
     * Vote on a poll
     *
     * This method allows a user to vote on a poll by selecting one or more options.
     *
     * @group Umfragen
     *
     * @urlParam post required The ID of the post. Example: 1
     *
     * @bodyParam option_ids array required Array of option IDs to vote for. Example: [1, 2]
     *
     * @responseField success string The success message.
     * @responseField poll object Updated poll information.
     *
     * @authenticated
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function vote(Request $request, Post $post)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['error' => 'User not found'], 404);
        }

        if (!$post) {
            return response()->json(['error' => 'Post not found'], 404);
        }

        // Check if user has access to this post
        if ($post->isHiddenFrom($user) || (!$post->hasRecipient($user) && !$user->can('view all'))) {
            return response()->json(['error' => 'User not allowed to vote on this poll'], 403);
        }

        $poll = $post->poll;

        if (!$poll) {
            return response()->json(['error' => 'No poll found for this post'], 404);
        }

        $request->validate([
            'answers' => 'nullable|array',
            'option_ids' => 'nullable|array',
            'option_ids.*' => 'integer',
        ]);

        $polls = app(PollService::class);
        $answers = PollService::normalizeAnswers($poll, $request->input('answers'), $request->input('option_ids'));

        try {
            $polls->vote($poll, $user, $answers);
        } catch (HttpException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getStatusCode());
        }

        return response()->json([
            'success' => 'Vote submitted successfully',
            'poll' => $this->legacy($poll->fresh(), $user->id),
        ], 200);
    }

    /**
     * Bisheriges Antwortformat dieser (alten) API, ergänzt um `anonymous` und `questions`.
     */
    private function legacy(\App\Model\Poll $poll, int $userId): array
    {
        $data = app(PollService::class)->present($poll, $userId);

        return [
            'id' => $data['id'],
            'poll_name' => $data['name'],
            'description' => $data['description'],
            'ends' => $poll->ends?->toIso8601String(),
            'max_number' => $data['max_number'],
            'anonymous' => $data['anonymous'],
            'total_votes' => $data['total_votes'],
            'has_voted' => $data['has_voted'],
            // Umfragen sind anonym bzw. Antworten werden nicht an die eigene Stimme zurückgegeben (B-24)
            'user_answers' => [],
            'options' => $data['options'],
            'questions' => $data['questions'],
        ];
    }
}

