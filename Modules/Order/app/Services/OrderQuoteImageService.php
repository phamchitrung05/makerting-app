<?php

namespace Modules\Order\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Order\Models\Order;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kết xuất HTML phiếu đơn đặt hàng / báo giá đơn (`order::print`)
 * thành ảnh PNG sắc nét và lưu vào thư viện Media (folder `Ảnh Đơn Đặt Hàng`).
 * =====================================================================
 *
 * CÁC HÀM CHÍNH:
 * - buildDocumentFromOrder(Order $order, string $mode): payload từ đơn thật.
 * - buildDocumentFromQuotePayload(array $args): payload báo giá tạm tính (PHP tự tính tiền).
 * - renderAndStore(array $document, array $meta, ?int $channelGroupId, ?int $userId):
 *   kiểm tra cache hash -> render HTML -> chụp PNG bằng Chrome/Chromium headless -> lưu Media.
 * =====================================================================
 */
class OrderQuoteImageService
{
    public const MEDIA_FOLDER = 'Ảnh Đơn Đặt Hàng';

    private const VIEWPORT_WIDTH = 794;
    private const VIEWPORT_HEIGHT = 1123;
    private const DEVICE_SCALE = 2;

    public function __construct(
        protected readonly ?OrderPrintDocumentService $printDocumentService = null,
        protected readonly ?StoreGeneratedMediaAction $storeGeneratedMedia = null,
    ) {}

    /**
     * Dựng payload tài liệu từ 1 bản ghi `Order` thật trong DB.
     *
     * @return array<string, mixed>
     */
    public function buildDocumentFromOrder(Order $order, string $mode = 'quote'): array
    {
        $order->loadMissing(['customer', 'items']);
        $doc = $this->printDocuments()->buildDocument($order);

        if ($mode === 'quote') {
            $doc['browser_title'] = 'Báo giá ' . $order->order_code;
            $doc['print_button_label'] = 'In báo giá';
            $doc['document_title'] = 'PHIẾU BÁO GIÁ';
            $doc['info_heading'] = 'THÔNG TIN BÁO GIÁ';
            $doc['total_label'] = 'TỔNG TẠM TÍNH';
        }

        return $doc;
    }

    /**
     * Dựng payload báo giá tạm tính từ danh sách món (PHP tự tính toàn bộ tiền, không tin số từ LLM).
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function buildDocumentFromQuotePayload(array $args): array
    {
        $rawItems = $args['items'] ?? [];
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            $rawItems = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($rawItems) || $rawItems === []) {
            throw new RuntimeException('Cần truyền order_id hoặc danh sách items hợp lệ để tạo ảnh báo giá.');
        }

        $items = [];
        $subtotal = 0.0;
        $serviceFee = 0.0;

        foreach ($rawItems as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['product_name'] ?? $raw['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $qty = max(1, (int) ($raw['quantity'] ?? 1));
            $unitPrice = max(0.0, (float) ($raw['unit_price'] ?? 0));
            $lineTotal = round($qty * $unitPrice, 2);
            $subtotal += $lineTotal;

            $descriptions = [];
            $sku = trim((string) ($raw['sku'] ?? ''));
            if ($sku !== '') {
                $descriptions[] = 'SKU: ' . $sku;
            }
            foreach (['specifications_note', 'note', 'description'] as $descKey) {
                $val = trim((string) ($raw[$descKey] ?? ''));
                if ($val !== '') {
                    foreach (preg_split('/\r\n|\r|\n/', $val) ?: [] as $line) {
                        $line = trim($line);
                        if ($line !== '') {
                            $descriptions[] = $line;
                        }
                    }
                }
            }

            $services = [];
            $serviceName = trim((string) ($raw['service_name'] ?? ''));
            $serviceUnitPrice = max(0.0, (float) ($raw['service_unit_price'] ?? 0));
            if ($serviceName !== '' || $serviceUnitPrice > 0) {
                $svcTotal = round($qty * $serviceUnitPrice, 2);
                $serviceFee += $svcTotal;
                $services[] = [
                    'name'       => $serviceName !== '' ? $serviceName : 'Dịch vụ đi kèm',
                    'quantity'   => $qty,
                    'unit_price' => $serviceUnitPrice,
                    'total'      => $svcTotal,
                ];
            }

            $items[] = [
                'name'        => $name,
                'description' => $descriptions,
                'quantity'    => $qty,
                'unit'        => trim((string) ($raw['unit'] ?? '')) ?: 'cái',
                'unit_price'  => $unitPrice,
                'total'       => $lineTotal,
                'services'    => $services,
            ];
        }

        if ($items === []) {
            throw new RuntimeException('Không có dòng sản phẩm hợp lệ để tạo ảnh báo giá.');
        }

        $discount = max(0.0, (float) ($args['discount_amount'] ?? 0));
        $shippingFee = max(0.0, (float) ($args['shipping_fee'] ?? 0));
        $total = max(0.0, $subtotal + $serviceFee - $discount + $shippingFee);

        $now = CarbonImmutable::now(config('app.timezone', 'Asia/Ho_Chi_Minh'));
        $secondaryDate = null;
        $rawExpected = trim((string) ($args['expected_delivery_at'] ?? ''));
        if ($rawExpected !== '') {
            try {
                $secondaryDate = CarbonImmutable::parse($rawExpected);
            } catch (\Throwable) {
                $secondaryDate = null;
            }
        }

        $quoteCode = trim((string) ($args['quote_code'] ?? ''));
        if ($quoteCode === '') {
            $quoteCode = 'BG-' . $now->format('dmy') . '-' . strtoupper(Str::random(4));
        }

        $isOrderMode = ($args['mode'] ?? 'quote') === 'order';

        return [
            'browser_title'          => ($isOrderMode ? 'Đơn hàng ' : 'Báo giá ') . $quoteCode,
            'print_button_label'     => $isOrderMode ? 'In đơn hàng' : 'In báo giá',
            'document_title'         => $isOrderMode ? 'ĐƠN ĐẶT HÀNG' : 'PHIẾU BÁO GIÁ',
            'info_heading'           => $isOrderMode ? 'THÔNG TIN ĐƠN HÀNG' : 'THÔNG TIN BÁO GIÁ',
            'total_label'            => $isOrderMode ? 'TỔNG THANH TOÁN' : 'TỔNG TẠM TÍNH',
            'code'                   => $quoteCode,
            'date'                   => $now,
            'secondary_date'         => $secondaryDate,
            'shipping_method'        => 'pickup',
            'shipping_group'         => 'pickup',
            'shipping_method_label'  => trim((string) ($args['shipping_method_label'] ?? '')),
            'shipping_tracking_code' => null,
            'driver'                 => [
                'name'          => null,
                'phone'         => null,
                'license_plate' => null,
                'note'          => null,
            ],
            'customer' => [
                'name'    => trim((string) ($args['customer_name'] ?? '')) ?: 'Quý khách hàng',
                'address' => trim((string) ($args['customer_address'] ?? '')) ?: null,
                'phone'   => trim((string) ($args['customer_phone'] ?? '')) ?: null,
            ],
            'payment_status' => trim((string) ($args['payment_status'] ?? '')) ?: ($isOrderMode ? 'Chưa thanh toán' : 'Báo giá tham khảo'),
            'note'           => trim((string) ($args['note'] ?? '')) ?: null,
            'items'          => $items,
            'subtotal'       => $subtotal + $serviceFee,
            'discount'       => $discount,
            'shipping_fee'   => $shippingFee,
            'adjustment'     => 0.0,
            'total'          => $total,
        ];
    }

    /**
     * Render tài liệu sang PNG, kiểm tra cache hash và lưu vào thư viện Media folder `Ảnh Đơn Đặt Hàng`.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $extraMeta
     * @return array<string, mixed>
     */
    public function renderAndStore(
        array $document,
        array $extraMeta = [],
        ?int $channelGroupId = null,
        ?int $userId = null,
        bool $forceRefresh = false,
    ): array {
        $cachePayload = [
            'document_title'        => $document['document_title'] ?? '',
            'code'                  => $document['code'] ?? '',
            'secondary_date'        => $document['secondary_date'] ?? '',
            'shipping_method_label' => $document['shipping_method_label'] ?? '',
            'customer'              => $document['customer'] ?? [],
            'payment_status'        => $document['payment_status'] ?? '',
            'note'                  => $document['note'] ?? '',
            'items'                 => $document['items'] ?? [],
            'subtotal'              => $document['subtotal'] ?? 0,
            'discount'              => $document['discount'] ?? 0,
            'shipping_fee'          => $document['shipping_fee'] ?? 0,
            'total'                 => $document['total'] ?? 0,
            'paid_amount'           => $document['paid_amount'] ?? null,
            'remaining_amount'      => $document['remaining_amount'] ?? null,
            'source_stamp'          => $extraMeta['source_updated_at'] ?? '',
        ];
        $cacheKey = sha1((string) json_encode($cachePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if (! $forceRefresh && class_exists(MediaAsset::class)) {
            $cached = MediaAsset::query()
                ->where('folder', self::MEDIA_FOLDER)
                ->whereHas('media', static function ($q) use ($cacheKey): void {
                    $q->where('custom_properties->ai_generation->quote_cache_key', $cacheKey);
                })
                ->latest('id')
                ->first();

            if ($cached !== null) {
                $dto = MediaItemDto::fromModel($cached);
                if ($dto->url !== '') {
                    return [
                        'ok'             => true,
                        'cached'         => true,
                        'media_asset_id' => $dto->id,
                        'title'          => $dto->title,
                        'folder'         => $dto->folder,
                        'url'            => $dto->url,
                        'width'          => $dto->width,
                        'height'         => $dto->height,
                        'mime'           => $dto->mime,
                        'code'           => (string) ($document['code'] ?? ''),
                        'document_title' => (string) ($document['document_title'] ?? ''),
                        'total_amount'   => (float) ($document['total'] ?? 0),
                    ];
                }
            }
        }

        $html = view('order::print', [
            'documents' => [$document],
        ])->render();

        $pngPath = $this->renderHtmlToPngFile($html);

        try {
            $code = (string) ($document['code'] ?? 'bao-gia');
            $docLabel = (string) ($document['document_title'] ?? 'Phiếu báo giá');
            $title = Str::limit("{$docLabel} #{$code}", 120, '');
            $fileName = Str::slug("{$docLabel}-{$code}", '-') . '-' . substr($cacheKey, 0, 8) . '.png';

            $meta = array_merge($extraMeta, [
                'quote_cache_key' => $cacheKey,
                'document_code'   => $code,
                'document_title'  => $docLabel,
                'total_amount'    => (float) ($document['total'] ?? 0),
                'customer_name'   => (string) ($document['customer']['name'] ?? ''),
            ]);

            $asset = $this->storeMedia()->execute(new StoreGeneratedMediaDto(
                tmpPath: $pngPath,
                kind: MediaAsset::KIND_IMAGE,
                title: $title,
                folder: self::MEDIA_FOLDER,
                visibility: MediaAsset::VISIBILITY_PUBLIC,
                channelGroupId: $channelGroupId,
                createdBy: $userId,
                source: 'order_quote_tool',
                meta: $meta,
                altText: $title,
                fileName: $fileName,
                mime: 'image/png',
                checksumSha256: null,
                description: "Ảnh {$docLabel} mã #{$code} tổng " . number_format((float) ($document['total'] ?? 0), 0, ',', '.') . 'đ',
                tags: ['bao-gia', 'order-quote', Str::slug($code)],
                dedupe: false,
            ));
        } finally {
            @unlink($pngPath);
        }

        $dto = MediaItemDto::fromModel($asset->fresh());

        return [
            'ok'             => true,
            'cached'         => false,
            'media_asset_id' => $dto->id,
            'title'          => $dto->title,
            'folder'         => $dto->folder,
            'url'            => $dto->url,
            'width'          => $dto->width,
            'height'         => $dto->height,
            'mime'           => $dto->mime,
            'code'           => $code,
            'document_title' => $docLabel,
            'total_amount'   => (float) ($document['total'] ?? 0),
        ];
    }

    /**
     * Chuyển HTML phiếu A4 sang PNG (trả nội dung binary).
     */
    public function renderHtmlToPng(string $html): string
    {
        $pngPath = $this->renderHtmlToPngFile($html);

        try {
            $binaryContent = (string) file_get_contents($pngPath);
            if ($binaryContent === '') {
                throw new RuntimeException('Tệp ảnh báo giá đầu ra bị rỗng.');
            }

            return $binaryContent;
        } finally {
            @unlink($pngPath);
        }
    }

    /**
     * Chuyển HTML phiếu A4 sang file PNG tạm trong `storage/app/temp/order-quotes`.
     */
    protected function renderHtmlToPngFile(string $html): string
    {
        $binary = $this->resolveBrowserBinary();
        if ($binary === null) {
            throw new RuntimeException(
                'Chưa tìm thấy Chrome/Chromium/Edge trên máy chủ để kết xuất ảnh báo giá. '
                . 'Hãy cài chromium hoặc cấu hình biến môi trường ORDER_QUOTE_BROWSER_PATH.'
            );
        }

        $preparedHtml = $this->prepareHtmlForScreenshot($html);

        $tempDir = storage_path('app/temp/order-quotes');
        File::ensureDirectoryExists($tempDir);

        $id = Str::uuid()->toString();
        $htmlPath = $tempDir . DIRECTORY_SEPARATOR . $id . '.html';
        $pngPath = $tempDir . DIRECTORY_SEPARATOR . $id . '.png';

        File::put($htmlPath, $preparedHtml);

        try {
            $fileUrl = 'file:///' . ltrim(str_replace('\\', '/', $htmlPath), '/');

            $cmd = [
                $binary,
                '--headless=new',
                '--disable-gpu',
                '--no-sandbox',
                '--disable-dev-shm-usage',
                '--hide-scrollbars',
                '--force-device-scale-factor=' . self::DEVICE_SCALE,
                '--window-size=' . self::VIEWPORT_WIDTH . ',' . self::VIEWPORT_HEIGHT,
                '--virtual-time-budget=4000',
                '--screenshot=' . $pngPath,
                $fileUrl,
            ];

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open($cmd, $descriptors, $pipes);
            if (! is_resource($process)) {
                throw new RuntimeException('Không thể khởi chạy trình duyệt headless để chụp ảnh báo giá.');
            }

            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            if (! is_file($pngPath) || filesize($pngPath) === 0) {
                throw new RuntimeException(
                    "Kết xuất ảnh báo giá thất bại (exit={$exitCode}). " . trim(Str::limit($stderr, 400))
                );
            }

            return $pngPath;
        } finally {
            @unlink($htmlPath);
        }
    }

    /**
     * Ẩn nút in, gỡ bóng/lề nền xám và nhúng trực tiếp các ảnh local `storage/*` dạng base64.
     */
    protected function prepareHtmlForScreenshot(string $html): string
    {
        $overrideCss = <<<'CSS'
<style>
  html, body {
    margin: 0 !important;
    padding: 0 !important;
    background: #ffffff !important;
    overflow: hidden !important;
  }
  .no-print, .print-button {
    display: none !important;
  }
  .a4-page {
    margin: 0 !important;
    box-shadow: none !important;
    width: 210mm !important;
    height: 297mm !important;
  }
</style>
CSS;

        $html = str_contains($html, '</head>')
            ? str_replace('</head>', $overrideCss . "\n</head>", $html)
            : $overrideCss . $html;

        // Inline các ảnh local `storage/*.png|jpg|jpeg|webp` sang data URI để render sạch cả khi offline/CLI.
        $html = (string) preg_replace_callback(
            '#src=(["\'])(?:https?://[^"\']+)?/storage/([^"\']+)\1#i',
            static function (array $matches): string {
                $relative = ltrim(str_replace(['..', '\\'], ['', '/'], $matches[2]), '/');
                $localPath = storage_path('app/public/' . $relative);
                if (! is_file($localPath)) {
                    return $matches[0];
                }
                $mime = mime_content_type($localPath) ?: 'image/png';
                $data = base64_encode((string) file_get_contents($localPath));

                return 'src="' . 'data:' . $mime . ';base64,' . $data . '"';
            },
            $html,
        );

        return $html;
    }

    /**
     * Dò tìm đường dẫn Chrome/Chromium/Edge headless trên Linux hoặc Windows.
     */
    protected function resolveBrowserBinary(): ?string
    {
        $configured = trim((string) env('ORDER_QUOTE_BROWSER_PATH', ''));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        $candidates = [
            '/usr/bin/chromium',
            '/usr/bin/chromium-browser',
            '/usr/bin/google-chrome',
            '/usr/bin/google-chrome-stable',
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
            'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        foreach (['chromium', 'chromium-browser', 'google-chrome'] as $bin) {
            $found = trim((string) shell_exec("command -v {$bin} 2>/dev/null"));
            if ($found !== '' && is_file($found)) {
                return $found;
            }
        }

        return null;
    }

    protected function printDocuments(): OrderPrintDocumentService
    {
        return $this->printDocumentService ?? app(OrderPrintDocumentService::class);
    }

    protected function storeMedia(): StoreGeneratedMediaAction
    {
        return $this->storeGeneratedMedia ?? app(StoreGeneratedMediaAction::class);
    }
}
