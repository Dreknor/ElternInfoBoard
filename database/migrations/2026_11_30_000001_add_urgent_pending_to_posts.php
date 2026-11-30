<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dringende Nachrichten werden erst versendet, wenn der Beitrag freigegeben und eine
 * in Schritt 2 einzurichtende Rückmeldung angelegt ist. Bis dahin merkt sich der Beitrag,
 * worauf er wartet (`urgent_pending`) und wer den Versand ausgelöst hat (`urgent_sender_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->string('urgent_pending', 20)->nullable()->after('send_at');
            $table->unsignedBigInteger('urgent_sender_id')->nullable()->after('urgent_pending');
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropColumn(['urgent_pending', 'urgent_sender_id']);
        });
    }
};
