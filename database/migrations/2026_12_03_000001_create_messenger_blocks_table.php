<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messenger: Personen blockieren (Apple-Richtlinie 1.2, nutzergenerierte Inhalte).
 *
 * user_id hat blocked_user_id blockiert: Nachrichten der blockierten Person werden
 * user_id nicht mehr angezeigt, und im Direktchat können beide sich nicht mehr schreiben.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messenger_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'blocked_user_id']);
            $table->index('blocked_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messenger_blocks');
    }
};
