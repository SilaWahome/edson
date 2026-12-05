<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\TrainingController;
use App\Http\Controllers\Api\LeadController;

/*
|--------------------------------------------------------------------------
| API Routes for Prucka Edson • Norwell & Norland Ecosystem
|--------------------------------------------------------------------------
*/

// ================= PUBLIC ENDPOINTS =================
// 1. Authenticate distributor/client via official Norland Credentials
Route::post('/login', [AuthController::class, 'login']);

// 2. Submit Mentorship Application / Contact Lead from Public Website
Route::post('/leads', [LeadController::class, 'store']);

// 3. Weekly Tuesday Training Sessions (Public preview / metadata)
Route::get('/trainings', [TrainingController::class, 'index']);

// 4. Norland Products & PV Catalog
Route::get('/products', [UserController::class, 'products']);


// ================= PROTECTED ENDPOINTS (NORLAND SESSION AUTH) =================
Route::middleware('auth:sanctum')->group(function () {
    // Session termination
    Route::post('/logout', [AuthController::class, 'logout']);

    // Logged-in member's downline tree (scoped & isolated to their Norland ID)
    Route::get('/users/me/downline', [UserController::class, 'downline']);

    // Specific downline member details & performance
    Route::get('/users/{id}', [UserController::class, 'show']);

    // Admin CRM: View mentorship leads (for Prucka Edson)
    Route::get('/leads', [LeadController::class, 'index']);

    // Admin CRM: Upload / Add Documented Tuesday Masterclass (Cloud Stream Architecture)
    Route::post('/trainings', [TrainingController::class, 'store']);
});
