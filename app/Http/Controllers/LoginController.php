<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class LoginController extends Controller
{
    // Precomputed from random input. Keep the bcrypt cost aligned with BCRYPT_ROUNDS in .env.example.
    private const DUMMY_HASH = '$2y$12$kmdjkEXcp0t71QsgGBqioe29DipKiL37JYI9G5ftqn9O36iB/MynG';

    public function __invoke(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();

        $valid = Hash::check($request->validated('password'), $user?->password ?? self::DUMMY_HASH);
        abort_unless($user && $valid, 401);

        return response()->json(['data' => [
            'token' => $user->createToken('api')->plainTextToken,
            'accounts' => $user->tradingAccounts()->orderBy('id')->get(['id', 'login']),
        ]]);
    }
}
