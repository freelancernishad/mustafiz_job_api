<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_setting_audits')) {
            Schema::create('system_setting_audits', function (Blueprint $table) {
                $table->id();
                // Who changed it. Nullable + nullOnDelete so removing an
                // admin never erases the audit history.
                $table->foreignId('admin_id')->nullable()
                    ->constrained('admins')->nullOnDelete();
                // Which setting key, and set|clear. The VALUE is never
                // stored here (secrets must not leak via the audit log).
                $table->string('key', 100);
                $table->string('action', 10);
                $table->timestamps();
                $table->index(['key', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_setting_audits');
    }
};
