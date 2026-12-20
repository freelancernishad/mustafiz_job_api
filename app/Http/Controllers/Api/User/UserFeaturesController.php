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
    public function savedJobs()
    {
        $user = Auth::user();
        $rows = DB::table('saved_jobs')
            ->join('post_jobs', 'post_jobs.id', '=', 'saved_jobs.post_job_id')
            ->where('saved_jobs.user_id', $user->id)
            ->orderByDesc('saved_jobs.created_at')
            ->select('saved_jobs.id as saved_id', 'saved_jobs.created_at as saved_at', 'post_jobs.*')
            ->get();

        return response()->json(['count' => $rows->count(), 'data' => $rows]);
    }

    public function toggleSavedJob(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'post_job_id' => 'required|exists:post_jobs,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $user = Auth::user();
        $existing = DB::table('saved_jobs')
            ->where('user_id', $user->id)
            ->where('post_job_id', $request->post_job_id)
            ->first();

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
        $user = Auth::user();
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

        $user = Auth::user();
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
        $user = Auth::user();
        $deleted = DB::table('job_alerts')->where('id', $id)->where('user_id', $user->id)->delete();
        if (!$deleted) {
            return response()->json(['message' => 'Job alert not found.'], 404);
        }
        return response()->json(['message' => 'Job alert deleted.']);
    }

    // --- In-App Notifications ---
    public function notifications()
    {
        $user = Auth::user();
        $items = DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();
        $unread = DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->count();

        return response()->json(['unread_count' => $unread, 'data' => $items]);
    }

    public function markNotificationRead($id)
    {
        $user = Auth::user();
        DB::table('user_notifications')
            ->where('id', $id)
            ->where('user_id', $user->id)
            ->update(['is_read' => true, 'read_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'Notification marked as read.']);
    }

    public function markAllNotificationsRead()
    {
        $user = Auth::user();
        DB::table('user_notifications')
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    // --- User Settings ---
    public function getSettings()
    {
        $user = Auth::user();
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

        $user = Auth::user();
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
    public function employerInvoices()
    {
        $user = Auth::user();
        $invoices = DB::table('invoices')
            ->where('employer_user_id', $user->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $invoices]);
    }

    public function employerInvoiceShow($id)
    {
        $user = Auth::user();
        $invoice = DB::table('invoices')
            ->where('id', $id)
            ->where('employer_user_id', $user->id)
            ->first();

        if (!$invoice) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        $items = DB::table('invoice_items')->where('invoice_id', $invoice->id)->get();
        return response()->json(['invoice' => $invoice, 'items' => $items]);
    }
}
