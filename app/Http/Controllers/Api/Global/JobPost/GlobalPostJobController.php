<?php

namespace App\Http\Controllers\Api\Global\JobPost;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PostJob;

class GlobalPostJobController extends Controller
{
    // Global list with filtering
    public function index(Request $request)
    {
        $query = PostJob::query()->withCount('jobApplications')->where('status', 'open');

        $search = $request->input('q') ?: $request->input('search') ?: $request->input('title');
        if ($search) {
            $term = '%' . escapeLike((string) $search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('title', 'like', $term)
                  ->orWhere('category', 'like', $term)
                  ->orWhere('location', 'like', $term);
            });
        }

        // Filter by location
        if ($request->filled('location')) {
            $query->where('location', 'like', '%' . escapeLike((string) $request->location) . '%');
        }

        // Filter by multiple categories (supports both array and comma-separated string)
        if ($request->filled('categories')) {
            $rawCategories = $request->input('categories');
            $categories = is_array($rawCategories)
                ? $rawCategories
                : array_filter(array_map('trim', explode(',', (string) $rawCategories)));

            if (!empty($categories)) {
                $query->where(function ($q) use ($categories) {
                    foreach ($categories as $category) {
                        $trimmed = trim((string) $category);
                        if ($trimmed === '') {
                            continue;
                        }
                        $q->orWhere('category', $trimmed)
                          ->orWhere('category', 'like', '%' . escapeLike($trimmed) . '%');
                    }
                });
            }
        }

        // Filter by multiple job types/models (supports both array and comma-separated string)
        if ($request->filled('types')) {
            $rawTypes = $request->input('types');
            $types = is_array($rawTypes)
                ? $rawTypes
                : array_filter(array_map('trim', explode(',', (string) $rawTypes)));

            if (!empty($types)) {
                $query->whereIn('model', $types);
            }
        }

        // Filter by experience
        if ($request->filled('experience')) {
            $query->where('experience', 'like', '%' . escapeLike((string) $request->experience) . '%');
        }

        // Salary range
        if ($request->filled('min_salary')) {
            $query->where('min_salary', '>=', $request->min_salary);
        }

        if ($request->filled('max_salary')) {
            $query->where('max_salary', '<=', $request->max_salary);
        }

        // Sorting
        switch ($request->input('sort', 'latest')) {
            case 'salary_desc':
                $query->orderByRaw('CAST(max_salary AS DECIMAL(10,2)) DESC');
                break;
            case 'salary_asc':
                $query->orderByRaw('CAST(min_salary AS DECIMAL(10,2)) ASC');
                break;
            case 'title_asc':
                $query->orderBy('title', 'asc');
                break;
            case 'latest':
            default:
                $query->latest();
                break;
        }

$perPage = clampedPerPage($request->input('per_page'), 10);

        return response()->json(
            $query->paginate($perPage)
        );
    }

    // Global single view
    public function show($id)
    {
        $job = PostJob::withCount('jobApplications')->where('id', $id)
            ->where('status', 'open') // Ensure only open jobs are shown
            ->firstOrFail();

        return response()->json($job);
    }
}
