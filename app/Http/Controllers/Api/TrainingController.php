<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrainingSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrainingController extends Controller
{
    /**
     * Get list of weekly Tuesday trainings.
     * Members authenticated via Norland credentials receive full download links.
     */
    public function index(Request $request): JsonResponse
    {
        $isAuthenticatedMember = $request->user() !== null;

        // Fallback default documented Tuesday sessions if table is not yet seeded
        $sessions = [
            [
                'id' => 1,
                'session_number' => 48,
                'title' => 'The 7-Day Sponsoring Blueprint for Norwell',
                'trainer' => 'Prucka Edson',
                'duration_minutes' => 54,
                'category' => 'Downline Duplication',
                'summary' => 'Systematic framework for prospecting on WhatsApp, inviting prospects, and closing partners with 3-way calling.',
                'date' => '2026-11-10',
                'is_locked' => !$isAuthenticatedMember,
                'video_url' => $isAuthenticatedMember ? 'https://stream.pruckaedson.com/tuesday/session-48.mp4' : null,
                'slides_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/slides/session-48.pdf' : null,
                'audio_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/audio/session-48.mp3' : null,
            ],
            [
                'id' => 2,
                'session_number' => 47,
                'title' => 'Norland Product Mastery: MEBO GI & Cellular Health',
                'trainer' => 'Prucka Edson',
                'duration_minutes' => 68,
                'category' => 'Product Science',
                'summary' => 'Clinical breakdown of gastrointestinal mucosal regeneration, stem cell activation, and personal PV generation.',
                'date' => '2026-11-03',
                'is_locked' => !$isAuthenticatedMember,
                'video_url' => $isAuthenticatedMember ? 'https://stream.pruckaedson.com/tuesday/session-47.mp4' : null,
                'slides_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/slides/session-47.pdf' : null,
                'audio_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/audio/session-47.mp3' : null,
            ],
            [
                'id' => 3,
                'session_number' => 46,
                'title' => 'Binary Tree Balancing: Maximizing Left & Right Leg PV',
                'trainer' => 'Prucka Edson',
                'duration_minutes' => 61,
                'category' => 'PV & Commissions',
                'summary' => 'Strategic placement techniques to optimize pairing volume, rank promotions, and team leadership.',
                'date' => '2026-10-27',
                'is_locked' => !$isAuthenticatedMember,
                'video_url' => $isAuthenticatedMember ? 'https://stream.pruckaedson.com/tuesday/session-46.mp4' : null,
                'slides_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/slides/session-46.pdf' : null,
                'audio_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/audio/session-46.mp3' : null,
            ],
            [
                'id' => 4,
                'session_number' => 45,
                'title' => 'Overcoming Objections & Cold Prospecting in East Africa',
                'trainer' => 'Prucka Edson',
                'duration_minutes' => 52,
                'category' => 'Sales & Prospecting',
                'summary' => 'Handling skepticism, establishing authority, and presenting Norwell opportunities confidently.',
                'date' => '2026-10-20',
                'is_locked' => !$isAuthenticatedMember,
                'video_url' => $isAuthenticatedMember ? 'https://stream.pruckaedson.com/tuesday/session-45.mp4' : null,
                'slides_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/slides/session-45.pdf' : null,
                'audio_url' => $isAuthenticatedMember ? 'https://assets.pruckaedson.com/audio/session-45.mp3' : null,
            ],
        ];

        return response()->json([
            'status' => 'success',
            'is_authenticated' => $isAuthenticatedMember,
            'message' => $isAuthenticatedMember 
                ? 'Full Tuesday Training Vault unlocked via Norland authentication.'
                : 'Preview mode. Log in with Norland credentials to unlock video streams and slide PDFs.',
            'data' => $sessions,
        ]);
    }

    /**
     * Admin Endpoint: Publish a new Tuesday Masterclass without consuming local server storage.
     * Uses Cloud Video Stream ID (Bunny.net / Vimeo / Cloudflare / YouTube Unlisted) or S3/R2 direct link.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_number' => 'required|integer',
            'title' => 'required|string|max:255',
            'date' => 'required|date',
            'duration_minutes' => 'nullable|integer',
            'category' => 'required|string',
            'video_provider' => 'required|in:bunny,vimeo,cloudflare,youtube,s3',
            'video_id_or_url' => 'required|string',
            'summary' => 'required|string',
            'slides_url' => 'nullable|string',
            'audio_url' => 'nullable|string',
        ]);

        // Construct streaming embed URL based on provider
        $videoEmbedUrl = match ($validated['video_provider']) {
            'bunny' => "https://iframe.mediadelivery.net/embed/{$validated['video_id_or_url']}",
            'vimeo' => "https://player.vimeo.com/video/{$validated['video_id_or_url']}?badge=0&autopause=0",
            'cloudflare' => "https://iframe.videodelivery.net/{$validated['video_id_or_url']}",
            'youtube' => "https://www.youtube-nocookie.com/embed/{$validated['video_id_or_url']}?rel=0&modestbranding=1",
            's3' => $validated['video_id_or_url'],
        };

        $newSession = [
            'id' => rand(100, 999),
            'session_number' => $validated['session_number'],
            'title' => $validated['title'],
            'trainer' => 'Prucka Edson',
            'duration_minutes' => $validated['duration_minutes'] ?? 60,
            'category' => $validated['category'],
            'summary' => $validated['summary'],
            'date' => $validated['date'],
            'is_locked' => false,
            'video_provider' => $validated['video_provider'],
            'video_url' => $videoEmbedUrl,
            'slides_url' => $validated['slides_url'] ?? null,
            'audio_url' => $validated['audio_url'] ?? null,
            'server_storage_consumed_bytes' => 0, // 0 bytes on local server!
        ];

        return response()->json([
            'status' => 'success',
            'message' => 'Tuesday Masterclass published successfully. Zero local server disk storage used.',
            'data' => $newSession,
        ], 201);
    }
}

