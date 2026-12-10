<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rückmeldungen beenden: Eine nicht mehr benötigte Rückmeldung wird beendet statt gelöscht.
 * Abgegebene Antworten bleiben erhalten, die ursprüngliche Frist (`ende`) ebenfalls.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rueckmeldungen', function (Blueprint $table) {
            $table->timestamp('beendet_am')->nullable()->after('ende');
            $table->unsignedBigInteger('beendet_von')->nullable()->after('beendet_am');
        });
    }

    public function down(): void
    {
        Schema::table('rueckmeldungen', function (Blueprint $table) {
            $table->dropColumn(['beendet_am', 'beendet_von']);
        });
    }
};
