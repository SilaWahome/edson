<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    /**
     * Get the logged-in member's profile and isolated downline hierarchy tree.
     */
    public function downline(Request $request): JsonResponse
    {
        $user = $request->user();

        // Load nested children eager relations
        $user->load('children.children.children');

        return response()->json([
            'status' => 'success',
            'data' => $user->toHierarchyArray(),
        ]);
    }

    /**
     * Get specific downline member details if within the authenticated user's sub-tree.
     */
    public function show(Request $request, string $memberId): JsonResponse
    {
        $currentUser = $request->user();

        // Locate member
        $targetUser = User::where('norland_member_id', $memberId)->first();
        if (!$targetUser) {
            return response()->json(['message' => 'Member not found'], 404);
        }

        // Verify that targetUser is either the current user or downline of the current user
        if ($targetUser->id !== $currentUser->id && !$this->isDownlineOf($targetUser, $currentUser->id)) {
            return response()->json([
                'message' => 'Unauthorized: This member is outside your authorized downline network.',
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $targetUser->toHierarchyArray(),
        ]);
    }

    /**
     * Products list with Norland Point Values (PV).
     */
    public function products(): JsonResponse
    {
        $products = [
            [
                'id' => 1,
                'name' => 'Norland MEBO GI Vital Softgel',
                'category' => 'Digestive / Stem Cell Regeneration',
                'pv' => 45,
                'price_ugx' => 160000,
                'price_usd' => 42.00,
                'description' => 'Promotes regeneration of gastrointestinal mucosa and internal vitality.',
            ],
            [
                'id' => 2,
                'name' => 'Health Way Propolis-Lecithin Softgel',
                'category' => 'Immune & Cardiovascular',
                'pv' => 40,
                'price_ugx' => 145000,
                'price_usd' => 38.00,
                'description' => 'Supports liver health, lowers blood lipids, and strengthens immunity.',
            ],
            [
                'id' => 3,
                'name' => 'Norland Oligopeptide Powder',
                'category' => 'Cellular Nutrition',
                'pv' => 60,
                'price_ugx' => 210000,
                'price_usd' => 55.00,
                'description' => 'Fast-absorbing bioactive peptides for energy, stamina, and cell repair.',
            ],
            [
                'id' => 4,
                'name' => 'Anion Herbal Sanitary Napkin',
                'category' => 'Daily Wellness',
                'pv' => 18,
                'price_ugx' => 65000,
                'price_usd' => 17.00,
                'description' => 'Infused with negative ions and magnetic energy for comfort and hygiene.',
            ],
        ];

        return response()->json([
            'status' => 'success',
            'data' => $products,
        ]);
    }

    /**
     * Helper to verify ancestry.
     */
    protected function isDownlineOf(User $user, int $ancestorId): bool
    {
        $current = $user;
        while ($current->parent_id) {
            if ($current->parent_id === $ancestorId) {
                return true;
            }
            $current = $current->parent;
            if (!$current) break;
        }
        return false;
    }
}

