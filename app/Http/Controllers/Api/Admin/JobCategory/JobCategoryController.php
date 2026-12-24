<?php

namespace App\Http\Controllers\Api\Admin\JobCategory;

use App\Http\Controllers\Controller;
use App\Models\JobCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class JobCategoryController extends Controller
{
      /**
     * Get all job categories with pagination and filtering.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Response
     */

 public function getIndustryCategories(Request $request)
{
    $isAdmin = isAdminRequest($request);

    // Base query for parent categories
    $query = JobCategory::query()
        ->withCount([
            'appliedJobs' => function ($q) {
                $q->where('status', 'approved');
            },
            'categories as children_count' => function ($q) use ($isAdmin) {
                if (!$isAdmin) {
                    $q->where('status', 'active');
                }
            },
        ])
        ->with(['categories' => function ($q) use ($isAdmin) {
            if (!$isAdmin) {
                $q->where('status', 'active');
            }
        }]);

    // Filters
    if ($request->filled('name')) {
        $query->where('name', 'like', '%' . escapeLike((string) $request->name) . '%');
    }

    if (!$isAdmin) {
        $query->where('status', 'active');
    } elseif ($request->filled('status') && in_array($request->status, ['active', 'inactive'], true)) {
        $query->where('status', $request->status);
    }

    // Only fetch parent categories
    $query->whereNull('parent_id')->latest();

    // Pagination for admin, otherwise get all
    if ($isAdmin) {
        $perPage = clampedPerPage($request->input('per_page'), 100);
        $jobCategories = $query->paginate($perPage);
        $parentCollection = $jobCategories->getCollection();
    } else {
        $jobCategories = $query->get();
        $parentCollection = $jobCategories;
    }

    // Attach real open posted jobs count per subcategory (single query)
    $openJobCounts = \App\Models\PostJob::where('status', 'open')
        ->selectRaw('category, COUNT(*) as cnt')
        ->groupBy('category')
        ->pluck('cnt', 'category')
        ->toArray();

    foreach ($parentCollection as $parent) {
        foreach ($parent->categories as $child) {
            $child->open_jobs_count = (int) ($openJobCounts[$child->name] ?? 0);
        }
    }

    // Single source of truth counts matching the rendered tree (excluding orphan children)
    $parentIds = JobCategory::whereNull('parent_id')->pluck('id');
    $totalParents = $parentIds->count();
    $totalChildren = JobCategory::whereIn('parent_id', $parentIds)->count();
    $orphanCount = JobCategory::whereNotNull('parent_id')->whereNotIn('parent_id', $parentIds)->count();
    $totalActive = JobCategory::where(function ($q) use ($parentIds) {
        $q->whereNull('parent_id')->orWhereIn('parent_id', $parentIds);
    })->where('status', 'active')->count();
    $totalInactive = JobCategory::where(function ($q) use ($parentIds) {
        $q->whereNull('parent_id')->orWhereIn('parent_id', $parentIds);
    })->where('status', '!=', 'active')->count();

    return response()->json([
        'totals' => [
            'industries' => $totalParents,
            'categories' => $totalChildren,
            'total' => $totalParents + $totalChildren,
            'active' => $totalActive,
            'inactive' => $totalInactive,
            'orphans' => $orphanCount,
        ],
        'data' => $jobCategories
    ], 200);
}



    public function getJobCategories(Request $request)
    {
        $isAdmin = isAdminRequest($request);

        // Apply filters if provided
        $query = JobCategory::query()->withCount([
            'appliedJobs' => function ($query) {
                $query->where('status', 'approved'); // Only count approved applications
            }
        ]);

        // Filter by category name
        if ($request->filled('name')) {
            $query->where('name', 'like', '%' . escapeLike((string) $request->name) . '%');
        }

        // Filter by status (public dropdowns only return active categories)
        if (!$isAdmin) {
            $query->where('status', 'active');
        } elseif ($request->filled('status') && in_array($request->status, ['active', 'inactive'], true)) {
            $query->where('status', $request->status);
        }

        // Filter by parent_id if provided
        if ($request->filled('parent_id')) {
            $query->where('parent_id', $request->parent_id);
        } else {
            // Only include categories where parent_id is null
            $query->whereNull('parent_id');
        }

        // Order by latest
        $query->latest(); // Equivalent to orderBy('created_at', 'desc')

        // Check if the user is authenticated with the 'admin' guard
        if ($isAdmin) {
            $perPage = clampedPerPage($request->input('per_page'), 10);
            $jobCategories = $query->paginate($perPage);
        } else {
            $jobCategories = $query->get(); // Get all without pagination
        }

        return response()->json($jobCategories, 200);
    }




    /**
     * Create a new job category.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Response
     */
    /**
     * Create a new job category.
     */
    public function createJobCategory(Request $request)
    {
        // Validate incoming request data
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:job_categories,name',
            'parent_id' => 'nullable|exists:job_categories,id',
            'hourly_rate' => 'nullable|numeric|min:0|max:99999999',
            'status' => 'nullable|in:active,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Create job category
        $jobCategory = JobCategory::create([
            'name' => $request->name,
            'parent_id' => $request->parent_id,
            'hourly_rate' => $request->hourly_rate,
            'status' => $request->input('status', 'active'),
        ]);

        return response()->json([
            'message' => 'Job category created successfully!',
            'job_category' => $jobCategory,
        ], 201);
    }

    /**
     * Update an existing job category.
     */
    public function updateJobCategory(Request $request, $category_id)
    {
        // Support lookup by either numeric id or UUID category_id
        $jobCategory = JobCategory::where('id', $category_id)
            ->orWhere('category_id', $category_id)
            ->firstOrFail();

        // Validate incoming request data
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:job_categories,name,' . $jobCategory->id,
            'parent_id' => 'nullable|exists:job_categories,id',
            'hourly_rate' => 'nullable|numeric|min:0|max:99999999',
            'status' => 'nullable|in:active,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($request->filled('parent_id')) {
            // Parent cannot be self or a descendant (cycle, #32).
            $descendantIds = [];
            $stack = [$jobCategory->id];
            while ($stack) {
                $current = array_pop($stack);
                $descendantIds[] = $current;
                foreach (JobCategory::where('parent_id', $current)->pluck('id') as $childId) {
                    $stack[] = $childId;
                }
            }
            if (in_array((int) $request->parent_id, $descendantIds, true)) {
                return response()->json(['status' => false, 'message' => 'A category cannot be its own ancestor.'], 422);
            }
        }

        $oldName = $jobCategory->name;
        $updateData = ['name' => $request->name];
        if ($request->has('parent_id')) {
            $updateData['parent_id'] = $request->parent_id;
        }
        if ($request->has('hourly_rate')) {
            $updateData['hourly_rate'] = $request->hourly_rate;
        }
        if ($request->filled('status')) {
            $updateData['status'] = $request->status;
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($jobCategory, $updateData, $oldName) {
            $jobCategory->update($updateData);
            if ($oldName !== $updateData['name']) {
                // Keep denormalised category-name columns in sync on rename.
                \App\Models\PostJob::where('category', $oldName)->update(['category' => $updateData['name']]);
                \App\Models\AppliedJob::where('category', $oldName)->update(['category' => $updateData['name']]);
            }
        });

        return response()->json([
            'status' => true,
            'message' => 'Job category updated successfully!',
            'job_category' => $jobCategory->fresh(),
        ], 200);
    }

    /**
     * Delete a job category.
     */
    public function deleteJobCategory($category_id)
    {
        $jobCategory = JobCategory::with('categories')
            ->where('id', $category_id)
            ->orWhere('category_id', $category_id)
            ->firstOrFail();

        $inUse = \App\Models\PostJob::where('category', $jobCategory->name)->exists()
            || \App\Models\AppliedJob::where('job_category_id', $jobCategory->id)->exists();
        if ($inUse) {
            return response()->json([
                'status' => false,
                'message' => 'Category is in use by jobs/applications. Mark it inactive or merge it instead.',
            ], 422);
        }

        $this->deleteChildCategories($jobCategory);

        // Finally delete the parent category
        $jobCategory->delete();

        return response()->json([
            'status' => true,
            'message' => 'Job category and its sub-categories deleted successfully!',
        ], 200);
    }

    protected function deleteChildCategories($jobCategory)
    {
        foreach ($jobCategory->categories as $childCategory) {
            // Recursive delete
            $this->deleteChildCategories($childCategory);
            $childCategory->delete();
        }
    }

    /**
     * Get details of a specific job category.
     */
    public function getJobCategory($category_id)
    {
        $jobCategory = JobCategory::findOrFail($category_id);

        return response()->json($jobCategory, 200);
    }

    /**
     * Preview merging a duplicate category into a canonical target category.
     */
    public function mergePreview(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'source_id' => 'required|exists:job_categories,id',
            'target_id' => 'required|exists:job_categories,id|different:source_id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $source = JobCategory::findOrFail($request->source_id);
        $target = JobCategory::findOrFail($request->target_id);

        $affectedJobs = \App\Models\PostJob::where('category', $source->name)->count();
        $affectedApps = \App\Models\AppliedJob::where('job_category_id', $source->id)
            ->orWhere('category', $source->name)
            ->count();

        return response()->json([
            'status' => true,
            'source' => ['id' => $source->id, 'name' => $source->name, 'status' => $source->status],
            'target' => ['id' => $target->id, 'name' => $target->name, 'status' => $target->status],
            'impact' => [
                'post_jobs_to_reassign' => $affectedJobs,
                'applied_jobs_to_reassign' => $affectedApps,
            ],
        ], 200);
    }

    /**
     * Execute merging a duplicate category into a canonical target category.
     * Requires explicit confirm=true to prevent accidental merges.
     */
    public function mergeCategories(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'source_id' => 'required|exists:job_categories,id',
            'target_id' => 'required|exists:job_categories,id|different:source_id',
            'confirm' => 'required|accepted',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $source = JobCategory::findOrFail($request->source_id);
        $target = JobCategory::findOrFail($request->target_id);

        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($source, $target) {
            $jobsUpdated = \App\Models\PostJob::where('category', $source->name)
                ->update(['category' => $target->name]);

            $appsUpdated = \App\Models\AppliedJob::where('job_category_id', $source->id)
                ->orWhere('category', $source->name)
                ->update([
                    'job_category_id' => $target->id,
                    'category' => $target->name,
                ]);

            $sourceName = $source->name;
            $sourceId = $source->id;
            $source->status = 'inactive';
            $source->save();

            \Illuminate\Support\Facades\Log::info('Category merged (audit)', [
                'admin_id' => auth('admin')->id(),
                'source_id' => $sourceId,
                'source_name' => $sourceName,
                'target_id' => $target->id,
                'target_name' => $target->name,
                'post_jobs_reassigned' => $jobsUpdated,
                'applied_jobs_reassigned' => $appsUpdated,
            ]);

            return [
                'post_jobs_reassigned' => $jobsUpdated,
                'applied_jobs_reassigned' => $appsUpdated,
            ];
        });

        return response()->json([
            'status' => true,
            'message' => "Merged '{$source->name}' into '{$target->name}'. Source marked inactive.",
            'audit' => $result,
        ], 200);
    }
}
