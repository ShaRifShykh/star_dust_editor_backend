<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Response; // ✅ Correct import

class AdminAuthController extends Controller
{
    /**
     * Issue a Sanctum token for the admin user.
     */
    public function login(Request $request)
    {
        // Validate input
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // Find admin by email
        $admin = Admin::where('email', $request->email)->first();

        // Check credentials
        if ($admin && Hash::check($request->password, $admin->password)) {
            // Create Sanctum token
            $token = $admin->createToken('admin_token')->plainTextToken;

            // Return success response with token
            return Response::json([
                'message' => 'Login successful',
                'admin' => $admin,
                'token' => $token,
            ], 200);
        } else {
            // Invalid credentials
            return Response::json([
                'message' => 'Invalid email or password',
            ], 401);
        }
    }


    /**
     * Revoke the current access token.
     */
    public function logout(Request $request)
    {
        $token = $request->user()?->currentAccessToken();

        if ($token) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out']);
    }
}
