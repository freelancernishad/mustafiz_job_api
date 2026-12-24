<?php

namespace App\Http\Controllers\Api\Server;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Http\Controllers\Controller;

/**
 * Admin-only health summary (#9). No shell_exec, no blocking
 * queue:listen, no host internals beyond coarse status.
 */
class ServerStatusController extends Controller
{
    public function checkStatus()
    {
        $database = 'disconnected';
        try {
            DB::connection()->getPdo();
            $database = 'connected';
        } catch (\Throwable $e) {
        }

        $cache = 'not working';
        try {
            Cache::store()->put('health_check', 'ok', 5);
            $cache = Cache::store()->get('health_check') === 'ok' ? 'working' : 'not working';
        } catch (\Throwable $e) {
        }

        $pendingJobs = null;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('jobs')) {
                $pendingJobs = DB::table('jobs')->count();
            }
        } catch (\Throwable $e) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Server status retrieved.',
            'data' => [
                'database' => $database,
                'cache' => $cache,
                'queue_pending_jobs' => $pendingJobs,
                'maintenance_mode' => app()->isDownForMaintenance() ? 'active' : 'inactive',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }
}
