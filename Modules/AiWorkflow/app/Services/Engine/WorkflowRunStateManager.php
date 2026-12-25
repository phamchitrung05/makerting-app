<?php

namespace Modules\AiWorkflow\Services\Engine;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa lược đồ `state_json` của `AiWorkflowRun` và
 * quản lý các phép cập nhật trạng thái an toàn (`WorkflowRunStateManager`).
 * =====================================================================
 *
 * Bảo đảm mọi phiên chạy Workflow luôn tuân thủ cấu trúc khóa chuẩn:
 * - `slots`: giá trị thông số hiện hành.
 * - `slots_meta`: nguồn gốc & trạng thái từng slot (`confirmed` | `inferred`, `updated_at`, `version`).
 * - `brief_version`: số phiên bản tăng tự động khi khách sửa thông số đã có hoặc có yêu cầu đổi mẫu.
 * - `followup_opted_out`: cờ đánh dấu khách đã xin tạm hoãn / từ chối nhắc.
 * - `_pending_specialist_attachments`: khay ảnh/tệp do Agent hậu trường tạo chờ Agent kênh gửi khách.
 * - `_executed_idempotency_keys`: khóa chống chạy trùng các Tool ghi DB trong cùng phiên.
 * =====================================================================
 */
class WorkflowRunStateManager
{
    public const KEY_SLOTS = 'slots';

    public const KEY_SLOTS_META = 'slots_meta';

    public const KEY_BRIEF_VERSION = 'brief_version';

    public const KEY_FOLLOWUP_OPTED_OUT = 'followup_opted_out';

    public const KEY_PENDING_ATTACHMENTS = '_pending_specialist_attachments';

    public const KEY_IDEMPOTENCY_KEYS = '_executed_idempotency_keys';

    public const SLOT_STATUS_CONFIRMED = 'confirmed';

    public const SLOT_STATUS_INFERRED = 'inferred';

    public const PATCH_UNSET_KEYS = '_unset_keys';

    public const PATCH_BUMP_BRIEF_VERSION = '_bump_brief_version';

    public const PATCH_APPEND_ATTACHMENTS = '_append_specialist_attachments';

    public const PATCH_CONSUME_ATTACHMENTS = '_consume_specialist_attachments';

    public const PATCH_RECORD_IDEMPOTENCY = '_record_idempotency';

    /**
     * CHỨC NĂNG: Khởi tạo khung `state_json` chuẩn cho một `AiWorkflowRun` mới.
     *
     * @param  array<string, mixed>  $seed
     * @return array<string, mixed>
     */
    public function initialState(array $seed = []): array
    {
        return $this->normalize($seed);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng `state_json` hiện có, bảo đảm đủ 6 khóa nền tảng đúng kiểu dữ liệu.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function normalize(array $state): array
    {
        $briefVersion = isset($state[self::KEY_BRIEF_VERSION]) && is_numeric($state[self::KEY_BRIEF_VERSION])
            ? max(1, (int) $state[self::KEY_BRIEF_VERSION])
            : 1;

        $state[self::KEY_SLOTS] = is_array($state[self::KEY_SLOTS] ?? null)
            ? $state[self::KEY_SLOTS]
            : [];
        $state[self::KEY_SLOTS_META] = is_array($state[self::KEY_SLOTS_META] ?? null)
            ? $state[self::KEY_SLOTS_META]
            : [];
        $state[self::KEY_BRIEF_VERSION] = $briefVersion;
        $state[self::KEY_FOLLOWUP_OPTED_OUT] = (bool) ($state[self::KEY_FOLLOWUP_OPTED_OUT] ?? false);
        $state[self::KEY_PENDING_ATTACHMENTS] = is_array($state[self::KEY_PENDING_ATTACHMENTS] ?? null)
            ? array_values($state[self::KEY_PENDING_ATTACHMENTS])
            : [];
        $state[self::KEY_IDEMPOTENCY_KEYS] = is_array($state[self::KEY_IDEMPOTENCY_KEYS] ?? null)
            ? $state[self::KEY_IDEMPOTENCY_KEYS]
            : [];

        return $state;
    }

    /**
     * CHỨC NĂNG: Gộp `statePatch` từ bước thực thi node vào `state_json` theo chuẩn.
     *
     * Tự động xử lý:
     * - Tăng `brief_version` khi một slot đã tồn tại bị đổi sang giá trị mới (hoặc có cờ `_bump_brief_version`).
     * - Cập nhật `slots_meta` cho các slot mới/thay đổi.
     * - Xóa các khóa bị vô hiệu hóa (`_unset_keys`).
     * - Xếp/dọn khay tệp đính kèm hậu trường (`_append_specialist_attachments` / `_consume_specialist_attachments`).
     * - Ghi nhận khóa idempotency (`_record_idempotency`).
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public function mergePatch(array $state, array $patch): array
    {
        $state = $this->normalize($state);
        if ($patch === []) {
            return $state;
        }

        $nowIso = now()->toIso8601String();
        $forceBump = (bool) ($patch[self::PATCH_BUMP_BRIEF_VERSION] ?? false);
        $incomingSlots = is_array($patch[self::KEY_SLOTS] ?? null) ? $patch[self::KEY_SLOTS] : null;
        $incomingSlotsMeta = is_array($patch[self::KEY_SLOTS_META] ?? null) ? $patch[self::KEY_SLOTS_META] : null;

        $mutatedExistingSlot = false;
        $touchedSlotKeys = [];

        if ($incomingSlots !== null) {
            foreach ($incomingSlots as $slotKey => $newValue) {
                $slotKeyStr = (string) $slotKey;
                $hadValue = array_key_exists($slotKeyStr, $state[self::KEY_SLOTS])
                    && $state[self::KEY_SLOTS][$slotKeyStr] !== null
                    && $state[self::KEY_SLOTS][$slotKeyStr] !== '';

                if ($hadValue && $this->valuesDiffer($state[self::KEY_SLOTS][$slotKeyStr], $newValue)) {
                    $mutatedExistingSlot = true;
                }

                if (! $hadValue || $this->valuesDiffer($state[self::KEY_SLOTS][$slotKeyStr] ?? null, $newValue)) {
                    $touchedSlotKeys[] = $slotKeyStr;
                }
            }
        }

        if (isset($patch[self::KEY_BRIEF_VERSION]) && is_numeric($patch[self::KEY_BRIEF_VERSION])) {
            $state[self::KEY_BRIEF_VERSION] = max($state[self::KEY_BRIEF_VERSION], (int) $patch[self::KEY_BRIEF_VERSION]);
        } elseif ($forceBump || $mutatedExistingSlot) {
            $state[self::KEY_BRIEF_VERSION] = $state[self::KEY_BRIEF_VERSION] + 1;
        }

        $currentVersion = (int) $state[self::KEY_BRIEF_VERSION];

        if ($incomingSlots !== null) {
            $state[self::KEY_SLOTS] = array_merge($state[self::KEY_SLOTS], $incomingSlots);

            foreach ($touchedSlotKeys as $slotKeyStr) {
                if ($state[self::KEY_SLOTS][$slotKeyStr] === null || $state[self::KEY_SLOTS][$slotKeyStr] === '') {
                    continue;
                }

                $providedMeta = is_array($incomingSlotsMeta[$slotKeyStr] ?? null)
                    ? $incomingSlotsMeta[$slotKeyStr]
                    : [];
                $status = $this->normalizeSlotStatus($providedMeta['status'] ?? self::SLOT_STATUS_CONFIRMED);
                $state[self::KEY_SLOTS_META][$slotKeyStr] = array_filter([
                    'status'     => $status,
                    'updated_at' => (string) ($providedMeta['updated_at'] ?? $nowIso),
                    'version'    => isset($providedMeta['version']) && is_numeric($providedMeta['version'])
                        ? (int) $providedMeta['version']
                        : $currentVersion,
                    'source'     => isset($providedMeta['source']) && trim((string) $providedMeta['source']) !== ''
                        ? trim((string) $providedMeta['source'])
                        : null,
                ], static fn (mixed $v): bool => $v !== null);
            }
        }

        if ($incomingSlotsMeta !== null) {
            foreach ($incomingSlotsMeta as $slotKey => $metaEntry) {
                if (! is_array($metaEntry)) {
                    continue;
                }

                $slotKeyStr = (string) $slotKey;
                $existingMeta = is_array($state[self::KEY_SLOTS_META][$slotKeyStr] ?? null)
                    ? $state[self::KEY_SLOTS_META][$slotKeyStr]
                    : [];

                $state[self::KEY_SLOTS_META][$slotKeyStr] = array_filter([
                    'status'     => $this->normalizeSlotStatus($metaEntry['status'] ?? ($existingMeta['status'] ?? self::SLOT_STATUS_CONFIRMED)),
                    'updated_at' => (string) ($metaEntry['updated_at'] ?? ($existingMeta['updated_at'] ?? $nowIso)),
                    'version'    => isset($metaEntry['version']) && is_numeric($metaEntry['version'])
                        ? (int) $metaEntry['version']
                        : (int) ($existingMeta['version'] ?? $currentVersion),
                    'source'     => isset($metaEntry['source'])
                        ? (trim((string) $metaEntry['source']) ?: null)
                        : ($existingMeta['source'] ?? null),
                ], static fn (mixed $v): bool => $v !== null);
            }
        }

        if (is_array($patch[self::PATCH_UNSET_KEYS] ?? null)) {
            foreach ($patch[self::PATCH_UNSET_KEYS] as $unsetKey) {
                $cleanKey = trim((string) $unsetKey);
                if ($cleanKey !== '' && ! in_array($cleanKey, [self::KEY_SLOTS, self::KEY_SLOTS_META, self::KEY_BRIEF_VERSION, self::KEY_FOLLOWUP_OPTED_OUT, self::KEY_IDEMPOTENCY_KEYS], true)) {
                    unset($state[$cleanKey]);
                }
            }
        }

        if ((bool) ($patch[self::PATCH_CONSUME_ATTACHMENTS] ?? false)) {
            $state[self::KEY_PENDING_ATTACHMENTS] = [];
        }

        if (is_array($patch[self::PATCH_APPEND_ATTACHMENTS] ?? null) && $patch[self::PATCH_APPEND_ATTACHMENTS] !== []) {
            $state[self::KEY_PENDING_ATTACHMENTS] = $this->mergeUniqueAttachments(
                $state[self::KEY_PENDING_ATTACHMENTS],
                $patch[self::PATCH_APPEND_ATTACHMENTS],
            );
        }

        if (is_array($patch[self::PATCH_RECORD_IDEMPOTENCY] ?? null)) {
            $idemKey = trim((string) ($patch[self::PATCH_RECORD_IDEMPOTENCY]['key'] ?? ''));
            if ($idemKey !== '') {
                $state[self::KEY_IDEMPOTENCY_KEYS][$idemKey] = [
                    'recorded_at'   => $nowIso,
                    'brief_version' => $currentVersion,
                    'result'        => $patch[self::PATCH_RECORD_IDEMPOTENCY]['result'] ?? null,
                ];
            }
        }

        $reservedPatchKeys = [
            self::KEY_SLOTS,
            self::KEY_SLOTS_META,
            self::KEY_BRIEF_VERSION,
            self::PATCH_UNSET_KEYS,
            self::PATCH_BUMP_BRIEF_VERSION,
            self::PATCH_APPEND_ATTACHMENTS,
            self::PATCH_CONSUME_ATTACHMENTS,
            self::PATCH_RECORD_IDEMPOTENCY,
        ];

        foreach ($patch as $key => $value) {
            if (in_array($key, $reservedPatchKeys, true)) {
                continue;
            }

            if ($key === self::KEY_FOLLOWUP_OPTED_OUT) {
                $state[self::KEY_FOLLOWUP_OPTED_OUT] = (bool) $value;
            } elseif ($key === self::KEY_PENDING_ATTACHMENTS) {
                $state[self::KEY_PENDING_ATTACHMENTS] = is_array($value) ? array_values($value) : [];
            } elseif ($key === self::KEY_IDEMPOTENCY_KEYS) {
                $state[self::KEY_IDEMPOTENCY_KEYS] = is_array($value)
                    ? array_merge($state[self::KEY_IDEMPOTENCY_KEYS], $value)
                    : $state[self::KEY_IDEMPOTENCY_KEYS];
            } else {
                $state[$key] = $value;
            }
        }

        return $this->normalize($state);
    }

    /**
     * CHỨC NĂNG: Dựng một bản ghi metadata chuẩn cho slot.
     *
     * @return array{status: string, updated_at: string, version: int, source?: string}
     */
    public function buildSlotMetaEntry(
        string $status = self::SLOT_STATUS_CONFIRMED,
        int $version = 1,
        ?string $source = null,
    ): array {
        $entry = [
            'status'     => $this->normalizeSlotStatus($status),
            'updated_at' => now()->toIso8601String(),
            'version'    => max(1, $version),
        ];

        if ($source !== null && trim($source) !== '') {
            $entry['source'] = trim($source);
        }

        return $entry;
    }

    /**
     * CHỨC NĂNG: Trả về phiên bản brief hiện tại của Run (`>= 1`).
     *
     * @param  array<string, mixed>  $state
     */
    public function briefVersion(array $state): int
    {
        return isset($state[self::KEY_BRIEF_VERSION]) && is_numeric($state[self::KEY_BRIEF_VERSION])
            ? max(1, (int) $state[self::KEY_BRIEF_VERSION])
            : 1;
    }

    /**
     * CHỨC NĂNG: Kiểm tra khách hàng đã yêu cầu tạm hoãn / từ chối nhắc trong phiên hay chưa.
     *
     * @param  array<string, mixed>  $state
     */
    public function isFollowupOptedOut(array $state): bool
    {
        return (bool) ($state[self::KEY_FOLLOWUP_OPTED_OUT] ?? false);
    }

    /**
     * CHỨC NĂNG: Lấy danh sách tệp đính kèm đang chờ Agent kênh bàn giao gửi ra cho khách.
     *
     * @param  array<string, mixed>  $state
     * @return list<array<string, mixed>>
     */
    public function pendingAttachments(array $state): array
    {
        $raw = $state[self::KEY_PENDING_ATTACHMENTS] ?? [];

        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    /**
     * CHỨC NĂNG: Kiểm tra khóa idempotency đã từng được thực thi thành công trong phiên chưa.
     *
     * @param  array<string, mixed>  $state
     */
    public function hasIdempotencyKey(array $state, string $key): bool
    {
        $cleanKey = trim($key);
        if ($cleanKey === '') {
            return false;
        }

        $bag = $state[self::KEY_IDEMPOTENCY_KEYS] ?? [];

        return is_array($bag) && array_key_exists($cleanKey, $bag);
    }

    /**
     * CHỨC NĂNG: Đọc lại bản ghi kết quả đã lưu của khóa idempotency.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>|null
     */
    public function getIdempotencyRecord(array $state, string $key): ?array
    {
        $cleanKey = trim($key);
        $bag = $state[self::KEY_IDEMPOTENCY_KEYS] ?? [];
        if ($cleanKey === '' || ! is_array($bag) || ! is_array($bag[$cleanKey] ?? null)) {
            return null;
        }

        return $bag[$cleanKey];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa nhãn trạng thái slot (`confirmed` | `inferred`).
     */
    private function normalizeSlotStatus(mixed $status): string
    {
        $clean = strtolower(trim((string) $status));

        return $clean === self::SLOT_STATUS_INFERRED
            ? self::SLOT_STATUS_INFERRED
            : self::SLOT_STATUS_CONFIRMED;
    }

    /**
     * CHỨC NĂNG: So sánh 2 giá trị slot có thực sự khác nhau không (tránh tăng `brief_version` giả).
     */
    private function valuesDiffer(mixed $old, mixed $new): bool
    {
        if (is_numeric($old) && is_numeric($new)) {
            return (float) $old !== (float) $new;
        }

        if (is_string($old) && is_string($new)) {
            return mb_strtolower(trim($old), 'UTF-8') !== mb_strtolower(trim($new), 'UTF-8');
        }

        return $old !== $new;
    }

    /**
     * CHỨC NĂNG: Gom các tệp đính kèm từ danh sách khóa `state.<key>.attachments` chỉ định tường minh.
     *
     * @param  array<string, mixed>  $state
     * @return list<array<string, mixed>>
     */
    public function collectAttachmentsFromStateKeys(array $state, mixed $stateKeys): array
    {
        if (is_string($stateKeys)) {
            $stateKeys = array_filter(array_map('trim', explode(',', $stateKeys)));
        }
        if (! is_array($stateKeys) || $stateKeys === []) {
            return [];
        }

        $collected = [];
        foreach ($stateKeys as $key) {
            $k = trim((string) $key);
            if ($k !== '' && is_array($state[$k]['attachments'] ?? null)) {
                foreach ($state[$k]['attachments'] as $att) {
                    if (is_array($att)) {
                        $collected[] = $att;
                    }
                }
            }
        }

        return $collected;
    }

    /**
     * CHỨC NĂNG: Hợp nhất danh sách tệp đính kèm và khử trùng lặp theo `media_asset_id` hoặc `url`.
     *
     * @param  list<array<string, mixed>>  $existing
     * @param  list<array<string, mixed>>  $incoming
     * @return list<array<string, mixed>>
     */
    public function mergeUniqueAttachments(array $existing, array $incoming): array
    {
        $merged = [];
        $seen = [];

        foreach (array_merge($existing, $incoming) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $dedupeId = ! empty($item['media_asset_id'])
                ? 'asset:' . (string) $item['media_asset_id']
                : (! empty($item['url']) ? 'url:' . (string) $item['url'] : md5((string) json_encode($item)));

            if (isset($seen[$dedupeId])) {
                continue;
            }

            $seen[$dedupeId] = true;
            $merged[] = $item;
        }

        return $merged;
    }
}
