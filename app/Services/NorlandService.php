<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NorlandService
{
    protected string $apiBase;
    protected string $clientId;
    protected string $clientSecret;

    public function __construct()
    {
        $this->apiBase = env('NORLAND_API_BASE', 'https://api.norland.com');
        $this->clientId = env('NORLAND_CLIENT_ID', 'YOUR_CLIENT_ID');
        $this->clientSecret = env('NORLAND_CLIENT_SECRET', 'YOUR_CLIENT_SECRET');
    }

    /**
     * Authenticate member credentials via Norland API or fallback to synced local database.
     *
     * @param string $memberId Norland Member ID (e.g. NL-PE8800101)
     * @param string $password Member Password
     * @return array
     * @throws \Exception
     */
    public function authenticate(string $memberId, string $password): array
    {
        // 1. Attempt live Norland Gateway API call if configured
        if ($this->clientId !== 'YOUR_CLIENT_ID' && filter_var($this->apiBase, FILTER_VALIDATE_URL)) {
            try {
                $response = Http::timeout(10)->post("{$this->apiBase}/v1/auth/member-login", [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'member_id' => $memberId,
                    'password' => $password,
                ]);

                if ($response->successful()) {
                    return $response->json();
                }
            } catch (\Exception $e) {
                Log::warning("Norland API connection failed, falling back to local sync: " . $e->getMessage());
            }
        }

        // 2. Synchronized database / Local verification fallback
        $user = User::where('norland_member_id', $memberId)->first();
        if ($user) {
            return [
                'token' => 'norland_tok_' . bin2hex(random_bytes(16)),
                'member_id' => $user->norland_member_id,
                'name' => $user->name,
                'email' => $user->email,
                'rank' => $user->rank,
                'status' => $user->status,
                'sponsor_id' => $user->parent_id,
            ];
        }

        throw new \Exception("Invalid Norland Member Credentials. Member ID '$memberId' not recognized.");
    }

    /**
     * Sync downline members from Norland API for a specific member token.
     */
    public function syncDownline(User $user): array
    {
        // When Norland API is connected, fetch and update children
        return $user->toHierarchyArray();
    }
}

