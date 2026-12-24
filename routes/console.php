<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('alerts:send')->dailyAt('09:00')->withoutOverlapping();

// Prune expired token blacklist rows daily.
Schedule::call(function () {
    if (\Illuminate\Support\Facades\Schema::hasTable('token_blacklists')) {
        \Illuminate\Support\Facades\DB::table('token_blacklists')
            ->where('created_at', '<', now()->subDays(30))
            ->delete();
    }
})->daily()->name('prune-token-blacklist');

// Mark sent invoices past due date as overdue.
Schedule::call(function () {
    if (\Illuminate\Support\Facades\Schema::hasTable('invoices')) {
        \App\Models\Invoice::where('status', 'sent')
            ->whereNotNull('due_date')
            ->where('due_date', '<', now()->toDateString())
            ->update(['status' => 'overdue']);
    }
})->daily()->name('mark-overdue-invoices');
