<?php

use App\Http\Controllers\Api\BiometricScanController;
use App\Http\Controllers\Api\GuardianRegistrationController;
use App\Http\Controllers\Api\StudentDirectoryController;
use App\Http\Controllers\Api\StudentFeesController;
use Illuminate\Support\Facades\Route;

Route::middleware('api.key')->group(function () {
    Route::get('/public/students-by-class/{schoolSlug}', [StudentDirectoryController::class, 'index']);

    Route::post('/public/guardian-registration/{schoolSlug}', [GuardianRegistrationController::class, 'store'])
        ->middleware('throttle:300,1');

    // Continuing students' fees on the school website: a parent opens a
    // student's bills with a phone number ShulePRO has for the student, and
    // records bank payments that wait for an accountant (Payments → Review).
    // Every parent comes through the website's one server address, so these
    // per-minute limits must hold a whole school's parents at once (240 a
    // minute turned most of them away under load); the website limits each
    // parent itself, and StudentFeesController caps wrong phone numbers per
    // student per day.
    Route::post('/public/student-fees/{schoolSlug}/lookup', [StudentFeesController::class, 'lookup'])
        ->middleware('throttle:3000,1');
    Route::post('/public/student-fees/{schoolSlug}/payments', [StudentFeesController::class, 'storePayment'])
        ->middleware('throttle:1200,1');
    // School bus and school shop chosen by the parent (App\Services\FeeExtras).
    Route::post('/public/student-fees/{schoolSlug}/extras', [StudentFeesController::class, 'extras'])
        ->middleware('throttle:1200,1');
    // Pocket money a parent sends or will hand in, waiting for the cashier
    // (App\Http\Controllers\Api\PocketMoneyController).
    Route::post('/public/student-fees/{schoolSlug}/pocket-money', [\App\Http\Controllers\Api\PocketMoneyController::class, 'store'])
        ->middleware('throttle:1200,1');
    Route::post('/public/student-fees/{schoolSlug}/form-one/pocket-money', [\App\Http\Controllers\Api\PocketMoneyController::class, 'storeFormOne'])
        ->middleware('throttle:1200,1');
    Route::post('/public/student-fees/{schoolSlug}/form-one/pocket-money/status', [\App\Http\Controllers\Api\PocketMoneyController::class, 'formOneStatus'])
        ->middleware('throttle:3000,1');

    // Form One bills from the school website (App\Services\FormOneRegistrations):
    // the joining form, the bill page, parents' payments, the fee plan and
    // staff messages to the parent (texted from here: the website sends no SMS).
    Route::prefix('/public/form-one/{schoolSlug}')->group(function () {
        Route::get('/fees', [\App\Http\Controllers\Api\FormOneController::class, 'fees'])->middleware('throttle:3000,1');
        Route::post('/registrations', [\App\Http\Controllers\Api\FormOneController::class, 'save'])->middleware('throttle:1200,1');
        Route::get('/registrations/{reference}', [\App\Http\Controllers\Api\FormOneController::class, 'show'])->middleware('throttle:3000,1');
        Route::delete('/registrations/{reference}', [\App\Http\Controllers\Api\FormOneController::class, 'destroy'])->middleware('throttle:300,1');
        Route::post('/registrations/{reference}/payments', [\App\Http\Controllers\Api\FormOneController::class, 'storePayment'])->middleware('throttle:1200,1');
        Route::post('/registrations/{reference}/plan', [\App\Http\Controllers\Api\FormOneController::class, 'plan'])->middleware('throttle:1200,1');
        Route::post('/registrations/{reference}/message', [\App\Http\Controllers\Api\FormOneController::class, 'message'])->middleware('throttle:300,1');
    });

    // Fingerprint relay ingestion. The outer api.key check is defense-in-depth;
    // the per-school biometric_api_key (checked inside the controller) is
    // what actually isolates one school's relay credential from another's.
    Route::post('/public/biometric-scans/{schoolSlug}', [BiometricScanController::class, 'store'])
        ->middleware('throttle:30,1');
});
