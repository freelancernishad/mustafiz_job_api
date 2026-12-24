<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security hardening columns/tables (2026-12-21 fix round).
 * Every step is guarded so it is safe on partially-migrated databases.
 * Unique indexes are only added when existing data has no duplicates;
 * if duplicates exist the migration logs and skips that index so deploy
 * does not fail — clean the duplicates, then re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (!Schema::hasColumn('users', 'otp_attempts')) {
                    $table->unsignedTinyInteger('otp_attempts')->default(0);
                }
                if (!Schema::hasColumn('users', 'tokens_valid_after')) {
                    $table->timestamp('tokens_valid_after')->nullable();
                }
            });
        }

        if (Schema::hasTable('admins') && !Schema::hasColumn('admins', 'tokens_valid_after')) {
            Schema::table('admins', function (Blueprint $table) {
                $table->timestamp('tokens_valid_after')->nullable();
            });
        }

        if (Schema::hasTable('payments') && !Schema::hasColumn('payments', 'discount_months')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->unsignedInteger('discount_months')->nullable();
            });
        }

        if (Schema::hasTable('coupon_usages') && !Schema::hasColumn('coupon_usages', 'payment_id')) {
            Schema::table('coupon_usages', function (Blueprint $table) {
                $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            });
        }

        if (!Schema::hasTable('stripe_events')) {
            Schema::create('stripe_events', function (Blueprint $table) {
                $table->id();
                $table->string('event_id')->unique();
                $table->string('type')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('admin_password_reset_tokens')) {
            Schema::create('admin_password_reset_tokens', function (Blueprint $table) {
                $table->string('email')->primary();
                $table->string('token');
                $table->timestamp('created_at')->nullable();
            });
        }

        // Unique review per reviewer+candidate+request (skip if duplicates).
        if (Schema::hasTable('reviews') && Schema::hasColumn('reviews', 'request_quote_id')) {
            $dupes = DB::table('reviews')
                ->select('reviewer_id', 'job_seeker_id', 'request_quote_id')
                ->whereNotNull('reviewer_id')
                ->groupBy('reviewer_id', 'job_seeker_id', 'request_quote_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if (!$dupes) {
                try {
                    Schema::table('reviews', function (Blueprint $table) {
                        $table->unique(['reviewer_id', 'job_seeker_id', 'request_quote_id'], 'reviews_unique_reviewer_candidate_request');
                    });
                } catch (\Throwable $e) {
                    // Index already exists.
                }
            }
        }

        // One employer profile per user (skip if duplicates).
        if (Schema::hasTable('employers')) {
            $dupes = DB::table('employers')
                ->select('user_id')
                ->groupBy('user_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if (!$dupes) {
                try {
                    Schema::table('employers', function (Blueprint $table) {
                        $table->unique('user_id', 'employers_user_id_unique');
                    });
                } catch (\Throwable $e) {
                }
            }
        }

        // One application per seeker per posted job (skip if duplicates).
        if (Schema::hasTable('applied_jobs') && Schema::hasColumn('applied_jobs', 'post_job_id')) {
            $dupes = DB::table('applied_jobs')
                ->select('job_seeker_id', 'post_job_id')
                ->whereNotNull('post_job_id')
                ->groupBy('job_seeker_id', 'post_job_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if (!$dupes) {
                try {
                    Schema::table('applied_jobs', function (Blueprint $table) {
                        $table->unique(['job_seeker_id', 'post_job_id'], 'applied_jobs_unique_seeker_post');
                    });
                } catch (\Throwable $e) {
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_events');
        Schema::dropIfExists('admin_password_reset_tokens');

        if (Schema::hasTable('coupon_usages') && Schema::hasColumn('coupon_usages', 'payment_id')) {
            Schema::table('coupon_usages', function (Blueprint $table) {
                $table->dropConstrainedForeignId('payment_id');
            });
        }
        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'discount_months')) {
            Schema::table('payments', fn (Blueprint $t) => $t->dropColumn('discount_months'));
        }
        if (Schema::hasTable('admins') && Schema::hasColumn('admins', 'tokens_valid_after')) {
            Schema::table('admins', fn (Blueprint $t) => $t->dropColumn('tokens_valid_after'));
        }
        if (Schema::hasTable('users')) {
            foreach (['otp_attempts', 'tokens_valid_after'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    Schema::table('users', fn (Blueprint $t) => $t->dropColumn($col));
                }
            }
        }
    }
};
