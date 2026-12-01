<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-3 (E-03): every email to an outside party carries its own link, and a new email no longer kills the links in the
 * earlier ones. Only the SHA-256 of each link is stored. Removing the person or too many wrong codes delete them all.
 * Additive: the old single access_token_hash column keeps working for links sent before this change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_participant_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('participant_id')->constrained('engagement_participants')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->nullable();
            $table->index(['participant_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_participant_links');
    }
};
