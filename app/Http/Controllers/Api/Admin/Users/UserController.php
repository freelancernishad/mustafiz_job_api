<?php

namespace App\Http\Controllers\Api\Admin\Users;

use App\Models\User;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    // List users with optional search
    public function index(Request $request)
    {
        $query = User::query();

        // Apply search filter
        if ($request->has('search')) {
            $search = '%' . escapeLike((string) $request->input('search')) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', $search)
                  ->orWhere('id', 'LIKE', $search)
                  ->orWhere('email', 'LIKE', $search);
            });
        }

        // Set dynamic pagination
        $perPage = clampedPerPage($request->input('per_page'), 10);
        $users = $query->paginate($perPage);

        return response()->json($users);
    }




    public function store(Request $request)
    {

        // Define validation rules
        $rules =  [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'phone_number' => 'nullable|string|max:30',
            'active_profile' => 'nullable|in:JobSeeker,Employer',
        ];
        $validationResponse = validateRequest($request->all(), $rules);
        if ($validationResponse) {
            return $validationResponse; // Return if validation fails
        }



        // Create the user
        $user = new User([
            'name' => $request->name,
            'email' => $request->email,
            'phone_number' => $request->phone_number,
            'active_profile' => $request->active_profile ?? 'JobSeeker',
            'password' => Hash::make($request->password),
        ]);
        $user->email_verified_at = now();
        $user->save();
        if ($user->active_profile === 'Employer') {
            $user->employer()->firstOrCreate(['user_id' => $user->id], ['company_name' => $user->name]);
        } else {
            $user->jobSeeker()->firstOrCreate(['user_id' => $user->id], ['join_date' => now()->toDateString()]);
        }

        return response()->json($user, 201);
    }


    // Show user details
    public function show(User $user)
    {
        return response()->json($user);
    }

    // Update a user
    public function update(Request $request, User $user)
    {
        $rules = [
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|string|email|max:255|unique:users,email,' . $user->id,
            'password' => 'sometimes|string|min:8',
        ];

        $validationResponse = validateRequest($request->all(), $rules);
        if ($validationResponse) {
            return $validationResponse; // Return if validation fails
        }



        // Prepare the data array for update
        $data = array_filter($request->only(['name', 'email']), fn ($v) => $v !== null);
        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
            $user->tokens_valid_after = now()->addSecond();
        }
        $user->fill($data);
        $user->save();

        return response()->json($user);
    }

    // Delete a user
    public function destroy(User $user)
    {
        if (\App\Models\Payment::where('user_id', $user->id)->exists()
            || \App\Models\UserPackage::where('user_id', $user->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'User has payments/packages and cannot be deleted.'], 422);
        }
        $user->delete();

        return response()->json(['message' => 'User deleted successfully']);
    }
}
