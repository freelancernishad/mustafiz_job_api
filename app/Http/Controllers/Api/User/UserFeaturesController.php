<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class UserFeaturesController extends Controller
{
    // --- Saved Jobs ---
    public function savedJobs(Request $request)
    {
        $user = Auth::guard('user')->user();
        $rows = DB::table('saved_jobs')
            ->join('post_jobs', 'post_jobs.id', '=', 'saved_jobs.post_job_id')
            ->where('saved_jobs.user_id', $user->id)
            ->orderByDesc('saved_jobs.created_at')
            ->select('saved_jobs.id as saved_id', 'saved_jobs.created_at as saved_at', 'post_jobs.*')
            ->paginate(clampedPerPage($request->get('per_page'), 10));

        // Deep-test integration: honour page/per_page portal already sends.
        return response()->json([
            'count' => $rows->total(),
            'total' => $rows->total(),
            'current_page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(),
            'data' => $rows->items(),
        ]);
    }

    public function toggleSavedJob(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'post_job_id' => 'required|exists:post_jobs,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $user = Auth::guard('user')->user();
        $job = DB::table('post_jobs')->where('id', $request->post_job_id)->first();
        $existing = DB::table('saved_jobs')
            ->where('user_id', $user->id)
            ->where('post_job_id', $request->post_job_id)
            ->first();

        if (!$existing && (!$job || $job->status !== 'open')) {
            return response()->json(['success' => false, 'message' => 'Only open jobs can be saved.'], 422);
        }
        if ($existing) {
            DB::table('saved_jobs')->where('id', $existing->id)->delete();
            return response()->json(['saved' => false, 'message' => 'Job removed from saved list.']);
        }

        DB::table('saved_jobs')->insert([
            'user_id' => $user->id,
            'post_job_id' => $request->post_job_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['saved' => true, 'message' => 'Job saved successfully.'], 201);
    }

    // --- Job Alerts ---
    public function jobAlerts()
    {
        $user = Auth::guard('user')->user();
        $alerts = DB::table('job_alerts')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $alerts]);
    }

    public function storeJobAlert(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'keyword' => 'nullable|string|max:120',
            'category' => 'nullable|string|max:120',
            'location' => 'nullable|string|max:120',
            'frequency' => 'required|in:daily,weekly',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        if (!$request->filled('keyword') && !$request->filled('category') && !$request->filled('location')) {
            return response()->json(['success' => false, 'message' => 'Provide at least one alert criteria (keyword, category, or location).'], 422);
        }
        $user = Auth::guard('user')->user();
        $duplicate = DB::table('job_alerts')->where('user_id', $user->id)
            ->where('keyword', $request->keyword)->where('category', $request->category)
            ->where('location', $request->location)->where('frequency', $request->frequency)
            ->exists();
        if ($duplicate) {
            return response()->json(['success' => false, 'message' => 'You already have this job alert.'], 422);
        }
        if (DB::table('job_alerts')->where('user_id', $user->id)->count() >= 10) {
            return response()->json(['success' => false, 'message' => 'You can have at most 10 job alerts.'], 422);
        }
        $id = DB::table('job_alerts')->insertGetId([
            'user_id' => $user->id,
            'keyword' => $request->keyword,
            'category' => $request->category,
            'location' => $request->location,
            'frequency' => $request->frequency,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Job alert created.', 'data' => DB::table('job_alerts')->find($id)], 201);
    }

    public function deleteJobAlert($id)
    {
        $user = Auth::guard('user')->user();
        $deleted = DB::table('job_alerts')->where('id', $id)->where('user_id', $user->id)->delete();
        if (!$deleted) {
            return response()->json(['message' => 'Job alert not found.'], 404);
        }
        return response()->json(['message' => 'Job alert deleted.']);
    }

    // --- In-App Notifications ---
    public function notifications(Request $request)
    {
        $user = Auth::guard('user')->user();
        $items = DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->paginate(clampedPerPage($request->get('per_page'), 20, 50));
        $unread = DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'unread_count' => $unread,
            'total' => $items->total(),
            'current_page' => $items->currentPage(),
            'last_page' => $items->lastPage(),
            'per_page' => $items->perPage(),
            'data' => $items->items(),
        ]);
    }

    public function markNotificationRead($id)
    {
        $user = Auth::guard('user')->user();
        $exists = DB::table('user_notifications')->where('id', $id)->where('user_id', $user->id)->exists();
        if (!$exists) {
            return response()->json(['success' => false, 'message' => 'Notification not found.'], 404);
        }
        DB::table('user_notifications')
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->update(['is_read' => true, 'read_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Notification marked as read.']);
    }

    public function markAllNotificationsRead()
    {
        $user = Auth::guard('user')->user();
        DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    // --- User Settings ---
    public function getSettings()
    {
        $user = Auth::guard('user')->user();
        $settings = DB::table('user_settings')->where('user_id', $user->id)->first();
        if (!$settings) {
            return response()->json([
                'email_job_alerts' => true,
                'email_application_updates' => true,
                'email_security_alerts' => true,
                'email_marketing' => false,
            ]);
        }
        return response()->json($settings);
    }

    public function updateSettings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email_job_alerts' => 'sometimes|boolean',
            'email_application_updates' => 'sometimes|boolean',
            'email_security_alerts' => 'sometimes|boolean',
            'email_marketing' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $user = Auth::guard('user')->user();
        $data = array_merge($validator->validated(), ['updated_at' => now()]);
        $exists = DB::table('user_settings')->where('user_id', $user->id)->exists();
        if ($exists) {
            DB::table('user_settings')->where('user_id', $user->id)->update($data);
        } else {
            DB::table('user_settings')->insert(array_merge([
                'user_id' => $user->id,
                'email_job_alerts' => true,
                'email_application_updates' => true,
                'email_security_alerts' => true,
                'email_marketing' => false,
                'created_at' => now(),
            ], $data));
        }

        return response()->json([
            'message' => 'Settings saved successfully.',
            'data' => DB::table('user_settings')->where('user_id', $user->id)->first(),
        ]);
    }

    // --- Employer Invoices ---
    public function employerInvoices(\Illuminate\Http\Request $request)
    {
        $user = Auth::guard('user')->user();
        // Draft invoices are internal until sent (#31).
        $invoices = DB::table('invoices')
            ->where('employer_user_id', $user->id)
            ->whereIn('status', ['sent', 'paid', 'overdue', 'cancelled'])
            ->orderByDesc('created_at')
            ->paginate(clampedPerPage($request->input('per_page'), 15));

        return response()->json(['success' => true, 'data' => $invoices]);
    }

    public function employerInvoiceShow($id)
    {
        $user = Auth::guard('user')->user();
        $invoice = DB::table('invoices')
            ->where('id', $id)
            ->where('employer_user_id', $user->id)
            ->whereIn('status', ['sent', 'paid', 'overdue', 'cancelled'])
            ->first();

        if (!$invoice) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        $items = DB::table('invoice_items')->where('invoice_id', $invoice->id)->get();
        return response()->json(['invoice' => $invoice, 'items' => $items]);
    }
}
