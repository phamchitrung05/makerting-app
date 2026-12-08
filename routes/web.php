<?php

use Illuminate\Support\Facades\Route;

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
