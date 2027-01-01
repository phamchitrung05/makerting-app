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
 * Trang chủ Public Website (tách biệt hoàn toàn với hệ thống quản trị /admin).
 * Không gắn link dẫn sang khu vực quản trị trên giao diện công khai.
 */
Route::get('/', function () {
    return view('public.home');
})->name('public.home');

/*
 * Chính sách quyền riêng tư (khai báo khi đăng ký ứng dụng Pinterest, Facebook, Zalo).
 */
Route::get('privacy-policy', function () {
    return view('public.privacy');
})->name('public.privacy');
Route::permanentRedirect('chinh-sach-quyen-rieng-tu', '/privacy-policy');

/*
 * Trang xem thử màn hình Loading (chỉ bật ở môi trường local).
 */
if (app()->isLocal()) {
    Route::get('preview-loading', function () {
        return view('preview-loading');
    })->name('preview.loading');
}

/*
 * Catch-all Admin SPA (Vuexy): chỉ phục vụ trong phạm vi /admin và /admin/*.
 * Địa chỉ bên ngoài đổi được trong Cài đặt; ResolveAdminPath đổi về /admin trước khi tới đây.
 */
Route::get('admin/{any?}', function () {
    return view('application');
})->where('any', '.*')->name('admin.spa');
