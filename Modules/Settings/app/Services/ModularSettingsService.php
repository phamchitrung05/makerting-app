<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Settings\Registries\SettingsRegistry;
use Modules\Settings\Settings\GeneralSettings;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Spatie\LaravelSettings\Exceptions\SettingAlreadyExists;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\LaravelSettings\Settings;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối đọc/ghi cấu hình module qua Spatie Settings,
 * khóa phiên bản (optimistic lock -> HTTP 409) và che trường bí mật.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - describe()         : liệt kê group kèm metadata.
 * - get()              : đọc group -> mảng {values(đã che), version, meta}.
 * - update()           : ghi group với khóa version.
 * - maskSecrets()      : biến secret thành {name}_configured cờ bool.
 * - buildWritePayload(): tách secret rỗng ra khỏi payload ghi.
 * - load()                  : nạp/cache instance Settings của group (tự bù key thiếu).
 * - syncMissingProperties() : đồng bộ các key còn thiếu từ defaults() xuống bảng settings.
 * - ensureRegistered()      : thêm class vào config('settings.settings').
 * - currentVersion()   : đọc version trong transaction.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : group string, payload array, expected_version int.
 * - OUTPUT: mảng payload đã mask / JsonResponse 409.
 * =====================================================================
 */
class ModularSettingsService
{
    /**
     * Cache instance Settings trong phạm vi 1 HTTP request để tránh
     * resolve DB lặp lại khi vừa get() vừa update() cùng group.
     *
     * @var array<string, Settings>
     */
    private array $requestCache = [];

    public function __construct(private readonly SettingsRegistry $registry) {}

    /**
     * CHỨC NĂNG: Metadata tất cả group settings đã đăng ký.
     * INPUT: không. OUTPUT: array<int,array>. SIDE EFFECT: không.
     */
    public function describe(): array
    {
        return $this->registry->describe();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc một nhóm cài đặt, che secret, kèm version hiện tại
     * =====================================================================
     * INPUT: $group string.
     * OUTPUT: array{group,version,values,secrets} — values đã mask secret.
     * SIDE EFFECT: ghi requestCache[group].
     * EXCEPTION: InvalidArgumentException nếu group chưa đăng ký.
     * =====================================================================
     */
    public function get(string $group): array
    {
        $settings = $this->load($group);
        $values = $settings->toArray();
        $secrets = $this->contractOf($group)::secretProperties();

        return [
            'group' => $group,
            'version' => (int) ($values['version'] ?? 1),
            'values' => $this->maskSecrets($values, $secrets),
            'secrets' => $secrets,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc thông tin công khai của hệ thống/cửa hàng (nhóm `site`)
     * dùng chung cho Public Frontend API và AI Agent Tool.
     * =====================================================================
     * - Chỉ trả về các key nằm trong `GeneralSettings::publicKeys()`
     *   (chặn tuyệt đối key nội bộ như `version`, `activity_log` hoặc nhóm nhạy cảm).
     * - Nếu DB chưa seed nhóm `site`, tự động fallback về `GeneralSettings::defaults()`.
     *
     * @param  array<int, string>|string|null  $keys
     * @return array<string, mixed>
     */
    public function getPublicSiteInfo(array|string|null $keys = null): array
    {
        return $this->getPublicSettings(GeneralSettings::group(), $keys);
    }

    /**
     * Lấy cấu trúc schema (label, mô tả, default, cờ public/ai_readable) đã đăng ký.
     *
     * @return array<string, mixed>
     */
    public function getSettingsSchema(?string $group = null): array
    {
        return $this->registry->getSchema($group);
    }

    /**
     * Đọc các key được đánh dấu `public = true` (và không phải secret) của một hoặc toàn bộ nhóm.
     * Dùng chung cho Public Frontend API.
     *
     * @param  array<int, string>|string|null  $keys
     * @return array<string, mixed>
     */
    public function getPublicSettings(?string $group = null, array|string|null $keys = null): array
    {
        $entries = $this->getFilteredSettingsByFlag('public', $group, $keys);

        if ($group !== null) {
            return array_map(static fn (array $item): mixed => $item['value'], $entries);
        }

        $grouped = [];
        foreach ($entries as $item) {
            $grouped[$item['group']][$item['key']] = $item['value'];
        }

        return $grouped;
    }

    /**
     * Đọc các key được đánh dấu `ai_readable = true` (kèm `label`, `description`, `value`)
     * để cung cấp ngữ cảnh chuẩn xác cho AI Agent Tool.
     *
     * @param  array<int, string>|string|null  $keys
     * @return array<string, array{group: string, key: string, label: string, description: ?string, value: mixed}>
     */
    public function getAiReadableSettings(?string $group = null, array|string|null $keys = null): array
    {
        return $this->getFilteredSettingsByFlag('ai_readable', $group, $keys);
    }

    /**
     * @param  array<int, string>|string|null  $keys
     * @return array<string, array{group: string, key: string, label: string, description: ?string, value: mixed}>
     */
    private function getFilteredSettingsByFlag(string $flag, ?string $group = null, array|string|null $keys = null): array
    {
        $requested = null;
        if ($keys !== null && $keys !== []) {
            $requested = array_values(array_filter(array_map(
                static fn ($k): string => trim((string) $k),
                is_array($keys) ? $keys : [$keys]
            ), static fn (string $k): bool => $k !== ''));
        }

        $schemas = $group !== null
            ? ($this->registry->getSchema($group) !== [] ? [$group => $this->registry->getSchema($group)] : [])
            : $this->registry->getSchema();

        $results = [];
        foreach ($schemas as $groupKey => $schema) {
            $fields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];
            if ($fields === []) {
                continue;
            }

            $defaults = $this->registry->has($groupKey)
                ? $this->registry->resolveOrFail($groupKey)::defaults()
                : [];

            try {
                $values = $this->registry->has($groupKey)
                    ? $this->load($groupKey)->toArray()
                    : $defaults;
            } catch (Throwable) {
                $values = $defaults;
            }

            foreach ($fields as $fieldKey => $def) {
                if (! is_array($def) || empty($def[$flag]) || ! empty($def['secret'])) {
                    continue;
                }
                if ($requested !== null && ! in_array($fieldKey, $requested, true)) {
                    continue;
                }

                $mapKey = $group !== null ? $fieldKey : "{$groupKey}.{$fieldKey}";
                $results[$mapKey] = [
                    'group'       => $groupKey,
                    'key'         => $fieldKey,
                    'label'       => (string) ($def['label'] ?? $fieldKey),
                    'description' => isset($def['description']) ? (string) $def['description'] : null,
                    'value'       => array_key_exists($fieldKey, $values)
                        ? $values[$fieldKey]
                        : ($def['default'] ?? ($defaults[$fieldKey] ?? null)),
                ];
            }
        }

        return $results;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật một nhóm cài đặt với khóa phiên bản lạc quan
     * =====================================================================
     * INPUT:
     * - $group           : khóa nhóm.
     * - $payload         : map property=>giá trị mới (đã qua FormRequest).
     * - $expectedVersion : version client tin là mới nhất.
     *
     * OUTPUT: array payload sau update (đã mask) + version mới,
     *         hoặc JsonResponse 409 khi version lệch.
     *
     * SIDE EFFECT: DB transaction + lockForUpdate; fill+save upsert payload.
     * TRANSACTION: toàn bộ đọc->so version->ghi trong 1 transaction.
     * EXCEPTION: InvalidArgumentException khi group chưa đăng ký.
     * =====================================================================
     */
    public function update(string $group, array $payload, int $expectedVersion)
    {
        $secrets = $this->contractOf($group)::secretProperties();

        [$writePayload, $secretsTouched] = $this->buildWritePayload($payload, $secrets);

        return DB::transaction(function () use ($group, $writePayload, $expectedVersion, $secrets, $secretsTouched) {
            $current = $this->currentVersion($group);

            if ($current !== $expectedVersion) {
                return BaseResponse::error(
                    'Cấu hình đã bị người khác sửa trước. Tải lại trang để lấy phiên bản mới.',
                    409,
                    ['version' => $current],
                );
            }

            /** @var Settings $settings */
            $settings = $this->load($group, fresh: true);

            $settings->version = $current + 1;

            // Chỉ ghi các property class Settings khai báo — chặn key lạ làm
            // fill() ném Error/TypeError (config, mapper, loaded, version...).
            $allowedProps = array_keys($this->contractOf($group)::validationRules());
            $safePayload = array_intersect_key($writePayload, array_flip($allowedProps));

            // Snapshot giá trị CŨ trước khi fill (đã mask secret) để audit.
            $before = $this->maskSecrets($settings->toArray(), $secrets);

            if (! empty($safePayload)) {
                $settings->fill($safePayload);
            }

            $settings->save();

            unset($this->requestCache[$group]);
            app()->forgetInstance($this->contractOf($group));

            $values = $settings->toArray();
            $maskedAfter = $this->maskSecrets($values, $secrets);

            // Ghi audit log (DoD P1-03): ai đổi config nào, trước/sau,
            // field nào thay đổi — secret chỉ lưu cờ configured, KHÔNG lộ giá trị.
            $this->writeAuditLog($group, $before, $maskedAfter, $secretsTouched);

            return [
                'group' => $group,
                'version' => (int) ($values['version'] ?? ($current + 1)),
                'values' => $maskedAfter,
                'secrets' => $secrets,
            ];
        });
    }

    /* =====================================================================
     * Helpers nội bộ
     * ===================================================================== */

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ tự động các key còn thiếu trong bảng `settings` từ
     * `defaults()` & khai báo property của các Settings class đã đăng ký.
     * =====================================================================
     * - Khi `$group === null`: duyệt toàn bộ nhóm trong `SettingsRegistry`.
     * - Chỉ truy vấn 1 SELECT/group để tìm key thiếu; tôn trọng `encrypted()`
     *   của Spatie Settings và bỏ qua an toàn khi có race `SettingAlreadyExists`.
     *
     * INPUT: ?string $group (null = tất cả các nhóm đã đăng ký).
     * OUTPUT: array<string, list<string>> map group => danh sách key vừa bổ sung.
     * SIDE EFFECT: INSERT các dòng còn thiếu vào bảng `settings`, xóa instance cache.
     * =====================================================================
     *
     * @return array<string, list<string>>
     */
    public function syncMissingProperties(?string $group = null): array
    {
        $groups = $group !== null ? [$group] : $this->registry->groups();
        $migrator = app(SettingsMigrator::class);
        $synced = [];

        foreach ($groups as $targetGroup) {
            $class = $this->ensureRegistered($targetGroup);
            $defaults = $this->resolveDefaultProperties($class);

            $existing = SettingsProperty::query()
                ->where('group', $targetGroup)
                ->pluck('name')
                ->all();

            $existingMap = array_flip($existing);
            $encrypted = $class::encrypted();
            $added = [];

            foreach ($defaults as $name => $defaultValue) {
                if (isset($existingMap[$name])) {
                    continue;
                }

                try {
                    $migrator->add(
                        "{$targetGroup}.{$name}",
                        $defaultValue,
                        in_array($name, $encrypted, true),
                    );
                    $added[] = $name;
                } catch (SettingAlreadyExists) {
                    // Request đồng thời khác đã vừa tạo dòng này — an toàn bỏ qua.
                }
            }

            if ($added !== []) {
                app()->forgetInstance($class);
                unset($this->requestCache[$targetGroup]);
            }

            $synced[$targetGroup] = $added;
        }

        return $synced;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp (hoặc lấy cache) instance Settings của group
     * =====================================================================
     * - $fresh=false: trả requestCache (1 lần resolve DB/request).
     * - $fresh=true : tạo instance mới và force loadValues lại — chặn cả
     *   stale-cache lẫn scoped-instance khi update() cần đọc version thật.
     * - Tự đồng bộ key còn thiếu trong nhánh `catch (MissingSettings)` để không
     *   gây query thừa khi DB đã đủ dữ liệu.
     * INPUT: $group string; $fresh bool.
     * OUTPUT: Settings instance đã load từ DB.
     * SIDE EFFECT: đăng ký class vào config settings + ghi requestCache.
     * =====================================================================
     */
    private function load(string $group, bool $fresh = false): Settings
    {
        if (! $fresh && isset($this->requestCache[$group])) {
            return $this->requestCache[$group];
        }

        $class = $this->ensureRegistered($group);

        try {
            $settings = $this->resolveSettingsInstance($class, $fresh);
        } catch (MissingSettings) {
            $this->syncMissingProperties($group);
            app()->forgetInstance($class);
            $settings = $this->resolveSettingsInstance($class, true);
        }

        return $this->requestCache[$group] = $settings;
    }

    /**
     * CHỨC NĂNG: Khởi tạo hoặc lấy instance Spatie Settings của class đích.
     * INPUT: class-string<Settings> $class, bool $fresh. OUTPUT: Settings.
     */
    private function resolveSettingsInstance(string $class, bool $fresh): Settings
    {
        if ($fresh) {
            // Tạo instance mới (không qua scoped container) để tránh dùng
            // lại instance đã loaded (giá trị cũ) của request khác.
            $settings = new $class();
            // Buộc loadValues() gọi lại DB — bỏ qua flag loaded của scoped.
            $settings->refresh();

            return $settings;
        }

        /** @var Settings $settings */
        $settings = app($class);
        // Ép Spatie nạp giá trị (lazy-load) ngay bên trong khối try/catch của load()
        // để bắt MissingSettings và tự đồng bộ key thiếu khi cần.
        $settings->toArray();

        return $settings;
    }

    /**
     * CHỨC NĂNG: Tổng hợp đầy đủ map `property => defaultValue` của 1 Settings class
     * (gộp `version => 1`, `$class::defaults()` và fallback theo kiểu cho mọi public property).
     * INPUT: class-string<Settings> $class. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    private function resolveDefaultProperties(string $class): array
    {
        $declaredDefaults = $class::defaults();
        $resolved = ['version' => 1];

        foreach ($declaredDefaults as $name => $value) {
            $resolved[$name] = $value;
        }

        $reflection = new ReflectionClass($class);
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || $property->getDeclaringClass()->getName() === Settings::class) {
                continue;
            }

            $name = $property->getName();
            if (array_key_exists($name, $resolved)) {
                continue;
            }

            if ($property->hasDefaultValue()) {
                $resolved[$name] = $property->getDefaultValue();

                continue;
            }

            $type = $property->getType();
            if ($type instanceof ReflectionNamedType) {
                $resolved[$name] = $type->allowsNull()
                    ? null
                    : match ($type->getName()) {
                        'array' => [],
                        'bool' => false,
                        'int' => 0,
                        'float' => 0.0,
                        'string' => '',
                        default => null,
                    };
            } else {
                $resolved[$name] = null;
            }
        }

        return $resolved;
    }

    /**
     * CHỨC NĂNG: Đảm bảo class của group được Spatie biết để `new $class()`
     * load đúng repository — thêm vào config('settings.settings') nếu thiếu.
     * INPUT: $group string. OUTPUT: class-string. SIDE EFFECT: merge config.
     */
    private function ensureRegistered(string $group): string
    {
        $class = $this->registry->resolveOrFail($group);

        $registered = config('settings.settings', []);
        if (! in_array($class, $registered, true)) {
            config(['settings.settings' => array_merge($registered, [$class])]);
        }

        return $class;
    }

    /**
     * CHỨC NĂNG: Lấy contract class của group (đã resolveOrFail).
     * INPUT: $group string. OUTPUT: class-string<ModularSettingsContract>.
     */
    private function contractOf(string $group): string
    {
        return $this->registry->resolveOrFail($group);
    }

    /**
     * CHỨC NĂNG: Đọc version hiện tại của group thẳng từ bảng settings
     * trong transaction (lockForUpdate); mặc định 1 khi chưa có row.
     * INPUT: $group string. OUTPUT: int.
     * SIDE EFFECT: SELECT ... FOR UPDATE (trong transaction của update()).
     */
    private function currentVersion(string $group): int
    {
        // Khóa tất cả row của group để chặn update đồng thời chen vào.
        SettingsProperty::query()
            ->where('group', $group)
            ->lockForUpdate()
            ->get(['name']);

        $row = SettingsProperty::query()
            ->where('group', $group)
            ->where('name', 'version')
            ->first(['payload']);

        if ($row === null) {
            return 1; // Chưa seed -> version khởi đầu.
        }

        $decoded = json_decode($row->payload, true);

        return (int) (is_numeric($decoded) ? $decoded : ($decoded['value'] ?? 1));
    }

    /**
     * CHỨC NĂNG: Thay từng secret bằng cờ '{name}_configured' => bool và
     * xóa key giá trị thật khỏi payload trả ra.
     * INPUT: $values array, $secrets array<int,string>.
     * OUTPUT: array payload đã che. SIDE EFFECT: không.
     */
    private function maskSecrets(array $values, array $secrets): array
    {
        foreach ($secrets as $name) {
            $values[$name . '_configured'] = filled($values[$name] ?? null);
            unset($values[$name]);
        }

        return $values;
    }

    /**
     * CHỨC NĂNG: Tách ra payload thực sự ghi — loại key version + key cờ
     * '{name}_configured' + bỏ secret khi client gửi rỗng/null (giữ cũ).
     * INPUT: $payload array, $secrets array<int,string>.
     * OUTPUT: [writePayload, secretsTouched] — secretsTouched cho log.
     * SIDE EFFECT: không.
     */
    private function buildWritePayload(array $payload, array $secrets): array
    {
        // Property nội bộ của Spatie Settings — client KHÔNG được ghi vào,
        // gửi vào sẽ làm fill() ném Error/TypeError (ghi đè config/mapper).
        $internal = [
            'version', 'config', 'mapper', 'configInitialized', 'loaded',
            'originalValues', 'settingsConfig', 'fresh', 'requestCache',
        ];
        foreach ($internal as $k) {
            unset($payload[$k]);
        }

        $secretsTouched = [];

        foreach ($secrets as $name) {
            unset($payload[$name . '_configured']);

            if (array_key_exists($name, $payload)) {
                $raw = $payload[$name];
                if ($raw === null || $raw === '') {
                    unset($payload[$name]); // Giữ giá trị cũ.
                } else {
                    $secretsTouched[] = $name;
                }
            }
        }

        return [$payload, $secretsTouched];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ghi một dòng audit log vào activity_log khi admin đổi config.
     * =====================================================================
     * So sánh $before/$after (đã mask secret) chỉ lấy các field THAY ĐỔI;
     * secret chỉ lưu tên + cờ configured — TUYỆT ĐỐI không ghi giá trị thật.
     * Bỏ qua hoàn toàn nếu không có field nào đổi (chỉ bump version).
     *
     * INPUT :
     *   - string $group        — khóa nhóm settings.
     *   - array  $before       — toàn bộ values CŨ (đã mask secret).
     *   - array  $after        — toàn bộ values MỚI (đã mask secret).
     *   - array  $secretsTouched — secret nào được ghi mới (giá trị luôn che).
     *
     * OUTPUT: void.
     * SIDE EFFECT: INSERT activity_log (causer = user đăng nhập nếu có).
     * =====================================================================
     */
    private function writeAuditLog(string $group, array $before, array $after, array $secretsTouched): void
    {
        // Chỉ giữ field thực sự đổi — bỏ 'version' vì nó luôn +1, không phải
        // thay đổi nghiệp vụ mà admin cố tình cấu hình.
        unset($before['version'], $after['version']);

        $changed = [];
        foreach ($after as $key => $newVal) {
            $oldVal = $before[$key] ?? null;
            if ($oldVal !== $newVal) {
                $changed[$key] = ['old' => $oldVal, 'new' => $newVal];
            }
        }
        // Field chỉ có trong before (bị xóa) cũng tính là đổi.
        foreach ($before as $key => $oldVal) {
            if (! array_key_exists($key, $after)) {
                $changed[$key] = ['old' => $oldVal, 'new' => null];
            }
        }

        if ($changed === []) {
            return; // Không có thay đổi nghiệp vụ -> không spam log.
        }

        try {
            activity()
                ->event('updated')
                ->withProperties([
                    'settings_group' => $group,
                    'changes' => $changed,
                    'secrets_touched' => array_values($secretsTouched),
                    'changed_fields' => array_keys($changed),
                ])
                ->log("settings.{$group}.updated");
        } catch (\Throwable $e) {
            // Audit lỗi không được làm hỏng việc lưu settings — chỉ log warning.
            \Illuminate\Support\Facades\Log::warning('settings audit log failed', [
                'group' => $group,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
