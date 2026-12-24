<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'type', 'value', 'valid_from', 'valid_until', 'is_active', 'usage_limit'
    ];



    // Relationship with coupon associations (many-to-many)
    public function associations()
    {
        return $this->hasMany(CouponAssociation::class);
    }

    /**
     * Get all the usages of this coupon.
     */
    public function usages()
    {
        return $this->hasMany(CouponUsage::class);
    }

    /**
     * Check if the coupon is valid.
     */
    public function isValid()
    {
        $now = now();

        if (!$this->is_active) {
            return false;
        }
        if ($this->valid_from && $this->valid_from > $now) {
            return false;
        }
        if ($this->valid_until && $this->valid_until < $now) {
            return false;
        }
        return !$this->hasUsageLimit();
    }

    /**
     * Check if coupon usage limit is exceeded.
     */
    public function hasUsageLimit()
    {
        return $this->usage_limit && $this->usages()->count() >= $this->usage_limit;
    }

    /**
     * Get the discount amount based on the coupon type.
     */
    public function getDiscountAmount($amount)
    {
        if ($this->type == 'percentage') {
            $pct = max(0, min(100, (float) $this->value));
            return ($pct / 100) * $amount;
        }

        return max(0, min((float) $this->value, (float) $amount));
    }
}
