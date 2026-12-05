<?php

use Illuminate\Support\Facades\Route;
use Modules\WritingStyle\Http\Controllers\WritingProfileAnalyzeController;
use Modules\WritingStyle\Http\Controllers\WritingProfileController;
use Modules\WritingStyle\Http\Controllers\WritingProfileLabController;
use Modules\WritingStyle\Http\Controllers\WritingSampleExtractController;

/*
 * =====================================================================
 * Route API module WritingStyle — prefix /api/v1/admin/writing-style
 * =====================================================================
 * RouteServiceProvider gắn middleware 'api' + prefix 'api' + name 'api.'.
 *
 * Route tĩnh (options, samples/extract, profiles/analyze, analyses/{taskRun},
 * dna-lab/{taskRun}) bắt buộc khai báo TRƯỚC apiResource('profiles') để
 * parameter `{profile}` không nuốt nhầm các đoạn đường dẫn tĩnh.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/writing-style')->name('writing-style.')->group(function (): void {
    // Route tĩnh & workflow chạy nền (khai báo trước apiResource).
    Route::get('options', [WritingProfileController::class, 'options'])
        ->middleware('permission:writing.profile.view')
        ->name('options');

    Route::post('samples/extract', [WritingSampleExtractController::class, 'store'])
        ->middleware('permission:writing.profile.create')
        ->name('samples.extract');

    Route::post('profiles/analyze', [WritingProfileAnalyzeController::class, 'store'])
        ->middleware('permission:writing.evaluate')
        ->name('profiles.analyze');

    Route::get('profiles/analyses/{taskRun}', [WritingProfileAnalyzeController::class, 'show'])
        ->middleware('permission:writing.profile.view')
        ->name('profiles.analyses.show');

    Route::get('profiles/dna-lab/{taskRun}', [WritingProfileLabController::class, 'show'])
        ->middleware('permission:writing.profile.view')
        ->name('profiles.dna-lab.show');

    Route::post('profiles/{profile}/dna-lab', [WritingProfileLabController::class, 'store'])
        ->middleware('permission:writing.evaluate')
        ->name('profiles.dna-lab.store');

    Route::apiResource('profiles', WritingProfileController::class)
        ->parameters(['profiles' => 'profile'])
        ->middlewareFor('index', 'permission:writing.profile.view')
        ->middlewareFor('show', 'permission:writing.profile.view')
        ->middlewareFor('store', 'permission:writing.profile.create')
        ->middlewareFor('update', 'permission:writing.profile.create')
        ->middlewareFor('destroy', 'permission:writing.profile.manage');
});
