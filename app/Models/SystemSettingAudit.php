<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Audit trail for system-settings changes. Stores WHO changed WHICH key
 * and how (set/clear) — never the value, secret or otherwise.
 */
class SystemSettingAudit extends Model
{
    protected $fillable = ['admin_id', 'key', 'action'];

    public function admin()
    {
        return $this->belongsTo(Admin::class);
    }
}
