<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-4 (P-04, F-06). The audit trail stays append-only: no row can ever be changed, and no row can be deleted on its
 * own. The one exception is removing a whole engagement under the retention schedule or a deletion the business is
 * allowed to make: App\Services\Engage\EngagementPurger first writes an engagement_purges row (reference, reason,
 * the chain's last hash and length, no personal information), and only then may that engagement's events go.
 * Before this, deleting a business removed its engagements but left their history (names, email and network
 * addresses) and every stored file behind for good, because the history deliberately has no foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_purges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('engagement_id')->unique();
            $table->string('reference', 32);
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('reason', 64);
            $table->string('chain_head', 64)->nullable();
            $table->unsignedInteger('chain_length')->default(0);
            $table->boolean('chain_ok')->default(true);
            $table->string('purged_by', 160)->nullable();
            $table->timestamp('purged_at');
        });

        $driver = DB::connection()->getDriverName();
        DB::unprepared('DROP TRIGGER IF EXISTS engagement_audit_no_delete');
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER engagement_audit_no_delete BEFORE DELETE ON engagement_audit_events
                WHEN NOT EXISTS (SELECT 1 FROM engagement_purges WHERE engagement_purges.engagement_id = OLD.engagement_id)
                BEGIN SELECT RAISE(ABORT, 'engagement audit events are append-only'); END");
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER engagement_audit_no_delete BEFORE DELETE ON engagement_audit_events FOR EACH ROW
                BEGIN
                    IF NOT EXISTS (SELECT 1 FROM engagement_purges WHERE engagement_purges.engagement_id = OLD.engagement_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'engagement audit events are append-only';
                    END IF;
                END");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        DB::unprepared('DROP TRIGGER IF EXISTS engagement_audit_no_delete');
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER engagement_audit_no_delete BEFORE DELETE ON engagement_audit_events BEGIN SELECT RAISE(ABORT, 'engagement audit events are append-only'); END");
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER engagement_audit_no_delete BEFORE DELETE ON engagement_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'engagement audit events are append-only'");
        }
        Schema::dropIfExists('engagement_purges');
    }
};
