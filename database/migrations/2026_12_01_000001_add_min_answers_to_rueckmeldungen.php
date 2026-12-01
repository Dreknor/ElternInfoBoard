<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Abfragen: Mindestzahl angekreuzter Auswahl-Antworten (`min_answers`, 0 = keine).
 *
 * Bisher ließ sich „Pflicht“ auch an einzelne Auswahl-Antworten hängen. Damit mussten Eltern genau
 * dieses Kästchen ankreuzen (bei Optionsfeldern: irgendeines). Gemeint war fast immer „bitte etwas
 * auswählen“. Solche Abfragen bekommen jetzt min_answers = 1; „Pflicht“ gilt nur noch für Texteingaben.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rueckmeldungen', function (Blueprint $table) {
            $table->unsignedInteger('min_answers')->default(0)->after('max_answers');
        });

        $ids = DB::table('abfrage_options')
            ->where('type', 'check')
            ->where('required', 1)
            ->distinct()
            ->pluck('rueckmeldung_id');

        if ($ids->isNotEmpty()) {
            DB::table('rueckmeldungen')->whereIn('id', $ids)->update(['min_answers' => 1]);
        }

        DB::table('abfrage_options')->where('type', 'check')->update(['required' => 0]);
    }

    public function down(): void
    {
        Schema::table('rueckmeldungen', function (Blueprint $table) {
            $table->dropColumn('min_answers');
        });
    }
};
