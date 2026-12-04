<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\User;

class AuthController extends Controller
{
    /**
     * ==================================
     * LOGIN (ABSENSI / KARIER / ADMIN)
     * ==================================
     */
    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Email atau password salah',
            ], 401);
        }

        if ($user->employmentEnded()) {
            return response()->json(['success' => false, 'message' => 'Akun karyawan sudah dinonaktifkan.'], 403);
        }

        // ambil client type (WAJIB beda tiap frontend)
        $tokenName = $request->header('X-Client-Type', 'web');

        // hapus token LAMA hanya untuk client ini
        $user->tokens()
            ->where('name', $tokenName)
            ->delete();

        // buat token baru
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'success' => true,
            'token'   => $token,
            'user'    => [
                'id'    => $user->id,
                'name'  => $user->name,
                'email' => $user->email,
                'role'  => $user->role,
            ],
        ]);
    }

    /**
     * ===============================
     * LOGOUT
     * ===============================
     */
    public function logout(Request $request)
    {
        if ($request->user() && $request->user()->currentAccessToken()) {
            $request->user()->currentAccessToken()->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logout berhasil',
        ]);
    }
}
