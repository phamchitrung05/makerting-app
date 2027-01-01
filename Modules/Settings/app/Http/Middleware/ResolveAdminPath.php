<?php

namespace Modules\Settings\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Settings\Services\AdminPathResolver;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đổi địa chỉ quản trị bên ngoài về `/admin` trước khi tìm route.
 * =====================================================================
 * Chạy toàn cục vì phải đổi địa chỉ trước bước định tuyến. Cách này không phụ
 * thuộc `route:cache`, nên lưu cài đặt là có hiệu lực ngay.
 *
 * CÁC HÀM/METHOD TRONG FILE: handle(), rewrite().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Request → request đã đổi địa chỉ, hoặc 404 cho `/admin` cũ.
 * =====================================================================
 */
class ResolveAdminPath
{
    public function __construct(private readonly AdminPathResolver $paths) {}

    /**
     * CHỨC NĂNG: Cho đường dẫn mới đi vào khu quản trị và ẩn `/admin` khi đã đổi tên.
     * INPUT : Request, Closure $next. OUTPUT: Response.
     * SIDE EFFECT: đọc cài đặt, trừ request API. EXCEPTION: NotFoundHttpException giống mọi trang không tồn tại.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $first = explode('/', $request->decodedPath())[0];
        if ($first === '' || $first === 'api') {
            return $next($request);
        }

        $current = $this->paths->current();
        if ($current === AdminPathResolver::INTERNAL) {
            return $next($request);
        }
        if ($first === AdminPathResolver::INTERNAL) {
            throw new NotFoundHttpException();
        }

        return $next($first === $current ? $this->rewrite($request) : $request);
    }

    /** CHỨC NĂNG: Tạo bản sao request với đoạn đầu địa chỉ là `/admin`. INPUT/OUTPUT: Request, giữ nguyên query. */
    private function rewrite(Request $request): Request
    {
        $path = preg_replace('~^/+[^/]+~', '/'.AdminPathResolver::INTERNAL, $request->getPathInfo(), 1);
        $query = (string) $request->server->get('QUERY_STRING', '');
        $server = $request->server->all();
        $server['REQUEST_URI'] = $request->getBaseUrl().$path.($query === '' ? '' : '?'.$query);

        return $request->duplicate(server: $server);
    }
}
