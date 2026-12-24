<?php

namespace App\Http\Controllers\Api\User\Package;

use App\Models\Coupon;
use App\Models\Package;
use App\Models\UserPackage;
use Illuminate\Http\Request;
use App\Models\UserPackageAddon;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use App\Models\CustomPackageRequest;
use Illuminate\Support\Facades\Validator;

class UserPackageController extends Controller
{
    /**
     * Get a list of packages with features and applicable discount based on duration (months).
     *
     * @param  Request  $request
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        // Get the list of all packages with features, discount rate, and discounted price
        $packages = Package::public()->with('discounts')->get()->makeHidden(['discounts']);

        // Return the list of packages with calculated discount details
        return response()->json($packages);
    }

    /**
     * Get a single package's details.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        // Find the package by ID
        $package = Package::public()->with('discounts')->find($id);

        if (!$package) {
            return response()->json(['success' => false, 'message' => 'Package not found'], 404);
        }
        $package->makeHidden(['discounts']);

        // Return the package details with calculated discount rate and discounted price
        return response()->json($package);
    }





    public function packagePurchase(Request $request)
    {
        // Validation rules
        $validator = Validator::make($request->all(), [
            'business_name' => 'nullable|string',
            'currency' => 'nullable|string|in:USD,EUR,GBP',
            'payable_type' => 'nullable|string|in:Package',
            'package_id' => 'nullable|integer|exists:packages,id',
            'coupon_code' => 'nullable|string|max:100',
            'payable_id' => 'required_without:package_id|nullable|exists:packages,id',
            'addon_ids' => 'nullable|array',
            'addon_ids.*' => 'exists:package_addons,id',
            'coupon_id' => 'nullable|exists:coupons,id',
            'success_url' => 'nullable|url',
            'cancel_url' => 'nullable|url',
            'discount_months' => 'nullable|integer|min:1|max:36',
            'is_recurring' => 'nullable|boolean', // Flag for recurring payments
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $validator->errors()], 422);
        }

        // Extract validated data
        $userId = \Illuminate\Support\Facades\Auth::guard('user')->id();
        $currency = $request->currency ?? 'USD';
        $business_name = $request->business_name ?? '';
        $payableType = 'Package';
        $payableId = $request->payable_id ?? $request->package_id;
        $addonIds = $request->addon_ids ?? [];
        $couponId = $request->coupon_id ?? null;
        $discountMonths = max(1, (int) ($request->discount_months ?? 1));
        $successUrl = $request->success_url;
        $cancelUrl = $request->cancel_url;
        $isRecurring = $request->boolean('is_recurring', true);

        // Retrieve package and ensure it's valid
        $package = Package::find($payableId);
        if (!$package) {
            return response()->json(['error' => 'Package not found'], 404);
        }

        // Check if the package is private
        if ($package->type === 'private') {
            $isAssigned = CustomPackageRequest::where('package_id', $package->id)
                ->where('user_id', $userId)
                ->exists();

            if (!$isAssigned) {
                return response()->json(['error' => 'You do not have permission to purchase this package.'], 403);
            }
        }

        // Amount is computed server-side inside the Stripe helper (#4/#27).
        if ($package->calculateDiscountedPrice($discountMonths) <= 0) {
            return response()->json(['success' => false, 'message' => 'Payment amount must be greater than zero'], 400);
        }

        // Call createStripeCheckoutSession to handle the payment
        try {
            $paymentResult = createStripeCheckoutSession([
                'user_id' => $userId,
                'business_name' => $business_name,
                'payable_type' => $payableType,
                'payable_id' => $payableId,
                'addon_ids' => $addonIds,
                'coupon_id' => $couponId,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'discount_months' => $discountMonths,
                'coupon_code' => $request->coupon_code,
                'is_recurring' => $isRecurring, // Pass the recurring flag
            ]);

            return $paymentResult;

        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Payment processing failed.'], 500);
        }
    }

    function packageInvoice($id) {




        // Retrieve the UserPackage with related data
        $userPackage = UserPackage::with([
           'user',
            'package:id,name,price,features',     // Load the package relationship with specific fields
            'addons' => function ($query) {  // Limit the fields loaded for the addons
                $query->select('id', 'user_id', 'package_id', 'addon_id', 'purchase_id');
            },
            'addons.addon' => function ($query) {  // Limit the fields loaded for the addon details
                $query->select('id', 'addon_name', 'price');
            }
        ])->where('user_id', \Illuminate\Support\Facades\Auth::guard('user')->id())->find($id);

        // Check if the UserPackage exists
        if (!$userPackage) {
            return response()->json(['message' => 'Package history not found'], 404);
        }

        // Hide unnecessary fields from the package
        $userPackage->package?->makeHidden(['discounts', 'discounted_price']);

        $data = $userPackage;
       //  return response()->json($data);





             // Prepare the HTML content
             $htmlView = view('Invoice.invoice', compact('data'))->render();

             // Header and footer (if any, set here)
             $header = null;
             $footer = null;

             // File name
             $filename = "Invoice-$data->id.pdf";

             $pdf = generatePdf($htmlView, $header, $footer, $filename, 'A4', true);
             return response($pdf, 200, [
                 'Content-Type' => 'application/pdf',
                 'Content-Disposition' => 'attachment; filename="' . $filename . '"',
             ]);
   }



}
