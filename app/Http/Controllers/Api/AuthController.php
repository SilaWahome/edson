<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NorlandService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    protected NorlandService $norlandService;

    public function __construct(NorlandService $norlandService)
    {
        $this->norlandService = $norlandService;
    }

    /**
     * Authenticate a distributor or client using their Norland credentials.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $memberId = trim($request->input('username'));
        $password = $request->input('password');

        try {
            // Verify credentials with Norland gateway
            $norlandData = $this->norlandService->authenticate($memberId, $password);

            // Fetch or create user record
            $user = User::where('norland_member_id', $memberId)->first();
            if (!$user) {
                $user = User::create([
                    'name' => $norlandData['name'] ?? 'Norland Distributor',
                    'email' => $norlandData['email'] ?? ($memberId . '@norland-partner.com'),
                    'norland_member_id' => $memberId,
                    'rank' => $norlandData['rank'] ?? 'Member',
                    'status' => 'Active',
                    'personal_pv' => 0,
                    'group_pv' => 0,
                ]);
            }

            // Create Sanctum personal access token
            $token = $user->createToken('norland-spa-token')->plainTextToken;

            return response()->json([
                'status' => 'success',
                'message' => 'Authenticated successfully via Norland Gateway',
                'token' => $token,
                'user' => [
                    'id' => $user->norland_member_id,
                    'db_id' => $user->id,
                    'name' => $user->name,
                    'rank' => $user->rank,
                    'status' => $user->status,
                    'teamCount' => $user->countTotalDownline(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * Terminate session / revoke current token.
     */
    public function logout(Request $request): JsonResponse
    {
        if ($request->user()) {
            $request->user()->currentAccessToken()->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Logged out successfully',
        ]);
    }
}

