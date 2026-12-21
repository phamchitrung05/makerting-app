<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Mã hóa & xác thực cursor phân trang ổn định
 * (`CursorCodec`) cho `studio.query_data` và `studio.list_resources`.
 * =====================================================================
 *
 * Cursor gắn chặt với chữ ký `(entity, filters_hash, sorts, scope_hash)`.
 * Khi caller thay đổi bộ lọc, thứ tự sắp xếp, phạm vi quyền hoặc truyền
 * cursor hỏng → trả `null` để Executor báo `INVALID_CURSOR`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng `lastValues` + chữ ký ngữ cảnh truy vấn.
 * - OUTPUT: Chuỗi base64url cursor hoặc mảng `lastValues` đã xác thực.
 * =====================================================================
 */
class CursorCodec
{
    /**
     * CHỨC NĂNG: Mã hóa cursor base64url gắn chữ ký truy vấn.
     *
     * @param  array<string, mixed>  $lastValues
     * @param  list<array{field: string, direction: string}>  $sorts
     */
    public function encode(string $entity, array $filters, array $sorts, string $scopeHash, array $lastValues): string
    {
        $payload = [
            'v' => 1,
            's' => $this->signature($entity, $filters, $sorts, $scopeHash),
            'l' => $lastValues,
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * CHỨC NĂNG: Giải mã & đối chiếu chữ ký cursor (trả null nếu sai hoặc lệch điều kiện).
     *
     * @param  list<array{field: string, direction: string}>  $sorts
     * @return array<string, mixed>|null
     */
    public function decode(string $cursor, string $entity, array $filters, array $sorts, string $scopeHash): ?array
    {
        $clean = trim($cursor);
        if ($clean === '' || strlen($clean) > 2048) {
            return null;
        }

        $b64 = strtr($clean, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        $raw = base64_decode($b64, true);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1 || ! is_array($decoded['l'] ?? null)) {
            return null;
        }

        $expectedSig = $this->signature($entity, $filters, $sorts, $scopeHash);
        if (! is_string($decoded['s'] ?? null) || ! hash_equals($expectedSig, $decoded['s'])) {
            return null;
        }

        return $decoded['l'];
    }

    /**
     * CHỨC NĂNG: Tạo hash chữ ký ổn định cho `(entity, filters, sorts, scopeHash)`.
     *
     * @param  list<array{field: string, direction: string}>  $sorts
     */
    protected function signature(string $entity, array $filters, array $sorts, string $scopeHash): string
    {
        $canonical = json_encode([
            'entity'  => $entity,
            'filters' => $filters,
            'sorts'   => $sorts,
            'scope'   => $scopeHash,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

        return hash('sha256', $canonical);
    }
}
