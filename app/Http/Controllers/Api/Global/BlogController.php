<?php

namespace App\Http\Controllers\Api\Global;

use App\Models\Article;
use App\Models\Category;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

/** Public blog read API (#33) — published articles only. */
class BlogController extends Controller
{
    public function index(Request $request)
    {
        $query = Article::with('categories:id,name,slug')
            ->where('status', 'published')
            ->latest();

        if ($request->filled('category')) {
            $slug = $request->input('category');
            $query->whereHas('categories', fn ($q) => $q->where('slug', $slug));
        }
        if ($request->filled('search')) {
            $term = '%' . escapeLike((string) $request->input('search')) . '%';
            $query->where(fn ($q) => $q->where('title', 'like', $term)->orWhere('content', 'like', $term));
        }

        $articles = $query->paginate(clampedPerPage($request->input('per_page'), 10));

        return response()->json([
            'success' => true,
            'message' => 'Articles retrieved successfully.',
            'data' => $articles,
        ]);
    }

    public function show($slug)
    {
        $article = Article::with('categories:id,name,slug')
            ->where('status', 'published')
            ->where('slug', $slug)
            ->first();

        if (!$article) {
            return response()->json(['success' => false, 'message' => 'Article not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Article retrieved successfully.',
            'data' => $article,
        ]);
    }

    public function categories()
    {
        return response()->json([
            'success' => true,
            'message' => 'Categories retrieved successfully.',
            'data' => Category::with('children')->whereNull('parent_id')->get(),
        ]);
    }
}
