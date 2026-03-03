<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Effect;
use App\Models\Category;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EffectController extends Controller
{
    public function index(Request $request)
    {
        $query = Effect::with('category');

        if ($request->has('category_id') && $request->category_id != 'All') {
            $query->where('category_id', $request->category_id);
        }

        return response()->json($query->latest()->get());
    }

    public function getCategoryEffects(Request $request)
    {
        // Get all categories with their effects
        $categories = Category::with('effects')->get();

        // Check if categories exist
        if ($categories->isEmpty()) {
            return response()->json([
                'message' => 'No categories found.',
            ], 404);
        }

        // Format the data
        $formattedData = $categories->map(function ($category) {
            return [
                'id' => $category->id,
                'category' => trim($category->name),
                'effects' => $category->effects->map(function ($effect) {
                    return [
                        'id' => $effect->id,
                        'name' => $effect->name,
                        'file_name' => basename($effect->effect),
                        'effect' => $effect->effect,
                        'file_type' => $effect->file_type,
                    ];
                })->toArray(),
            ];
        });

        // Return as JSON
        return response()->json([
            'data' => $formattedData
        ], 200);
    }


    public function show($id)
    {
        return Effect::with('category')->findOrFail($id);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:200',
            'category_id' => 'required|exists:categories,id',
            'file' => 'required|file|mimes:gif,webm|max:51200'
        ]);

        $file = $request->file('file');
        $filename = Str::random(10) . '.' . $file->getClientOriginalExtension();
        $path = $file->storeAs('public/effects', $filename);
        $effectUrl = str_replace('public', 'storage', $path);

        $effect = Effect::create([
            'name' => $request->name,
            'category_id' => $request->category_id,
            'effect' => $effectUrl,
            'file_type' => $file->getClientOriginalExtension()
        ]);

        return response()->json(['message' => 'Uploaded successfully', 'id' => $effect->id]);
    }

    public function destroy($id)
    {
        $effect = Effect::findOrFail($id);
        Storage::delete('public/effects/' . basename($effect->effect));
        $effect->delete();

        return response()->json(['message' => 'Effect deleted successfully']);
    }

    public function stats()
    {
        $totalEffects = Effect::count();
        $uploadsThisMonth = Effect::whereMonth('created_at', now()->month)->count();
        $totalCategories = Category::count();
        $storageUsed = $this->getStorageUsed();

        return response()->json([
            'total_effects' => $totalEffects,
            'uploads_this_month' => $uploadsThisMonth,
            'total_categories' => $totalCategories,
            'storage_used' => $storageUsed
        ]);
    }

    private function getStorageUsed()
    {
        $disk = Storage::disk('public');

        if (!$disk->exists('effects')) {
            return '0 MB';
        }

        $totalBytes = 0;

        foreach ($disk->allFiles('effects') as $file) {
            try {
                $totalBytes += $disk->size($file);
            } catch (\Throwable $exception) {
                // Ignore files we cannot inspect and continue with the rest.
            }
        }

        if ($totalBytes === 0) {
            return '0 MB';
        }

        return number_format($totalBytes / 1024 / 1024, 2) . ' MB';
    }
}
