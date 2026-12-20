<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'phone_number')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone_number', 30)->nullable()->after('email');
            });
        }

        if (!Schema::hasColumn('employers', 'company_type')) {
            Schema::table('employers', function (Blueprint $table) {
                $table->string('company_type', 100)->nullable()->after('company_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'phone_number')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('phone_number');
            });
        }

        if (Schema::hasColumn('employers', 'company_type')) {
            Schema::table('employers', function (Blueprint $table) {
                $table->dropColumn('company_type');
            });
        }
    }
};
