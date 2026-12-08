<?php

use Illuminate\Support\Facades\Route;
use Modules\Media\Http\Controllers\MediaAssetController;

/*
 * Phục vụ media công khai cố định /media/{asset}/{fileName?} (fallback stream từ Google Drive
 * khi file local đã xóa; Nginx vẫn ưu tiên trả file tĩnh trực tiếp nếu còn trên public/media).
 */
Route::get('media/{asset}/{fileName?}', [MediaAssetController::class, 'publicDrive'])
    ->whereNumber('asset')
    ->name('media.public.file');

/*
 * Chuyển hướng tương thích các link SPA cũ còn tiền tố /build/... về URL sạch không có /build
 * (trừ thư mục asset build tĩnh như /build/assets/*, /build/manifest.json).
 */
Route::get('build/{path}', function (string $path) {
    $query = request()->getQueryString();
    $target = '/' . ltrim($path, '/');

    return redirect($query ? "{$target}?{$query}" : $target);
})->where('path', '^(?!assets/|manifest\.json$|\.vite/|hot$).*$');

/*
 * Catch-all SPA Vuexy: trả về view application cho mọi route KHÔNG phải /api.
 * Ngoại trừ prefix api/* để các API route (module) được Laravel xử lý JSON.
 */
Route::get('{any?}', function () {
    return view('application');
})->where('any', '^(?!api).*$');
