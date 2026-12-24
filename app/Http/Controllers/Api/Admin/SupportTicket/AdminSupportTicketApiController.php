<?php

namespace App\Http\Controllers\Api\Admin\SupportTicket;

use Illuminate\Http\Request;
use App\Models\SupportTicket;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class AdminSupportTicketApiController extends Controller
{
    // Get all support tickets for admin
    public function index(Request $request)
    {
        $tickets = SupportTicket::with('user')->latest()
            ->limit(clampedPerPage($request->input('per_page'), 50))->get();
        return response()->json($tickets);
    }

    // View a specific support ticket
    public function show($id)
    {
        $ticket = SupportTicket::with(['user', 'replies'])->findOrFail($id);
        return response()->json($ticket);
    }

    // Reply to a support ticket
    public function reply(Request $request, $id)
    {
        // Accept 'message' as alias for 'reply' (portal sends message).
        if (!$request->filled('reply') && $request->filled('message')) {
            $request->merge(['reply' => $request->input('message')]);
        }
        // Validate the request
        $validator = Validator::make($request->all(), [
            'reply' => 'required|string|max:5000',
            'status' => 'nullable|string|in:open,closed,pending,replay',
            'reply_id' => 'nullable|integer',
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf,docx|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $ticket = SupportTicket::findOrFail($id);

        $isAdmin = isAdminRequest($request);
        if (!$isAdmin) {
            // User reply path (#38): own ticket only, cannot set status.
            $userId = auth()->guard('user')->id();
            if (!$userId || (int) $ticket->user_id !== (int) $userId) {
                return response()->json(['success' => false, 'message' => 'Unauthorized access.'], 403);
            }
            if ($ticket->status === 'closed') {
                return response()->json(['success' => false, 'message' => 'This ticket is closed.'], 422);
            }
        }

        if ($request->filled('reply_id')
            && !$ticket->replies()->where('id', $request->reply_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Parent reply does not belong to this ticket.'], 422);
        }

        if ($isAdmin && $request->filled('status')) {
            $ticket->status = $request->status;
        } elseif (!$isAdmin) {
            $ticket->status = 'pending';
        }

        // Prepare reply data
        $replyData = [
            'reply' => $request->reply,
            'reply_id' => $request->reply_id, // Set the parent reply ID if provided
        ];

        // Check if the logged-in user is an admin
        if (isAdminRequest($request)) {
            $replyData['admin_id'] = auth()->guard('admin')->id();
        } else {
            $replyData['user_id'] = auth()->guard('user')->id();
        }

        // Create a new reply associated with the support ticket
        $reply = $ticket->replies()->create($replyData);

        // Handle attachment if present
        if ($request->hasFile('attachment')) {
            $reply->saveAttachment($request->file('attachment'));
        }

        // Save the ticket with the updated status
        $ticket->save();

        return response()->json([
            'message' => 'Reply sent successfully and ticket status updated.',
            'reply' => $reply
        ], 200);
    }

    // Update ticket status
    public function updateStatus(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|string|in:open,closed,pending,replay', // Define allowed statuses
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,pdf,docx|max:2048', // Validate attachment
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $ticket = SupportTicket::findOrFail($id);
        $ticket->status = $request->status;

        // Handle attachment if present
        if ($request->hasFile('attachment')) {
            $ticket->saveAttachment($request->file('attachment'));
        }

        $ticket->save();

        return response()->json(['message' => 'Ticket status updated successfully.'], 200);
    }
}
