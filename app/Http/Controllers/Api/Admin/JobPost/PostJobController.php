<?php

namespace App\Http\Controllers\Api\Admin\JobPost;

use App\Models\PostJob;
use App\Models\JobCategory;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;

class PostJobController extends Controller
{
    public function index(Request $request)
    {
        $query = PostJob::query()->withCount('jobApplications');

        $search = $request->input('search', $request->input('title'));
        if (!empty($search)) {
            $query->where('title', 'like', '%' . escapeLike((string) $search) . '%');
        }

        if ($request->filled('status') && in_array($request->input('status'), ['open', 'closed', 'draft', 'assigned'], true)) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('category')) {
            $category = trim((string) $request->input('category'));
            $query->where(function ($q) use ($category) {
                $q->where('category', $category)
                  ->orWhere('category', 'like', '%' . escapeLike($category) . '%');
            });
        }

$perPage = clampedPerPage($request->input('per_page'), 10);

        return $query->latest()->paginate($perPage);
    }

    private function containsUnsafeMarkup(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        return (bool) preg_match('/<\s*\/?\s*(script|iframe|object|embed|svg|style)\b|javascript\s*:|on\w+\s*=/i', $value);
    }

    private function validateJobPayload(Request $request, bool $isUpdate = false, ?PostJob $existing = null)
    {
        $reqRule = $isUpdate ? 'sometimes|required|' : 'required|';
        $validator = Validator::make($request->all(), [
            'hiring_request_id' => 'nullable|exists:hiring_requests,id',
            'title' => $reqRule . 'string|min:2|max:255',
            'category' => $reqRule . 'string|max:255',
            'model' => 'nullable|string|max:100',
            'experience' => 'nullable|string|max:100',
            'salary_type' => $reqRule . 'string|max:100',
            'min_salary' => 'nullable|numeric|min:0|max:1000000',
            'max_salary' => 'nullable|numeric|min:0|max:1000000',
            'location' => $reqRule . 'string|min:2|max:255',
            'description' => 'nullable|string|max:20000',
            'status' => 'nullable|in:open,closed,draft',
        ], [
            'min_salary.min' => 'Minimum salary cannot be negative.',
            'min_salary.max' => 'Minimum salary cannot exceed 1,000,000.',
            'max_salary.min' => 'Maximum salary cannot be negative.',
            'max_salary.max' => 'Maximum salary cannot exceed 1,000,000.',
        ]);

        $validator->after(function ($v) use ($request, $existing) {
            foreach (['title', 'category', 'model', 'experience', 'location'] as $field) {
                if (is_string($request->input($field)) && $this->containsUnsafeMarkup((string) $request->input($field))) {
                    $v->errors()->add($field, 'Unsafe HTML or script content is not allowed in ' . str_replace('_', ' ', $field) . '.');
                }
            }
            if (is_string($request->input('description')) && $this->containsUnsafeMarkup((string) $request->input('description'))) {
                $v->errors()->add('description', 'Unsafe script or embedded content is not allowed in description.');
            }

            $minSalary = $request->has('min_salary') ? $request->input('min_salary') : ($existing?->min_salary);
            $maxSalary = $request->has('max_salary') ? $request->input('max_salary') : ($existing?->max_salary);
            if ($minSalary !== null && $minSalary !== '' && $maxSalary !== null && $maxSalary !== '') {
                if (is_numeric($minSalary) && is_numeric($maxSalary) && (float) $minSalary > (float) $maxSalary) {
                    $v->errors()->add('min_salary', 'Minimum salary cannot be greater than maximum salary.');
                }
            }
        });

        return $validator;
    }

    public function store(Request $request)
    {
        $validator = $this->validateJobPayload($request, false);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        foreach (['title', 'category', 'model', 'experience', 'location'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim(strip_tags((string) $data[$field]));
            }
        }

        if (isset($data['description'])) {
            $data['description'] = sanitizeHtml($data['description']);
        }

        // Check for duplicate hiring_request_id + category
        if (
            isset($data['hiring_request_id']) &&
            PostJob::where('hiring_request_id', $data['hiring_request_id'])
                   ->where('category', $data['category'])
                   ->exists()
        ) {
            return response()->json([
                'message' => 'A job with this hiring request and category already exists.',
                'errors' => [
                    'category' => ['A job with this hiring request and category already exists.']
                ]
            ], 422);
        }

        // Create JobCategory if it does not exist
        $existingCategory = JobCategory::where('name', $data['category'])->first();
        if (!$existingCategory) {
            JobCategory::create(['name' => $data['category']]);
        }

        // Set default status
        if (!isset($data['status'])) {
            $data['status'] = 'open';
        }

        $postJob = PostJob::create($data);

        return response()->json($postJob, 201);
    }

    public function show(PostJob $postJob)
    {
        $postJob->load('hiringRequest','jobApplications');
        return $postJob;
    }

    public function update(Request $request, PostJob $postJob)
    {
        $validator = $this->validateJobPayload($request, true, $postJob);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        foreach (['title', 'category', 'model', 'experience', 'location'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim(strip_tags((string) $data[$field]));
            }
        }

        if (isset($data['description'])) {
            $data['description'] = sanitizeHtml($data['description']);
        }
        $postJob->update($data);

        return response()->json($postJob);
    }

    public function destroy(PostJob $postJob)
    {
        if ($postJob->jobApplications()->exists()) {
            return response()->json(['success' => false, 'message' => 'Job has applications and cannot be deleted. Close it instead.'], 422);
        }
        $postJob->delete();

        return response()->json(['message' => 'PostJob deleted successfully']);
    }

    public function updateStatus(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:assigned,open,closed,draft',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $postJob = PostJob::findOrFail($id);
        $postJob->status = $request->status;
        $postJob->save();

        return response()->json([
            'message' => 'Status updated successfully',
            'data' => $postJob
        ]);
    }
}
