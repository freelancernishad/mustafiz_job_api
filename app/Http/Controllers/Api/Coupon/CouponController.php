<?php

namespace App\Http\Controllers\Api\Coupon;

use App\Models\Coupon;
use Illuminate\Http\Request;
use App\Models\CouponAssociation;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class CouponController extends Controller
{
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required|' : 'sometimes|';
        return [
            'code' => $req . 'string|max:100' . ($creating ? '|unique:coupons,code' : ''),
            'type' => $req . 'string|in:percentage,flat',
            // Percentage coupons are capped at 100 (#15); flat value is
            // additionally capped at the order amount when applied.
            'value' => $req . 'numeric|min:0|max:1000000',
            'valid_from' => 'nullable|date',
            'valid_until' => 'nullable|date|after_or_equal:valid_from',
            'usage_limit' => 'nullable|integer|min:1',
            'is_active' => 'sometimes|boolean',
            'associations' => 'nullable|array|max:100',
            'associations.*.item_id' => 'required_with:associations|integer|min:1',
            'associations.*.item_type' => 'required_with:associations|in:user,package',
        ];
    }

    private function valueError(array $data, ?Coupon $existing = null)
    {
        $type = $data['type'] ?? $existing?->type;
        $value = $data['value'] ?? $existing?->value;
        if ($type === 'percentage' && $value !== null && (float) $value > 100) {
            return response()->json([
                'success' => false,
                'message' => 'Percentage coupon value cannot exceed 100.',
                'errors' => ['value' => ['Percentage coupon value cannot exceed 100.']],
            ], 422);
        }
        return null;
    }

    private function syncAssociations(Coupon $coupon, ?array $associations): void
    {
        if ($associations === null) {
            return;
        }
        CouponAssociation::where('coupon_id', $coupon->id)->delete();
        foreach ($associations as $association) {
            CouponAssociation::create([
                'coupon_id' => $coupon->id,
                'item_id' => $association['item_id'],
                'item_type' => $association['item_type'],
            ]);
        }
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), $this->rules(true));
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        if ($error = $this->valueError($data)) {
            return $error;
        }

        $associations = $data['associations'] ?? null;
        unset($data['associations']);
        $data['is_active'] = $data['is_active'] ?? true;

        $coupon = Coupon::create($data);
        $this->syncAssociations($coupon, $associations);

        return response()->json([
            'success' => true,
            'message' => 'Coupon created successfully',
            'coupon' => $coupon->load('associations'),
        ], 201);
    }

    public function index(Request $request)
    {
        $coupons = Coupon::with('associations')
            ->paginate(clampedPerPage($request->input('per_page'), 10));
        return response()->json($coupons, 200);
    }

    public function update(Request $request, $id)
    {
        $coupon = Coupon::findOrFail($id);

        $rules = $this->rules(false);
        $rules['code'] = 'sometimes|string|max:100|unique:coupons,code,' . $id;
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        if ($error = $this->valueError($data, $coupon)) {
            return $error;
        }

        $associations = $data['associations'] ?? null;
        unset($data['associations']);
        $coupon->update($data);
        $this->syncAssociations($coupon, $associations);

        return response()->json([
            'success' => true,
            'message' => 'Coupon updated successfully',
            'coupon' => $coupon->fresh()->load('associations'),
        ], 200);
    }

    public function destroy($id)
    {
        $coupon = Coupon::findOrFail($id);
        CouponAssociation::where('coupon_id', $id)->delete();
        $coupon->delete();

        return response()->json(['success' => true, 'message' => 'Coupon deleted successfully'], 200);
    }

    /**
     * Shared validation for apply/check. The authenticated user is taken
     * from the token — a client-supplied user_id is never trusted.
     * Returns [errorResponse|null, coupon|null, discount, finalAmount].
     */
    private function evaluate(Request $request, float $amount): array
    {
        $code = $request->input('coupon_code') ?? $request->input('code');
        $coupon = $code ? Coupon::where('code', $code)->first() : null;

        if (!$coupon || !$coupon->isValid()) {
            return [response()->json(['success' => false, 'message' => 'Coupon is invalid, expired, or its usage limit has been reached.'], 400), null, 0, $amount];
        }

        // No associations = general coupon. With associations, the
        // authenticated user or the package being bought must match.
        if ($coupon->associations()->exists()) {
            $userId = Auth::guard('user')->id();
            $packageId = $request->input('package_id') ?? $request->input('item_id');
            $matches = $coupon->associations()
                ->where(function ($q) use ($userId, $packageId) {
                    if ($userId) {
                        $q->orWhere(fn ($w) => $w->where('item_type', 'user')->where('item_id', $userId));
                    }
                    if ($packageId) {
                        $q->orWhere(fn ($w) => $w->where('item_type', 'package')->where('item_id', (int) $packageId));
                    }
                })
                ->exists();
            if (!$matches) {
                return [response()->json(['success' => false, 'message' => 'Coupon is not valid for this purchase.'], 400), null, 0, $amount];
            }
        }

        $discount = round($coupon->getDiscountAmount($amount), 2);
        $final = round(max(0, $amount - $discount), 2);

        return [null, $coupon, $discount, $final];
    }

    /**
     * Quote a coupon against an amount. Usage is recorded only when the
     * payment actually succeeds (Stripe webhook), not here (#15).
     */
    public function apply(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'coupon_code' => 'required|string|max:100',
            'order_total' => 'required|numeric|min:0|max:99999999',
            'package_id' => 'nullable|integer|exists:packages,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        [$error, $coupon, $discount, $final] = $this->evaluate($request, (float) $request->order_total);
        if ($error) {
            return $error;
        }

        return response()->json([
            'success' => true,
            'message' => 'Coupon applied successfully',
            'coupon_id' => $coupon->id,
            'code' => $coupon->code,
            'discount' => $discount,
            'discounted_total' => $final,
        ]);
    }

    public function checkCoupon(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'coupon_code' => 'required|string|max:100',
            'package_id' => 'nullable|integer|exists:packages,id',
            'item_id' => 'nullable|integer',
            'product_amount' => 'required|numeric|min:0|max:99999999',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        [$error, $coupon, $discount, $final] = $this->evaluate($request, (float) $request->product_amount);
        if ($error) {
            return $error;
        }

        return response()->json([
            'success' => true,
            'message' => 'Coupon is valid.',
            'id' => $coupon->id,
            'code' => $coupon->code,
            'type' => $coupon->type,
            'value' => $coupon->value,
            'product_amount' => (float) $request->product_amount,
            'discount' => $coupon->type === 'percentage' ? $coupon->value . '%' : $coupon->value,
            'discounted_amount' => $discount,
            'final_amount' => $final,
        ], 200);
    }
}
