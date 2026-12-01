<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** EA-5 (P-03): indexes for lookups the desk, approvals and the signalling clean-up make on every visit. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engagement_participants', fn (Blueprint $table) => $table->index('email'));
        Schema::table('engagement_approvals', fn (Blueprint $table) => $table->index(['participant_id', 'status']));
        Schema::table('meeting_signals', fn (Blueprint $table) => $table->index(['meeting_id', 'created_at']));
    }

    public function down(): void
    {
        Schema::table('engagement_participants', fn (Blueprint $table) => $table->dropIndex(['email']));
        Schema::table('engagement_approvals', fn (Blueprint $table) => $table->dropIndex(['participant_id', 'status']));
        Schema::table('meeting_signals', fn (Blueprint $table) => $table->dropIndex(['meeting_id', 'created_at']));
    }
};
