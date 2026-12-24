<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deep-audit fixes (2026-12-21).
 *
 * - payments.business_name: code writes it on every checkout/renewal but
 *   no migration ever created the column, so payment creation failed on a
 *   freshly migrated database.
 * - Unique indexes backing application-level duplicate guards (saved jobs,
 *   coupon usage per payment, Stripe session). Each is added only when
 *   existing data has no duplicates; otherwise it is skipped so deploy
 *   does not fail — clean duplicates and re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments') && !Schema::hasColumn('payments', 'business_name')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('business_name')->nullable();
            });
        }

        $this->addUniqueIfClean('saved_jobs', ['user_id', 'post_job_id'], 'saved_jobs_unique_user_job');
        $this->addUniqueIfClean('coupon_usages', ['payment_id'], 'coupon_usages_unique_payment', 'payment_id');
        $this->addUniqueIfClean('payments', ['session_id'], 'payments_unique_session', 'session_id');
    }

    private function addUniqueIfClean(string $table, array $columns, string $index, ?string $notNullColumn = null): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach ($columns as $column) {
            if (!Schema::hasColumn($table, $column)) {
                return;
            }
        }
        $query = DB::table($table)->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1');
        if ($notNullColumn) {
            $query->whereNotNull($notNullColumn);
        }
        if ($query->exists()) {
            return;
        }
        try {
            Schema::table($table, function (Blueprint $t) use ($columns, $index) {
                $t->unique($columns, $index);
            });
        } catch (\Throwable $e) {
            // Index already exists.
        }
    }

    public function down(): void
    {
        foreach ([
            ['saved_jobs', 'saved_jobs_unique_user_job'],
            ['coupon_usages', 'coupon_usages_unique_payment'],
            ['payments', 'payments_unique_session'],
        ] as [$table, $index]) {
            if (Schema::hasTable($table)) {
                try {
                    Schema::table($table, fn (Blueprint $t) => $t->dropUnique($index));
                } catch (\Throwable $e) {
                }
            }
        }
        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'business_name')) {
            Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('business_name'));
        }
    }
};
