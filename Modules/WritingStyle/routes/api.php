<?php

use Illuminate\Support\Facades\Route;

/*
 * =====================================================================
 * Route API module WritingStyle — prefix /api/v1/admin/writing-style
 * =====================================================================
 * RouteServiceProvider gắn middleware 'api' + prefix 'api' + name 'api.'.
 * Các endpoint của WritingStyle mới sẽ khai báo trong group bên dưới.
 * =====================================================================
 */

Route::middleware(['auth:sanctum'])->prefix('v1/admin/writing-style')->name('writing-style.')->group(function () {
    // Khai báo endpoint nghiệp vụ mới tại đây.
});
