<?php

use App\Http\Controllers\Api\BiometricScanController;
use App\Http\Controllers\Api\GuardianRegistrationController;
use App\Http\Controllers\Api\StudentDirectoryController;
use App\Http\Controllers\Api\StudentFeesController;
use Illuminate\Support\Facades\Route;

Route::middleware('api.key')->group(function () {
    Route::get('/public/students-by-class/{schoolSlug}', [StudentDirectoryController::class, 'index']);

    Route::post('/public/guardian-registration/{schoolSlug}', [GuardianRegistrationController::class, 'store'])
        ->middleware('throttle:20,1');

    // Continuing students' fees on the school website: a parent opens a
    // student's bills with a phone number ShulePRO has for the student, and
    // records bank payments that wait for an accountant (Payments → Review).
    // All parents come through the website's one server address, so the
    // limit is generous; the website limits each parent itself.
    Route::post('/public/student-fees/{schoolSlug}/lookup', [StudentFeesController::class, 'lookup'])
        ->middleware('throttle:240,1');
    Route::post('/public/student-fees/{schoolSlug}/payments', [StudentFeesController::class, 'storePayment'])
        ->middleware('throttle:120,1');
    // School bus and school shop chosen by the parent (App\Services\FeeExtras).
    Route::post('/public/student-fees/{schoolSlug}/extras', [StudentFeesController::class, 'extras'])
        ->middleware('throttle:120,1');
    // Pocket money a parent sends or will hand in, waiting for the cashier
    // (App\Http\Controllers\Api\PocketMoneyController).
    Route::post('/public/student-fees/{schoolSlug}/pocket-money', [\App\Http\Controllers\Api\PocketMoneyController::class, 'store'])
        ->middleware('throttle:120,1');
    Route::post('/public/student-fees/{schoolSlug}/form-one/pocket-money', [\App\Http\Controllers\Api\PocketMoneyController::class, 'storeFormOne'])
        ->middleware('throttle:120,1');
    Route::post('/public/student-fees/{schoolSlug}/form-one/pocket-money/status', [\App\Http\Controllers\Api\PocketMoneyController::class, 'formOneStatus'])
        ->middleware('throttle:240,1');

    // Fingerprint relay ingestion. The outer api.key check is defense-in-depth;
    // the per-school biometric_api_key (checked inside the controller) is
    // what actually isolates one school's relay credential from another's.
    Route::post('/public/biometric-scans/{schoolSlug}', [BiometricScanController::class, 'store'])
        ->middleware('throttle:30,1');
});
