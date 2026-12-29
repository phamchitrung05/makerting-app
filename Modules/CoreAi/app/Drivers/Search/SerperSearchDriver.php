<?php

namespace Modules\CoreAi\Drivers\Search;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\CoreAi\Contracts\CoreAiWebSearchContract;
use Modules\CoreAi\DTOs\AiImageSearchRequestDto;
use Modules\CoreAi\DTOs\AiImageSearchResponseDto;
use Modules\CoreAi\DTOs\AiVisualLensRequestDto;
use Modules\CoreAi\DTOs\AiWebSearchRequestDto;
use Modules\CoreAi\DTOs\AiWebSearchResponseDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\CoreAi\Models\AiProvider;
use Modules\CoreAi\Models\AiRun;
use Modules\CoreAi\Models\AiRunStep;
use Modules\CoreAi\Settings\AiSettings;
use Modules\Settings\Services\ModularSettingsService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Driver tìm kiếm Web, Hình ảnh & Thị giác Google Lens
 * qua Serper.dev (`SerperSearchDriver`, < 350 dòng).
 * =====================================================================
 *
 * Hỗ trợ đủ 3 endpoint chính thức của Serper:
 * 1. `POST /search` — tìm kiếm trang web & trích đoạn thông tin.
 * 2. `POST /images` — tìm kiếm tới 100 ảnh/lượt theo chủ đề & `site:`.
 * 3. `POST /lens`   — tìm kiếm ảnh tương tự bằng thị giác (Google Lens)
 *    từ URL ảnh công khai (vd Pin trên `i.pinimg.com/...`).
 *
 * Nguồn giải mã khóa API theo thứ tự ưu tiên:
 * `AiSettings::$serper_api_key` (mã hóa) → `AiProvider` (`key='serper'`) → `SERPER_API_KEY`.
 * =====================================================================
 */
class SerperSearchDriver implements CoreAiWebSearchContract
{
    public const PROVIDER_KEY = 'serper';

    public function __construct(
        private readonly SerperResponseParser $parser = new SerperResponseParser(),
    ) {}

    public function isConfigured(): bool
    {
        return $this->resolveApiKey() !== null;
    }

    public function searchWeb(AiWebSearchRequestDto $request): AiWebSearchResponseDto
    {
        $effectiveQuery = $request->buildEffectiveQuery();
        if ($effectiveQuery === '') {
            throw AiGatewayException::validation('Từ khóa tìm kiếm web không được để trống.');
        }

        $num = max(1, min(30, $request->num));
        $payload = [
            'q'   => $effectiveQuery,
            'num' => $num,
            'gl'  => strtolower(trim($request->country)) ?: 'vn',
            'hl'  => strtolower(trim($request->language)) ?: 'vi',
        ];

        $fallbackQuery = $this->parser->buildFreeTierFallbackQuery($request->query, $request->siteFilter);

        [$body, $latencyMs, $run, , $finalQuery] = $this->executeCall(
            endpoint: '/search',
            payload: $payload,
            module: $request->module,
            operation: $request->operation,
            runInput: $request->toRunInput(),
            initiatedBy: $request->initiatedBy,
            freeTierFallbackQuery: $fallbackQuery,
        );

        $items = $this->parser->parseWebItems($body, $num);
        $credits = max(1, (int) ($body['credits'] ?? 1));

        $response = new AiWebSearchResponseDto(
            query: $request->query,
            effectiveQuery: $finalQuery,
            items: $items,
            providerKey: self::PROVIDER_KEY,
            latencyMs: $latencyMs,
            creditsUsed: $credits,
            aiRunId: $run?->id,
            raw: $body,
        );

        $this->completeRun($run, $request->operation, $request->toRunInput(), $response->toRunOutput(), $latencyMs, $credits);

        return $response;
    }

    public function searchImages(AiImageSearchRequestDto $request): AiImageSearchResponseDto
    {
        $effectiveQuery = $request->buildEffectiveQuery();
        if ($effectiveQuery === '') {
            throw AiGatewayException::validation('Từ khóa tìm kiếm hình ảnh không được để trống.');
        }

        $num = max(1, min(100, $request->num));
        $page = max(1, min(10, $request->page));
        $payload = [
            'q'    => $effectiveQuery,
            'num'  => $num,
            'page' => $page,
            'gl'   => strtolower(trim($request->country)) ?: 'vn',
            'hl'   => strtolower(trim($request->language)) ?: 'vi',
        ];

        $fallbackQuery = $this->parser->buildFreeTierFallbackQuery($request->query, $request->siteFilter);

        [$body, $latencyMs, $run, $usedFallback, $finalQuery] = $this->executeCall(
            endpoint: '/images',
            payload: $payload,
            module: $request->module,
            operation: $request->operation,
            runInput: $request->toRunInput(),
            initiatedBy: $request->initiatedBy,
            freeTierFallbackQuery: $fallbackQuery,
        );

        $rawCount = $usedFallback ? min(100, max($num, 30)) : $num;
        $items = $this->parser->parseImageItems(is_array($body['images'] ?? null) ? $body['images'] : [], $rawCount);
        if ($usedFallback) {
            $items = $this->parser->refineFallbackImageItems($items, $request->siteFilter, $request->excludeTerms, $num);
        }
        $credits = max(1, (int) ($body['credits'] ?? 1));

        $response = new AiImageSearchResponseDto(
            query: $request->query,
            effectiveQuery: $finalQuery,
            items: $items,
            providerKey: self::PROVIDER_KEY,
            latencyMs: $latencyMs,
            creditsUsed: $credits,
            aiRunId: $run?->id,
            raw: $body,
        );

        $this->completeRun($run, $request->operation, $request->toRunInput(), $response->toRunOutput(), $latencyMs, $credits);

        return $response;
    }

    public function searchVisualLens(AiVisualLensRequestDto $request): AiImageSearchResponseDto
    {
        $cleanUrl = $this->parser->validatePublicImageUrl($request->imageUrl);
        $num = max(1, min(60, $request->num));

        $payload = [
            'url' => $cleanUrl,
            'gl'  => strtolower(trim($request->country)) ?: 'vn',
            'hl'  => strtolower(trim($request->language)) ?: 'vi',
        ];
        // Mặc định để Google Lens chạy thuần thị giác theo ảnh gốc (không gửi `q`) vì Serper `/lens`
        // kèm chuỗi tiêu đề dài sẽ lọc chữ quá gắt và trả về `organic: []`.
        if ($request->useQueryFilter && $request->queryHint !== null && trim($request->queryHint) !== '') {
            $payload['q'] = mb_substr(trim($request->queryHint), 0, 80);
        }

        [$body, $latencyMs, $run] = $this->executeCall(
            endpoint: '/lens',
            payload: $payload,
            module: $request->module,
            operation: $request->operation,
            runInput: $request->toRunInput(),
            initiatedBy: $request->initiatedBy,
        );

        $rawList = is_array($body['organic'] ?? null)
            ? $body['organic']
            : (is_array($body['visual_matches'] ?? null)
                ? $body['visual_matches']
                : (is_array($body['images'] ?? null) ? $body['images'] : []));

        $items = $this->parser->parseImageItems($rawList, $num);
        $credits = max(1, (int) ($body['credits'] ?? 1));

        $response = new AiImageSearchResponseDto(
            query: $cleanUrl,
            effectiveQuery: $request->queryHint ? "{$cleanUrl} ({$request->queryHint})" : $cleanUrl,
            items: $items,
            providerKey: self::PROVIDER_KEY,
            latencyMs: $latencyMs,
            creditsUsed: $credits,
            aiRunId: $run?->id,
            raw: $body,
        );

        $this->completeRun($run, $request->operation, $request->toRunInput(), $response->toRunOutput(), $latencyMs, $credits);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $runInput
     * @return array{0: array<string, mixed>, 1: int, 2: ?AiRun, 3: bool, 4: string}
     */
    protected function executeCall(
        string $endpoint,
        array $payload,
        string $module,
        string $operation,
        array $runInput,
        ?int $initiatedBy,
        ?string $freeTierFallbackQuery = null,
    ): array {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === null) {
            throw AiGatewayException::auth(
                'Chưa cấu hình Serper API Key cho tìm kiếm Web/Ảnh. Vui lòng thiết lập tại Cài đặt › AI hoặc biến môi trường SERPER_API_KEY.',
                ['provider' => self::PROVIDER_KEY],
            );
        }

        $baseUrl = rtrim($this->resolveBaseUrl(), '/');
        $timeout = max(5, (int) config('coreai.web_search.serper.timeout', 20));
        $run = $this->createRun($module, $operation, $baseUrl . $endpoint, $runInput, $initiatedBy);

        $startedAt = microtime(true);
        $usedFallback = false;
        $finalQuery = (string) ($payload['q'] ?? '');

        $sendRequest = static fn (array $reqPayload) => Http::baseUrl($baseUrl)
            ->timeout($timeout)
            ->withHeaders([
                'X-API-KEY'    => $apiKey,
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ])
            ->post($endpoint, $reqPayload);

        try {
            $httpRes = $sendRequest($payload);
            $status = $httpRes->status();
            $decoded = $httpRes->json();
            $body = is_array($decoded) ? $decoded : [];

            // Tự động chuyển sang truy vấn rút gọn nếu tài khoản Serper Free chặn tổ hợp toán tử `site:` / `-term`
            if (! $httpRes->successful() && isset($payload['q'])) {
                $firstErr = (string) ($body['message'] ?? $body['error'] ?? '');
                $cleanFallback = trim((string) ($freeTierFallbackQuery ?? ''));
                if (
                    $cleanFallback !== ''
                    && $cleanFallback !== $finalQuery
                    && $this->parser->isFreeTierQueryPatternError($status, $firstErr)
                ) {
                    $retryPayload = array_merge($payload, ['q' => $cleanFallback]);
                    $httpRes = $sendRequest($retryPayload);
                    $status = $httpRes->status();
                    $decoded = $httpRes->json();
                    $body = is_array($decoded) ? $decoded : [];
                    $usedFallback = true;
                    $finalQuery = $cleanFallback;
                }
            }
        } catch (ConnectionException $e) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->failRun($run, 'network', 'Lỗi kết nối tới Serper Search API: ' . $e->getMessage(), $latencyMs);
            throw AiGatewayException::network('Không thể kết nối Serper Search API: ' . $e->getMessage(), [
                'provider' => self::PROVIDER_KEY,
                'endpoint' => $endpoint,
            ]);
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        if (! $httpRes->successful()) {
            $errMsg = (string) ($body['message'] ?? $body['error'] ?? "HTTP {$status}");
            if ($status === 401 || $status === 403) {
                $this->failRun($run, 'auth', "Serper từ chối khóa API ({$status}): {$errMsg}", $latencyMs);
                throw AiGatewayException::auth("Serper API Key không hợp lệ hoặc hết quyền ({$status}): {$errMsg}", [
                    'provider' => self::PROVIDER_KEY,
                    'status'   => $status,
                ]);
            }
            if ($status === 429) {
                $this->failRun($run, 'rate_limit', "Serper vượt giới hạn tốc độ/quota: {$errMsg}", $latencyMs);
                throw AiGatewayException::rateLimit("Serper vượt giới hạn quota/tốc độ: {$errMsg}", [
                    'provider' => self::PROVIDER_KEY,
                    'status'   => $status,
                ]);
            }

            $this->failRun($run, 'provider_error', "Serper trả lỗi HTTP {$status}: {$errMsg}", $latencyMs);
            throw AiGatewayException::providerError("Serper Search API lỗi ({$status}): {$errMsg}", [
                'provider' => self::PROVIDER_KEY,
                'status'   => $status,
            ]);
        }

        return [$body, $latencyMs, $run, $usedFallback, $finalQuery];
    }

    private function resolveApiKey(): ?string
    {
        $settingsKey = $this->readAiSetting('serper_api_key');
        if (is_string($settingsKey) && trim($settingsKey) !== '') {
            return trim($settingsKey);
        }

        try {
            if (Schema::hasTable('ai_providers')) {
                $provider = AiProvider::query()->active()->where('key', self::PROVIDER_KEY)->first();
                $provKey = $provider?->apiKey();
                if (is_string($provKey) && trim($provKey) !== '') {
                    return trim($provKey);
                }
            }
        } catch (Throwable) {
            // Bỏ qua khi chạy unit test không nạp DB
        }

        $envKey = config('coreai.web_search.serper.api_key');

        return is_string($envKey) && trim($envKey) !== '' ? trim($envKey) : null;
    }

    private function resolveBaseUrl(): string
    {
        $fromSettings = $this->readAiSetting('serper_base_url');
        if (is_string($fromSettings) && trim($fromSettings) !== '') {
            return trim($fromSettings);
        }

        return (string) config('coreai.web_search.serper.base_url', 'https://google.serper.dev');
    }

    private function readAiSetting(string $property): mixed
    {
        try {
            if (! Schema::hasTable('settings')) {
                return null;
            }
            $registered = (array) config('settings.settings', []);
            if (! in_array(AiSettings::class, $registered, true)) {
                config(['settings.settings' => array_merge($registered, [AiSettings::class])]);
            }

            try {
                $settings = new AiSettings();
                $settings->refresh();

                return $settings->{$property} ?? null;
            } catch (\Spatie\LaravelSettings\Exceptions\MissingSettings) {
                if (app()->bound(ModularSettingsService::class)) {
                    app(ModularSettingsService::class)->get(AiSettings::group());
                    $fresh = new AiSettings();
                    $fresh->refresh();

                    return $fresh->{$property} ?? null;
                }
            }
        } catch (Throwable) {
            // Bỏ qua nếu bảng settings chưa được migrate trong test cô lập
        }

        return null;
    }

    /** @param array<string, mixed> $runInput */
    private function createRun(string $module, string $operation, string $endpointUrl, array $runInput, ?int $initiatedBy): ?AiRun
    {
        try {
            if (! Schema::hasTable('ai_runs')) {
                return null;
            }
            $run = AiRun::create([
                'module'                   => $module,
                'operation'                => $operation,
                'status'                   => AiRun::STATUS_QUEUED,
                'progress'                 => 0,
                'connection_snapshot_json' => [
                    'provider_key' => self::PROVIDER_KEY,
                    'driver'       => self::PROVIDER_KEY,
                    'endpoint'     => $endpointUrl,
                ],
                'input_json'   => $runInput,
                'initiated_by' => $initiatedBy,
            ]);
            $run->markRunning();

            return $run;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $runInput
     * @param  array<string, mixed>  $runOutput
     */
    private function completeRun(?AiRun $run, string $operation, array $runInput, array $runOutput, int $latencyMs, int $credits): void
    {
        if ($run === null) {
            return;
        }
        try {
            $diag = ['provider' => self::PROVIDER_KEY, 'latency_ms' => $latencyMs, 'credits' => $credits];
            $run->diagnostics_json = $diag;
            $run->markReady($runOutput);

            if (Schema::hasTable('ai_run_steps')) {
                AiRunStep::create([
                    'ai_run_id'        => $run->id,
                    'step_key'         => $operation,
                    'input_hash'       => AiRunStep::hashInput($runInput),
                    'status'           => AiRunStep::STATUS_READY,
                    'output_json'      => $runOutput,
                    'diagnostics_json' => $diag,
                    'latency_ms'       => $latencyMs,
                ]);
            }
        } catch (Throwable) {
            // Không chặn luồng chính nếu bảng telemetry phụ gặp lỗi
        }
    }

    private function failRun(?AiRun $run, string $code, string $message, int $latencyMs): void
    {
        if ($run === null) {
            return;
        }
        try {
            $run->diagnostics_json = ['provider' => self::PROVIDER_KEY, 'latency_ms' => $latencyMs];
            $run->markFailed($code, mb_substr($message, 0, 1000));
        } catch (Throwable) {
            // Bỏ qua lỗi ghi log thất bại
        }
    }
}
