<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\PublicGallery;
class PublicGalleryController extends Controller
{
    public function store(Request $request)
    {
        $request->validate([
            'user_name' => 'required|string|max:100',
            'user_email' => 'required|email|max:150',
            'media_type' => 'required|in:image,gif,video',
            'media_url' => 'required|string',
            'timestamp' => 'required|numeric',
        ]);

        $gallery = PublicGallery::create([
            'user_name' => $request->user_name,
            'user_email' => $request->user_email,
            'user_image' => $request->user_image,
            'media_type' => $request->media_type,
            'media_url' => $request->media_url,
            'timestamp' => $request->timestamp,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Media added to public gallery successfully.',
            'data' => $gallery
        ], 201);
    }
}
