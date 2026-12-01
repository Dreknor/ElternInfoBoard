<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Umfragen: mehrere Fragen je Umfrage und wählbar anonym oder namentlich.
 *
 * - poll_questions: Fragen einer Umfrage mit eigener Höchstzahl an Antworten.
 * - poll_options.question_id / votes_count: Antworten gehören zu einer Frage; gezählt wird direkt
 *   an der Antwort. Bei anonymen Umfragen gibt es keine einzelnen Antwortzeilen mehr – so lässt sich
 *   auch über die Datenbank (Reihenfolge der IDs, Zeitstempel) nicht zuordnen, wer was gewählt hat.
 * - poll_answers.user_id / question_id: nur bei namentlichen Umfragen.
 * - polls.anonymous: Standard „anonym“, wie bisher.
 *
 * Bestehende Umfragen bekommen eine Frage (Titel als Frage); ihre Antwortzeilen werden in
 * votes_count übertragen und danach gelöscht, damit sie wirklich anonym sind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polls', function (Blueprint $table) {
            $table->boolean('anonymous')->default(true)->after('max_number');
        });

        Schema::create('poll_questions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('poll_id');
            $table->string('question', 240);
            $table->unsignedInteger('max_number')->default(1);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->foreign('poll_id')->references('id')->on('polls')->cascadeOnDelete();
        });

        Schema::table('poll_options', function (Blueprint $table) {
            $table->unsignedBigInteger('question_id')->nullable()->after('poll_id');
            $table->unsignedInteger('votes_count')->default(0)->after('option');
            $table->foreign('question_id')->references('id')->on('poll_questions')->cascadeOnDelete();
        });

        Schema::table('poll_answers', function (Blueprint $table) {
            $table->unsignedBigInteger('question_id')->nullable()->after('poll_id');
            $table->unsignedBigInteger('user_id')->nullable()->after('option_id');
        });

        foreach (DB::table('polls')->get() as $poll) {
            $questionId = DB::table('poll_questions')->insertGetId([
                'poll_id' => $poll->id,
                'question' => mb_substr((string) $poll->poll_name, 0, 240),
                'max_number' => max(1, (int) $poll->max_number),
                'position' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('poll_options')->where('poll_id', $poll->id)->update(['question_id' => $questionId]);

            $counts = DB::table('poll_answers')
                ->where('poll_id', $poll->id)
                ->selectRaw('option_id, count(*) as aggregate')
                ->groupBy('option_id')
                ->pluck('aggregate', 'option_id');

            foreach ($counts as $optionId => $count) {
                DB::table('poll_options')->where('id', $optionId)->update(['votes_count' => (int) $count]);
            }
        }

        // Bisherige Umfragen waren als anonym ausgewiesen: Einzelzeilen entfernen, nur Zähler behalten
        DB::table('poll_answers')->delete();
    }

    public function down(): void
    {
        Schema::table('poll_answers', function (Blueprint $table) {
            $table->dropColumn(['question_id', 'user_id']);
        });

        Schema::table('poll_options', function (Blueprint $table) {
            $table->dropForeign(['question_id']);
            $table->dropColumn(['question_id', 'votes_count']);
        });

        Schema::dropIfExists('poll_questions');

        Schema::table('polls', function (Blueprint $table) {
            $table->dropColumn('anonymous');
        });
    }
};
