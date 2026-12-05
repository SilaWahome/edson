<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeadController extends Controller
{
    /**
     * Submit mentorship application from the public website.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:50',
            'email' => 'nullable|email|max:255',
            'city' => 'required|string|max:255',
            'goal' => 'nullable|string',
        ]);

        $lead = Lead::create([
            'name' => $validated['name'],
            'phone' => $validated['phone'],
            'email' => $validated['email'] ?? null,
            'city' => $validated['city'],
            'goal' => $validated['goal'] ?? 'business',
            'status' => 'New',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Mentorship application received. Prucka Edson’s team will contact you shortly.',
            'lead_id' => $lead->id,
        ], 201);
    }

    /**
     * Admin CRM: Get all incoming leads (accessible by Prucka Edson).
     */
    public function index(Request $request): JsonResponse
    {
        $leads = Lead::latest()->get();

        return response()->json([
            'status' => 'success',
            'data' => $leads,
        ]);
    }
}

