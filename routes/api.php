<?php

use App\Http\Controllers\Api\BiometricScanController;
use App\Http\Controllers\Api\GuardianRegistrationController;
use App\Http\Controllers\Api\StudentDirectoryController;
use Illuminate\Support\Facades\Route;

// Called by a school's own website. The X-API-Key must be that school's own
// key (EnsureSchoolApiKey), so one school can't reach another school's data.
Route::middleware('api.school-key')->group(function () {
    Route::get('/public/students-by-class/{schoolSlug}', [StudentDirectoryController::class, 'index']);

    Route::post('/public/guardian-registration/{schoolSlug}', [GuardianRegistrationController::class, 'store'])
        ->middleware('throttle:20,1');
});

Route::middleware('api.key')->group(function () {
    // Fingerprint relay ingestion. The outer api.key check is defense-in-depth;
    // the per-school biometric_api_key (checked inside the controller) is
    // what actually isolates one school's relay credential from another's.
    Route::post('/public/biometric-scans/{schoolSlug}', [BiometricScanController::class, 'store'])
        ->middleware('throttle:30,1');
});
