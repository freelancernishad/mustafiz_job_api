<?php

namespace App\Http\Controllers\Api\Admin\Package;

use App\Http\Controllers\Controller;
use App\Models\UserPackage;
use Illuminate\Http\Request;

class AdminPurchasedHistoryController extends Controller
{
    /**
     * Get all purchased package history with related data.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAllHistory(Request $request)
    {
        // Retrieve the search query
        $searchQuery = $request->input('search');

        // Query with filters
        $query = UserPackage::with([
            'user:id,name',          // Load only 'id' and 'name' of the user
            'package:id,name,price', // Load only 'id', 'name', and 'price' of the package
        ]);

        // Apply global search if search query is provided
        if ($searchQuery) {
            $query->where(function ($q) use ($searchQuery) {
                $q->whereHas('user', function ($userQuery) use ($searchQuery) {
                    $userQuery->where('name', 'like', '%' . escapeLike((string) $searchQuery) . '%');
                })
                ->orWhereHas('package', function ($packageQuery) use ($searchQuery) {
                    $packageQuery->where('name', 'like', '%' . escapeLike((string) $searchQuery) . '%');
                })
                ->orWhere('id', 'like', '%' . escapeLike((string) $searchQuery) . '%') // Search by UserPackage ID
                ->orWhere('started_at', 'like', '%' . escapeLike((string) $searchQuery) . '%') // Search by started_at
                ->orWhere('ends_at', 'like', '%' . escapeLike((string) $searchQuery) . '%');   // Search by ends_at
            });
        }

        // Execute the query and get results
        $userPackages = $query->latest()->limit(clampedPerPage($request->input('per_page'), 50))->get();

        // Hide 'discounts' and 'discounted_price' from the package relationship
        $userPackages->each(function ($userPackage) {
            $userPackage->package?->makeHidden(['discounts', 'discounted_price']);
        });

        // Return the result as a JSON response
        return response()->json($userPackages);
    }



    /**
     * Get a single purchased package history by user_package_id with related data.
     *
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function getSingleHistory($id)
    {
        // Retrieve a single purchased package with related data
        $userPackage = UserPackage::with([
            'user',                      // Load the user relationship
            'package:id,name,price',     // Load the package relationship with specific fields
            'addons' => function ($query) {  // Limit the fields loaded for the addons
                $query->select('id', 'user_id', 'package_id', 'addon_id', 'purchase_id'); // Select only 'id', 'addon_name', 'price' for the addon
            },
            'addons.addon' => function ($query) {  // Limit the fields loaded for the addon details
                $query->select('id', 'addon_name', 'price'); // Select only 'id', 'addon_name', 'price' for the addon details
            }
        ])->find($id);

        if (!$userPackage) {
            return response()->json(['success' => false, 'message' => 'Package history not found'], 404);
        }
        $userPackage->package?->makeHidden(['discounts', 'discounted_price', 'features']);

        // Return the result as a JSON response
        return response()->json($userPackage);
    }

}
