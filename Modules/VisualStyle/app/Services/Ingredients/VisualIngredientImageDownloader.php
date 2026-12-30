<?php

namespace Modules\VisualStyle\Services\Ingredients;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra URL ảnh công khai và tải ảnh từ web về bộ nhớ.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - assertSafeUrl(): chặn URL trỏ vào máy nội bộ (SSRF).
 * - download(): tải ảnh, giới hạn dung lượng và kiểm tra định dạng.
 * - looksLikeDirectImageUrl(): nhận diện URL trỏ thẳng tới file ảnh.
 * =====================================================================
 */
class VisualIngredientImageDownloader
{
    /** Giới hạn dung lượng tối đa cho mỗi ảnh chất liệu tải từ web (10 MB). */
    private const MAX_DOWNLOAD_BYTES = 10 * 1024 * 1024;

    /**
     * CHỨC NĂNG: Chỉ cho phép URL http/https trỏ ra Internet; từ chối localhost, IP nội bộ và IP viết tắt.
     * INPUT : string $rawUrl. OUTPUT: string (URL đã bỏ khoảng trắng). SIDE EFFECT: không.
     * EXCEPTION: InvalidArgumentException khi URL không hợp lệ hoặc trỏ vào mạng nội bộ.
     * LƯU Ý: chưa phân giải DNS, nên tên miền công khai trỏ về IP nội bộ không bị chặn ở đây.
     */
    public function assertSafeUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('URL hình ảnh không hợp lệ.');
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim(strtolower((string) ($parts['host'] ?? '')), '[].');
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Chỉ cho phép tải hình ảnh từ giao thức http/https công khai.');
        }

        if (
            in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            throw new InvalidArgumentException('Từ chối URL trỏ vào máy chủ nội bộ (SSRF protection).');
        }

        // IPv4 viết tắt (2130706433, 0x7f.1, 127.1) vẫn được cURL hiểu là địa chỉ IP nên phải chặn riêng.
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $isShortIpv4 = ! $isIp && preg_match('/^(?:0x[0-9a-f]+|\d+)(?:\.(?:0x[0-9a-f]+|\d+))*$/', $host) === 1;
        if (
            $isShortIpv4
            || str_starts_with($host, '::ffff:')
            || ($isIp && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)
        ) {
            throw new InvalidArgumentException('Từ chối địa chỉ IP nội bộ/dự phòng (SSRF protection).');
        }

        return $url;
    }

    /**
     * CHỨC NĂNG: Tải nội dung ảnh, không theo chuyển hướng.
     * INPUT : string $safeUrl đã qua `assertSafeUrl()`. OUTPUT: [nội dung ảnh, mime].
     * SIDE EFFECT: gọi HTTP ra ngoài. EXCEPTION: InvalidArgumentException khi tải lỗi, quá 10 MB hoặc không phải ảnh.
     *
     * @return array{0: string, 1: string}
     */
    public function download(string $safeUrl): array
    {
        $response = Http::connectTimeout(5)
            ->timeout(20)
            ->withoutRedirecting()
            ->withHeaders(['Accept' => 'image/*,*/*;q=0.8'])
            ->get($safeUrl);

        if (! $response->successful()) {
            throw new InvalidArgumentException("Không tải được ảnh từ URL (HTTP {$response->status()}).");
        }

        $body = $response->body();
        if ($body === '') {
            throw new InvalidArgumentException('Nội dung ảnh tải về rỗng.');
        }
        if (strlen($body) > self::MAX_DOWNLOAD_BYTES) {
            throw new InvalidArgumentException('Ảnh vượt quá giới hạn dung lượng 10 MB.');
        }

        $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if ($contentType !== '' && ! str_starts_with($contentType, 'image/') && $contentType !== 'application/octet-stream') {
            throw new InvalidArgumentException("Định dạng phản hồi '{$contentType}' không phải là file hình ảnh.");
        }

        return [$body, str_starts_with($contentType, 'image/') ? $contentType : 'image/jpeg'];
    }

    /** CHỨC NĂNG: Cho biết URL có trỏ thẳng tới file ảnh không (theo host pinimg hoặc đuôi file). */
    public function looksLikeDirectImageUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return str_contains($host, 'pinimg.com')
            || (bool) preg_match('/\.(?:jpe?g|png|webp|gif|avif)$/i', $path);
    }
}
