<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-2 (S-06): wrong email codes counted over the life of an invitation link, not per code, so asking for a new code
 * no longer resets the count. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engagement_participants', function (Blueprint $table) {
            $table->unsignedSmallInteger('otp_failures')->default(0)->after('otp_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('engagement_participants', function (Blueprint $table) {
            $table->dropColumn('otp_failures');
        });
    }
};
