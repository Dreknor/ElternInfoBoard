<?php

namespace App\Services;

use App\Model\Poll;
use App\Model\Poll_Answers;
use App\Model\Poll_Option;
use App\Model\PollQuestion;
use App\Model\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Umfragen mit einer oder mehreren Fragen, anonym oder namentlich.
 *
 * Anonym: Gespeichert wird nur, DASS jemand abgestimmt hat (votes) und je Antwort ein Zähler
 * (poll_options.votes_count). Es gibt keine Antwortzeilen – auch über die Datenbank lässt sich
 * nicht zuordnen, wer was gewählt hat.
 * Namentlich: zusätzlich je gewählter Antwort eine Zeile mit user_id (poll_answers); die Autorin
 * bzw. der Autor und Personen mit „edit posts“ sehen, wer was gewählt hat.
 */
class PollService
{
    /**
     * Fragen aus dem Formular lesen. Unterstützt das neue Format (questions[i][question|max_number|options])
     * und das alte (poll_name, max_number, options[]) – dann wird der Titel zur einzigen Frage.
     *
     * @return array<int, array{question: string, max_number: int, options: array<int, string>}>
     */
    public static function questionsFromInput(array $input): array
    {
        $raw = $input['questions'] ?? null;

        if (! is_array($raw)) {
            $raw = [[
                'question' => $input['poll_name'] ?? '',
                'max_number' => $input['max_number'] ?? 1,
                'options' => $input['options'] ?? [],
            ]];
        }

        $questions = [];
        foreach ($raw as $question) {
            $options = collect((array) ($question['options'] ?? []))
                ->map(fn ($o) => trim((string) $o))
                ->filter(fn ($o) => $o !== '')
                ->values()
                ->all();
            $text = trim((string) ($question['question'] ?? ''));

            if ($text === '' && $options === []) {
                continue;
            }

            $questions[] = [
                'question' => mb_substr($text, 0, 240),
                'max_number' => max(1, (int) ($question['max_number'] ?? 1)),
                'options' => array_map(fn ($o) => mb_substr($o, 0, 240), $options),
            ];
        }

        return $questions;
    }

    /**
     * Prüfungen für das Anlegen/Ändern: mindestens eine Frage, je Frage Text, ≥ 2 Antworten,
     * Höchstzahl ≤ Zahl der Antworten.
     *
     * @return array<string, string> Feld => Fehlermeldung
     */
    public static function questionErrors(array $questions): array
    {
        if ($questions === []) {
            return ['questions' => 'Bitte mindestens eine Frage anlegen.'];
        }

        $errors = [];
        foreach ($questions as $i => $q) {
            $n = $i + 1;
            if ($q['question'] === '') {
                $errors["questions.$i.question"] = "Frage {$n}: Bitte einen Fragetext eingeben.";
            }
            if (count($q['options']) < 2) {
                $errors["questions.$i.options"] = "Frage {$n}: Bitte mindestens zwei Antwortmöglichkeiten eingeben.";
            } elseif ($q['max_number'] > count($q['options'])) {
                $errors["questions.$i.max_number"] = "Frage {$n}: Es können höchstens ".count($q['options']).' Antworten gewählt werden.';
            }
        }

        return $errors;
    }

    /**
     * Ersetzt alle Fragen und Antworten. Nur solange noch niemand abgestimmt hat.
     */
    public function saveQuestions(Poll $poll, array $questions): void
    {
        if ($poll->votes()->exists()) {
            throw new HttpException(409, 'Es wurde bereits abgestimmt – Fragen und Antworten können nicht mehr geändert werden.');
        }

        DB::transaction(function () use ($poll, $questions) {
            $poll->options()->delete();
            $poll->questions()->delete();

            foreach ($questions as $position => $q) {
                $question = PollQuestion::create([
                    'poll_id' => $poll->id,
                    'question' => $q['question'],
                    'max_number' => $q['max_number'],
                    'position' => $position,
                ]);

                foreach ($q['options'] as $option) {
                    Poll_Option::create([
                        'poll_id' => $poll->id,
                        'question_id' => $question->id,
                        'option' => $option,
                    ]);
                }
            }

            // Altes Feld für ältere App-Versionen: Höchstzahl der ersten Frage
            $poll->forceFill(['max_number' => $questions[0]['max_number'] ?? 1])->save();
        });
    }

    /**
     * Antworten ohne Frage (vor der Umstellung angelegt) einer Frage mit dem Titel der Umfrage zuordnen.
     */
    public static function ensureQuestions(Poll $poll): void
    {
        if (! $poll->options()->whereNull('question_id')->exists()) {
            return;
        }

        $question = $poll->questions()->first() ?? PollQuestion::create([
            'poll_id' => $poll->id,
            'question' => mb_substr((string) $poll->poll_name, 0, 240),
            'max_number' => max(1, (int) $poll->max_number),
            'position' => 0,
        ]);

        $poll->options()->whereNull('question_id')->update(['question_id' => $question->id]);
    }

    /**
     * Antworten aus Web oder App in question_id => [option_id, …] umwandeln.
     * Akzeptiert answers[question_id][] (neu) und eine flache Liste von Antwort-IDs (alt: option_ids,
     * {poll_id}_answers[]); deren Fragen werden über die Antworten ermittelt.
     *
     * @return array<int, array<int, int>>
     */
    public static function normalizeAnswers(Poll $poll, mixed $answers, mixed $flatOptionIds = null): array
    {
        $byQuestion = [];

        if (is_array($answers) && $answers !== []) {
            foreach ($answers as $questionId => $optionIds) {
                foreach ((array) $optionIds as $optionId) {
                    $byQuestion[(int) $questionId][] = (int) $optionId;
                }
            }

            return array_map(fn ($ids) => array_values(array_unique($ids)), $byQuestion);
        }

        self::ensureQuestions($poll);

        $flat = array_values(array_unique(array_map('intval', (array) $flatOptionIds)));
        if ($flat === []) {
            return [];
        }

        $questionOf = $poll->options()->whereIn('id', $flat)->pluck('question_id', 'id');
        foreach ($flat as $optionId) {
            // Unbekannte Antworten unter Frage 0 sammeln – sie fallen bei der Prüfung als ungültig auf
            $byQuestion[(int) ($questionOf[$optionId] ?? 0)][] = $optionId;
        }

        return $byQuestion;
    }

    /**
     * Stimme abgeben. Wirft HttpException mit deutscher Meldung (410 beendet, 409 schon abgestimmt, 422 ungültig).
     *
     * @param  array<int, array<int, int>>  $answers  question_id => [option_id, …]
     */
    public function vote(Poll $poll, User $user, array $answers): void
    {
        if ($poll->hasEnded()) {
            throw new HttpException(410, 'Die Umfrage ist beendet.');
        }

        self::ensureQuestions($poll);
        $questions = $poll->questions()->with('options')->get()->keyBy('id');

        foreach ($answers as $questionId => $optionIds) {
            $question = $questions->get($questionId);
            $valid = $question?->options->pluck('id')->all() ?? [];
            if ($question === null || array_diff($optionIds, $valid) !== []) {
                throw new HttpException(422, 'Ungültige Antwortoption.');
            }
        }

        foreach ($questions as $question) {
            $count = count($answers[$question->id] ?? []);
            if ($count === 0) {
                throw new HttpException(422, $questions->count() > 1
                    ? "Bitte beantworten Sie jede Frage (fehlt: „{$question->question}“)."
                    : 'Bitte wählen Sie eine Antwort aus.');
            }
            if ($count > $question->max_number) {
                throw new HttpException(422, $question->max_number === 1
                    ? "Bitte wählen Sie bei „{$question->question}“ nur eine Antwort."
                    : "Bitte wählen Sie bei „{$question->question}“ höchstens {$question->max_number} Antworten.");
            }
        }

        $voted = DB::transaction(function () use ($poll, $user, $answers) {
            // Sperre auf die Umfrage: zwei gleichzeitige Stimmen derselben Person zählen nur einmal
            Poll::query()->whereKey($poll->id)->lockForUpdate()->first();

            if ($poll->votes()->where('author_id', $user->id)->exists()) {
                return false;
            }

            // Ohne Zeitstempel: bei anonymen Umfragen soll sich auch zeitlich nichts zuordnen lassen
            DB::table('votes')->insert([
                'poll_id' => $poll->id,
                'author_id' => $user->id,
                'created_at' => $poll->anonymous ? null : now(),
                'updated_at' => $poll->anonymous ? null : now(),
            ]);

            $optionIds = array_merge(...array_values($answers));
            // Query-Builder: zählt hoch, ohne updated_at der Antwort zu verändern
            DB::table('poll_options')->whereIn('id', $optionIds)->increment('votes_count');

            if (! $poll->anonymous) {
                $rows = [];
                foreach ($answers as $questionId => $ids) {
                    foreach ($ids as $optionId) {
                        $rows[] = [
                            'poll_id' => $poll->id,
                            'question_id' => $questionId,
                            'option_id' => $optionId,
                            'user_id' => $user->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }
                }
                Poll_Answers::insert($rows);
            }

            return true;
        });

        if (! $voted) {
            throw new HttpException(409, 'Sie haben bereits abgestimmt.');
        }
    }

    /**
     * Darf die Person sehen, wer was gewählt hat? Nur bei namentlichen Umfragen, für die Autorin bzw.
     * den Autor der Umfrage oder des Beitrags und Personen mit „edit posts“.
     */
    public function canSeeNames(Poll $poll, ?User $user): bool
    {
        if ($poll->anonymous || $user === null) {
            return false;
        }

        return (int) $poll->author_id === $user->id
            || (int) $poll->post?->author === $user->id
            || $user->can('edit posts');
    }

    /**
     * Namen je Antwort (nur namentliche Umfragen).
     *
     * @return Collection<int, Collection<int, string>> option_id => Namen
     */
    public function namesByOption(Poll $poll): Collection
    {
        if ($poll->anonymous) {
            return collect();
        }

        return Poll_Answers::query()
            ->where('poll_id', $poll->id)
            ->whereNotNull('user_id')
            ->with('user:id,name')
            ->get()
            ->groupBy('option_id')
            ->map(fn ($rows) => $rows->map(fn ($row) => $row->user?->name ?? 'gelöschtes Konto')->sort()->values());
    }

    /**
     * Darstellung für die App-API (v1 und alt). Enthält `questions` und – für ältere App-Versionen –
     * `max_number` und `options` der ersten Frage.
     */
    public function present(Poll $poll, int $userId): array
    {
        self::ensureQuestions($poll);
        $questions = $poll->questions()->with('options')->get()->map(fn (PollQuestion $q) => [
            'id' => $q->id,
            'question' => $q->question,
            'max_number' => max(1, (int) $q->max_number),
            'options' => $q->options->map(fn (Poll_Option $o) => [
                'id' => $o->id,
                'option' => $o->option,
                'votes' => (int) $o->votes_count,
            ])->values()->all(),
        ])->values();

        $first = $questions->first();

        return [
            'id' => $poll->id,
            'name' => $poll->poll_name,
            'description' => $poll->description,
            'ends' => $poll->ends?->toDateString(),
            'ended' => $poll->hasEnded(),
            'anonymous' => (bool) $poll->anonymous,
            'max_number' => $first['max_number'] ?? max(1, (int) $poll->max_number),
            'total_votes' => $poll->votes()->count(),
            'has_voted' => $poll->hasVoted($userId),
            'options' => $first['options'] ?? [],
            'questions' => $questions->all(),
        ];
    }
}
