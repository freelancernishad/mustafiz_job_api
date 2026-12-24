<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AllowedOrigin;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Cache;

class AllowedOriginController extends Controller
{
    /**
     * Display a listing of the allowed origins.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        // Retrieve all allowed origins from the database
        $origins = AllowedOrigin::all();

        return response()->json($origins);
    }

    /**
     * Create a new allowed origin.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        // Validate the incoming request data
        $request->validate([
            'origin_url' => ['bail', 'required', 'string', 'url', 'unique:allowed_origins,origin_url', $this->originRule()],
        ]);

        $origin = AllowedOrigin::create([
            'origin_url' => rtrim($request->origin_url, '/'),
        ]);
        Cache::forget('allowed_origins_list');

        return response()->json($origin, 201);
    }

    /**
     * Update an existing allowed origin.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        // Validate the incoming request data
        $request->validate([
            'origin_url' => ['bail', 'required', 'string', 'url', 'unique:allowed_origins,origin_url,' . $id, $this->originRule()],
        ]);

        // Find the allowed origin by ID
        $origin = AllowedOrigin::findOrFail($id);

        // Update the allowed origin
        $origin->update([
            'origin_url' => rtrim($request->origin_url, '/'),
        ]);
        Cache::forget('allowed_origins_list');

        return response()->json($origin);
    }

    /**
     * Delete an allowed origin.
     *
     * @param int $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        // Find the allowed origin by ID
        $origin = AllowedOrigin::findOrFail($id);

        // Delete the allowed origin
        $origin->delete();
        Cache::forget('allowed_origins_list');

        return response()->json(['success' => true, 'message' => 'Origin deleted successfully.']);
    }

    /** An Origin header is scheme://host[:port] — paths/queries never match. */
    private function originRule(): \Closure
    {
        return function ($attribute, $value, $fail) {
            $parts = parse_url((string) $value);
            if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || empty($parts['host'])
                || !empty($parts['path']) && $parts['path'] !== '/'
                || !empty($parts['query']) || !empty($parts['fragment'])
                || !empty($parts['user']) || !empty($parts['pass'])) {
                $fail('The origin must be in the form https://example.com with no path or query.');
            }
        };
    }
}
