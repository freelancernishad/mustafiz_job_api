<?php
namespace App\Http\Controllers\Api\Admin\Employer;

use App\Models\Employer;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;

class EmployerController extends Controller
{
    // List Employers with optional pagination
    public function index(Request $request)
    {
        $request->validate([
            'per_page' => 'nullable|integer|min:1',
        ]);

        $perPage = clampedPerPage($request->input('per_page'), 10);

        $query = Employer::with('user')->latest();
        if ($request->filled('search')) {
            $term = '%' . escapeLike((string) $request->input('search')) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('company_name', 'like', $term)
                  ->orWhere('industry', 'like', $term)
                  ->orWhere('business_location', 'like', $term)
                  ->orWhereHas('user', function ($u) use ($term) {
                      $u->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone_number', 'like', $term);
                  });
            });
        }
        $employers = $query->paginate($perPage);

        return response()->json($employers, 200);
    }

    // Show a specific Employer
    public function show($id)
    {
        $employer = Employer::with(['user', 'hiringRequests'])->findOrFail($id);

        return response()->json($employer, 200);
    }

    // Store a new Employer
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|exists:users,id|unique:employers,user_id',
            'company_name' => 'required|string',
            'industry' => 'nullable|string',
            'website' => 'nullable|url',
            'company_size' => 'nullable|string',
            'business_location' => 'nullable|string',
            'years_in_operation' => 'nullable|integer',
            'company_description' => 'nullable|string',
            'social_links' => 'nullable',
            'designation' => 'nullable|string',
            'bio' => 'nullable|string',
            'preferred_contact_time' => 'nullable|string',
            'preferred_contact_via' => 'nullable|string',
            'hired_before' => 'nullable|boolean',
            'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        unset($data['profile_picture']);
        if (isset($data['social_links']) && is_string($data['social_links'])) {
            $decoded = json_decode($data['social_links'], true);
            $data['social_links'] = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $data['social_links'])));
        }

        $employer = Employer::create($data);

        if ($request->hasFile('profile_picture') && $employer->user) {
            $employer->user->saveProfilePicture($request->file('profile_picture'));
        }

        return response()->json([
            'message' => 'Employer created successfully.',
            'employer' => $employer
        ], 201);
    }

    // Update an existing Employer
    public function update(Request $request, $id)
    {
        $employer = Employer::findOrFail($id);

        $validator = Validator::make($request->all(), [
            // User-related fields
            'name' => 'sometimes|required|string',
            'country' => 'nullable|string',
            'state' => 'nullable|string',
            'city' => 'nullable|string',
            'region' => 'nullable|string',
            'street_address' => 'nullable|string',
            'zip_code' => 'nullable|string',

            // Employer-related fields
            'company_name' => 'sometimes|required|string',
            'industry' => 'nullable|string',
            'website' => 'nullable|url',
            'company_size' => 'nullable|string',
            'business_location' => 'nullable|string',
            'years_in_operation' => 'nullable|integer',
            'company_description' => 'nullable|string',
            'social_links' => 'nullable',
            'designation' => 'nullable|string',
            'bio' => 'nullable|string',
            'preferred_contact_time' => 'nullable|string',
            'preferred_contact_via' => 'nullable|string',
            'hired_before' => 'nullable|boolean',
            'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $validated = $validator->validated();
        $userData = array_filter(array_intersect_key($validated, array_flip(['name', 'country', 'state', 'city', 'region', 'street_address', 'zip_code'])), fn ($v) => $v !== null);
        $employerData = array_filter(array_diff_key($validated, array_flip(['name', 'country', 'state', 'city', 'region', 'street_address', 'zip_code', 'profile_picture'])), fn ($v) => $v !== null);
        if (isset($employerData['social_links']) && is_string($employerData['social_links'])) {
            $decoded = json_decode($employerData['social_links'], true);
            $employerData['social_links'] = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $employerData['social_links'])));
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($employer, $employerData, $userData) {
            if ($employerData) {
                $employer->update($employerData);
            }
            if ($employer->user && $userData) {
                $employer->user->update($userData);
            }
        });

        if ($request->hasFile('profile_picture') && $employer->user) {
            $employer->user->saveProfilePicture($request->file('profile_picture'));
        }

        return response()->json([
            'message' => 'Employer profile updated successfully.',
            'employer' => $employer->load('user')
        ]);
    }


    // Delete an Employer
    public function destroy($id)
    {
        $employer = Employer::findOrFail($id);

        $employer->delete();

        return response()->json([
            'success' => true,
            'message' => 'Employer profile deleted successfully.'
        ]);
    }
}
