<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Mail\MustafizNotificationMail;
use App\Models\HiringRequest;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class AdminInvoiceController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('invoices')
            ->leftJoin('users', 'users.id', '=', 'invoices.employer_user_id')
            ->select('invoices.*', 'users.name as employer_name', 'users.email as employer_email');

        if ($request->filled('status') && $request->status !== 'all'
            && in_array($request->status, ['draft', 'sent', 'paid', 'overdue', 'cancelled'], true)) {
            $query->where('invoices.status', $request->status);
        }

        if ($request->filled('search')) {
            $s = escapeLike(trim((string) $request->search));
            $query->where(function ($q) use ($s) {
                $q->where('invoices.invoice_number', 'like', "%{$s}%")
                  ->orWhere('users.name', 'like', "%{$s}%")
                  ->orWhere('users.email', 'like', "%{$s}%")
                  ->orWhere('invoices.hiring_request_id', $s);
            });
        }

        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $perPage = max(1, min(100, (int) $request->input('per_page', 15)));

        $invoices = $query->orderBy('invoices.created_at', $sortOrder)->paginate($perPage);
        return response()->json($invoices);
    }

    public function show($id)
    {
        $invoice = DB::table('invoices')
            ->leftJoin('users', 'users.id', '=', 'invoices.employer_user_id')
            ->select('invoices.*', 'users.name as employer_name', 'users.email as employer_email')
            ->where('invoices.id', $id)
            ->first();

        if (!$invoice) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        $items = DB::table('invoice_items')->where('invoice_id', $invoice->id)->get();
        return response()->json(['invoice' => $invoice, 'items' => $items]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'hiring_request_id' => 'nullable|exists:hiring_requests,id',
            'employer_user_id' => 'required_without:hiring_request_id|exists:users,id',
            'tax' => 'nullable|numeric|min:0|max:1000000',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1|max:100',
            'items.*.description' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.01|max:100000',
            'items.*.unit_price' => 'required|numeric|min:0|max:1000000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $employerUserId = $request->employer_user_id;
        if ($request->hiring_request_id) {
            $hr = HiringRequest::findOrFail($request->hiring_request_id);
            if ($employerUserId && (int) $employerUserId !== (int) $hr->user_id) {
                return response()->json(['success' => false, 'message' => 'Employer does not match the hiring request owner.'], 422);
            }
            $employerUserId = $hr->user_id;
        }
        $employer = User::find($employerUserId);
        if (!$employer || $employer->active_profile !== 'Employer') {
            return response()->json(['success' => false, 'message' => 'Invoices can only be issued to employer accounts.'], 422);
        }

        $subtotal = 0;
        $cleanItems = [];
        foreach ($request->items as $item) {
            $qty = (float) $item['quantity'];
            $price = (float) $item['unit_price'];
            $amt = round($qty * $price, 2);
            $subtotal += $amt;
            $cleanItems[] = [
                'description' => $item['description'],
                'quantity' => $qty,
                'unit_price' => $price,
                'amount' => $amt,
            ];
        }
        $tax = round((float) ($request->tax ?? 0), 2);
        $total = round($subtotal + $tax, 2);
        if ($total <= 0 || $total > 10000000) {
            return response()->json(['success' => false, 'message' => 'Invoice total must be between 0.01 and 10,000,000.'], 422);
        }

        $invoiceId = DB::transaction(function () use ($request, $employerUserId, $subtotal, $tax, $total, $cleanItems) {
            do {
                $number = 'INV-' . date('Y') . '-' . strtoupper(\Illuminate\Support\Str::random(8));
            } while (DB::table('invoices')->where('invoice_number', $number)->exists());
            $id = DB::table('invoices')->insertGetId([
                'invoice_number' => $number,
                'hiring_request_id' => $request->hiring_request_id,
                'employer_user_id' => $employerUserId,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $total,
                'status' => 'draft',
                'due_date' => $request->due_date,
                'notes' => $request->notes,
                'created_by_admin_id' => Auth::guard('admin')->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($cleanItems as $ci) {
                DB::table('invoice_items')->insert(array_merge($ci, [
                    'invoice_id' => $id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }

            return $id;
        });

        return response()->json([
            'message' => 'Invoice created successfully.',
            'invoice' => DB::table('invoices')->find($invoiceId),
            'items' => DB::table('invoice_items')->where('invoice_id', $invoiceId)->get(),
        ], 201);
    }

    private function transition($id, string $to)
    {
        $invoice = Invoice::find($id);
        if (!$invoice) {
            return [null, response()->json(['success' => false, 'message' => 'Invoice not found.'], 404)];
        }
        if (!$invoice->canTransitionTo($to)) {
            return [null, response()->json([
                'success' => false,
                'message' => "Invoice cannot move from {$invoice->status} to {$to}.",
            ], 422)];
        }
        return [$invoice, null];
    }

    public function send($id)
    {
        [$invoice, $error] = $this->transition($id, 'sent');
        if ($error) {
            return $error;
        }

        DB::table('invoices')->where('id', $id)->update([
            'status' => 'sent',
            'updated_at' => now(),
        ]);

        $employer = User::find($invoice->employer_user_id);
        if ($employer && $employer->email) {
            try {
                $frontendUrl = frontendUrl();
                Mail::to($employer->email)->send(new MustafizNotificationMail(
                    'Invoice ' . $invoice->invoice_number . ' from Mustafiz Foundation',
                    'New Invoice Issued',
                    ['An invoice has been issued for your account. Please review it in your Employer dashboard.'],
                    $employer->name ?: 'there',
                    [
                        'Invoice #' => $invoice->invoice_number,
                        'Total' => '$' . number_format((float) $invoice->total, 2),
                        'Due Date' => $invoice->due_date ?: 'Upon receipt',
                        'Status' => 'Sent',
                    ],
                    'View Invoices',
                    $frontendUrl . '/employer/invoices'
                ));
            } catch (\Throwable $e) {
                Log::warning('Invoice send mail failed: ' . $e->getMessage());
            }
        }

        return response()->json(['message' => 'Invoice sent to employer.']);
    }

    public function markPaid($id)
    {
        [$invoice, $error] = $this->transition($id, 'paid');
        if ($error) {
            return $error;
        }

        DB::table('invoices')->where('id', $id)->update([
            'status' => 'paid',
            'paid_at' => now(),
            'updated_at' => now(),
        ]);

        $employer = User::find($invoice->employer_user_id);
        if ($employer && $employer->email) {
            try {
                $frontendUrl = frontendUrl();
                Mail::to($employer->email)->send(new MustafizNotificationMail(
                    'Payment receipt: ' . $invoice->invoice_number,
                    'Invoice Marked Paid',
                    ['Thank you! Your invoice has been recorded as paid.'],
                    $employer->name ?: 'there',
                    [
                        'Invoice #' => $invoice->invoice_number,
                        'Amount Paid' => '$' . number_format((float) $invoice->total, 2),
                        'Status' => 'Paid',
                    ],
                    'View Receipt',
                    $frontendUrl . '/employer/invoices'
                ));
            } catch (\Throwable $e) {
                Log::warning('Invoice paid mail failed: ' . $e->getMessage());
            }
        }

        return response()->json(['message' => 'Invoice marked as paid.']);
    }

    public function cancel($id)
    {
        [$invoice, $error] = $this->transition($id, 'cancelled');
        if ($error) {
            return $error;
        }
        DB::table('invoices')->where('id', $id)->update([
            'status' => 'cancelled',
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Invoice cancelled.']);
    }

    public function destroy($id)
    {
        $invoice = DB::table('invoices')->find($id);
        if (!$invoice) {
            return response()->json(['message' => 'Invoice not found.'], 404);
        }

        if (!in_array($invoice->status, ['draft', 'cancelled'], true)) {
            return response()->json(['success' => false, 'message' => 'Only draft or cancelled invoices can be deleted.'], 422);
        }

        DB::transaction(function () use ($id) {
            DB::table('invoice_items')->where('invoice_id', $id)->delete();
            DB::table('invoices')->where('id', $id)->delete();
        });

        Log::info('Invoice deleted by admin (audit)', [
            'admin_id' => Auth::guard('admin')->id(),
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'status' => $invoice->status,
            'total' => $invoice->total,
        ]);

        return response()->json([
            'message' => 'Invoice ' . $invoice->invoice_number . ' deleted.',
        ]);
    }
}
