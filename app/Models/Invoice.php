<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected $fillable = [
        'invoice_number', 'hiring_request_id', 'employer_user_id',
        'subtotal', 'tax', 'total', 'status', 'due_date', 'paid_at',
        'payment_reference', 'notes', 'created_by_admin_id',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'due_date' => 'date',
        'paid_at' => 'datetime',
    ];

    /** Allowed status transitions (#31). paid/cancelled are terminal. */
    public const TRANSITIONS = [
        'draft' => ['sent', 'cancelled'],
        'sent' => ['paid', 'overdue', 'cancelled'],
        'overdue' => ['paid', 'cancelled'],
        'paid' => [],
        'cancelled' => [],
    ];

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function employer()
    {
        return $this->belongsTo(User::class, 'employer_user_id');
    }

    public function hiringRequest()
    {
        return $this->belongsTo(HiringRequest::class);
    }
}
