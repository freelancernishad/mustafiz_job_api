<?php

namespace App\Http\Controllers\Api\Admin\Package;

use App\Models\Package;
use App\Models\PackageDiscount;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AdminPackageController extends Controller
{
    /**
     * Show a list of all packages.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        // Fetch all packages with their discounts
        $packages = Package::with('discounts')->get();

        return response()->json($packages);
    }

    /**
     * Show a single package's details.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $package = Package::with('discounts')->find($id);

        if (!$package) {
            return response()->json(['message' => 'Package not found'], 404);
        }

        return response()->json($package);
    }

    /**
     * Create a new package with discounts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $rules =  [
            'name' => 'required|string|max:255',
            'description' => 'required|string',
            'price' => 'required|numeric|min:0|max:99999999',
            'duration_days' => 'nullable|integer|min:1',
            'features' => 'required|array|max:100',
            'type' => 'nullable|in:public,private',
            'index_no' => 'nullable|integer|min:0',
            'discounts' => 'nullable|array',
            'discounts.*.duration_months' => 'required_with:discounts|integer|min:1',
            'discounts.*.discount_rate' => 'required_with:discounts|numeric|min:0|max:100',
        ];

        $validationResponse = validateRequest($request->all(), $rules);
        if ($validationResponse) {
            return $validationResponse; // Return if validation fails
        }

        // Create the package
        $data = $request->only(['name', 'description', 'price', 'duration_days', 'features', 'type', 'index_no']);
        $data['duration_days'] = $data['duration_days'] ?? 30;
        $data['type'] = $data['type'] ?? 'public';
        $package = Package::create($data);

        // Handle discounts
        if ($request->has('discounts')) {
            foreach ($request->discounts as $discount) {
                $package->discounts()->create([
                    'duration_months' => $discount['duration_months'],
                    'discount_rate' => $discount['discount_rate'],
                ]);
            }
        }

        return response()->json($package->load('discounts'), 201);
    }

    /**
     * Update an existing package and its discounts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $package = Package::find($id);

        if (!$package) {
            return response()->json(['message' => 'Package not found'], 404);
        }

        $rules = [
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'price' => 'nullable|numeric|min:0|max:99999999',
            'duration_days' => 'nullable|integer|min:1',
            'features' => 'nullable|array|max:100',
            'type' => 'nullable|in:public,private',
            'index_no' => 'nullable|integer|min:0',
            'discounts' => 'nullable|array',
            'discounts.*.id' => 'nullable|integer|exists:package_discounts,id',
            'discounts.*.duration_months' => 'required_with:discounts|integer|min:1',
            'discounts.*.discount_rate' => 'required_with:discounts|numeric|min:0|max:100',
        ];

        $validationResponse = validateRequest($request->all(), $rules);
        if ($validationResponse) {
            return $validationResponse; // Return if validation fails
        }

        // Update package
        $data = $request->only(['name', 'description', 'price', 'duration_days', 'features', 'type', 'index_no']);
        $package->update(array_filter($data, fn ($value) => !is_null($value)));

        // Update discounts
        if ($request->has('discounts')) {
            foreach ($request->discounts as $discount) {
                $discountData = [
                    'duration_months' => $discount['duration_months'],
                    'discount_rate' => $discount['discount_rate'],
                ];
                if (isset($discount['id'])) {
                    $existingDiscount = $package->discounts()->find($discount['id']);
                    if ($existingDiscount) {
                        $existingDiscount->update($discountData);
                    }
                } else {
                    $package->discounts()->create($discountData);
                }
            }
        }

        return response()->json($package->load('discounts'));
    }

    /**
     * Delete a package and its discounts.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $package = Package::find($id);

        if (!$package) {
            return response()->json(['message' => 'Package not found'], 404);
        }

        if (\App\Models\UserPackage::where('package_id', $package->id)->exists()
            || \App\Models\Payment::where('payable_type', 'App\\Models\\Package')->where('payable_id', $package->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Package has purchases/payments and cannot be deleted. Mark it private instead.'], 422);
        }
        $package->discounts()->delete();
        $package->delete();

        return response()->json(['message' => 'Package deleted successfully']);
    }
}
