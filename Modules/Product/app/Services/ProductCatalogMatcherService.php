<?php

namespace Modules\Product\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiStructuredRequest;
use Modules\CoreAi\Enums\AiModelTier;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ khớp & chọn sản phẩm thông minh cho AI Workflow và
 * các AI Agent (`ProductCatalogMatcherService`).
 * =====================================================================
 *
 * Kết hợp 3 lớp:
 * 1. Làm sạch câu nói tự nhiên (bỏ dấu câu, từ đệm giao tiếp, gom `500 ml` -> `500ml`).
 * 2. Fallback chấm điểm thuần PHP khi tìm kiếm `AND` nghiêm ngặt trả `0`:
 *    - Khóa cứng thông số kỹ thuật (`500ml`, `700ml`, `16oz`, `a3`, `a4`, `m95`...)
 *      để không bao giờ trả nhầm dung tích/kích thước khác.
 *    - Hỗ trợ bảng từ đồng nghĩa thông dụng ngành in/F&B (`thông dụng` <-> `thường`,
 *      `cốc` <-> `ly`, `phiếu` <-> `voucher`/`thẻ`, `sticker`/`nhãn` <-> `tem`/`decal`).
 * 3. `matchWithLlm()`: nạp danh mục sản phẩm rút gọn (có cache 5 phút) để LLM chọn
 *    `matched_product_id` / `candidate_ids` theo cấu trúc JSON và kiểm tra lại ID thật trong DB.
 * CÁC HÀM/METHOD TRONG FILE: normalizeQuery(), isHardSpecToken(), searchRanked(),
 * buildCompactCatalog(), forgetCache(), matchWithLlm(), scoreProduct().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Query Builder hoặc chuỗi mô tả nhu cầu sản phẩm từ chat.
 * - OUTPUT: Danh sách `Product` xếp hạng theo độ khớp hoặc mảng kết quả có `confidence`.
 * =====================================================================
 */
class ProductCatalogMatcherService
{
    public const COMPACT_CATALOG_CACHE_KEY = 'product.catalog_matcher.compact.v1';

    private const COMPACT_CATALOG_TTL_SECONDS = 300;

    private const MAX_COMPACT_PRODUCTS_FOR_LLM = 120;

    /** Từ đệm giao tiếp hay xuất hiện trong câu chat nhưng không phân biệt sản phẩm. */
    private const STOPWORDS = [
        'loại', 'loai', 'gồm', 'gom', 'bao', 'cần', 'can', 'muốn', 'muon',
        'lấy', 'lay', 'cho', 'em', 'chị', 'chi', 'anh', 'mình', 'minh',
        'bạn', 'ban', 'nhé', 'nhe', 'nha', 'ạ', 'nhờ', 'nho', 'cái', 'cai',
        'chiếc', 'chiec', 'giúp', 'giup', 'với', 'voi', 'và', 'va', 'có', 'co',
        'này', 'nay', 'đó', 'do', 'được', 'duoc', 'ko', 'không', 'khong',
        'shop', 'bên', 'ben', 'ơi', 'oi', 'tư', 'tu', 'vấn', 'van',
        'báo', 'giá', 'gia', 'in', 'của', 'cua', 'là', 'la', 'đã', 'da',
        'như', 'nhu', 'cũ', 'cu', 'thôi', 'thoi', 'mẫu', 'mau',
    ];

    /**
     * Bảng từ đồng nghĩa một chiều/hai chiều phục vụ chấm điểm fallback ngành in & F&B.
     *
     * @var array<string, list<string>>
     */
    private const SYNONYMS = [
        'thông'   => ['thường'],
        'dụng'    => ['thường'],
        'phổ'     => ['thường'],
        'mỏng'    => ['thường'],
        'cứng'    => ['dày'],
        'cốc'     => ['ly'],
        'bầu'     => ['đáy bầu'],
        'phiếu'   => ['voucher', 'thẻ'],
        'card'    => ['thẻ'],
        'sticker' => ['tem', 'decal'],
        'nhãn'    => ['tem', 'decal'],
    ];

    /**
     * CHỨC NĂNG: Chuẩn hóa câu mô tả sản phẩm thành danh sách token sạch và các thông số cứng.
     * INPUT: string $raw.
     * OUTPUT: array{normalized: string, tokens: list<string>, hard_specs: list<string>}.
     *
     * @return array{normalized: string, tokens: list<string>, hard_specs: list<string>}
     */
    public function normalizeQuery(string $raw): array
    {
        $text = mb_strtolower(trim($raw), 'UTF-8');
        if ($text === '') {
            return ['normalized' => '', 'tokens' => [], 'hard_specs' => []];
        }

        // Bỏ dấu câu giao tiếp (giữ chữ, số, dấu cách, # và x cho kích thước kiểu 4x6cm).
        $text = preg_replace('/[,.;:()\[\]{}"\'!?\/\\\\|+]+/u', ' ', $text) ?? $text;
        // Gom khoảng trắng giữa số và đơn vị: "500 ml" -> "500ml", "16 oz" -> "16oz".
        $text = preg_replace('/(\d+(?:\.\d+)?)\s+(ml|oz|l|cm|mm|m)\b/iu', '$1$2', $text) ?? $text;
        // Gom kích thước kiểu "4 x 6 cm" -> "4x6cm".
        $text = preg_replace('/(\d+)\s*x\s*(\d+)\s*(cm|mm)?\b/iu', '$1x$2$3', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = trim($text);

        $rawTokens = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stopwords = array_flip(self::STOPWORDS);

        $tokens = [];
        $hardSpecs = [];

        foreach ($rawTokens as $token) {
            $clean = trim($token, '-_');
            if ($clean === '' || isset($stopwords[$clean])) {
                continue;
            }

            if ($this->isHardSpecToken($clean)) {
                $hardSpecs[] = $clean;
                $tokens[] = $clean;

                continue;
            }

            if (mb_strlen($clean, 'UTF-8') < 2) {
                continue;
            }

            $tokens[] = $clean;
        }

        $tokens = array_values(array_unique($tokens));
        $hardSpecs = array_values(array_unique($hardSpecs));

        return [
            'normalized' => $text,
            'tokens'     => $tokens,
            'hard_specs' => $hardSpecs,
        ];
    }

    /**
     * CHỨC NĂNG: Nhận diện token thông số cứng bắt buộc khớp (`500ml`, `16oz`, `4x6cm`, `a4`, `m95`...).
     * INPUT: Token. OUTPUT: Có phải thông số cứng không.
     */
    public function isHardSpecToken(string $token): bool
    {
        return preg_match('/^\d+(?:\.\d+)?(?:ml|oz|l|cm|mm|m)$/iu', $token) === 1
            || preg_match('/^\d+x\d+(?:cm|mm)?$/iu', $token) === 1
            || preg_match('/^(?:a[0-6]|m\d{2,3})$/iu', $token) === 1;
    }

    /**
     * CHỨC NĂNG: Tìm kiếm sản phẩm 2 bước (ưu tiên AND chặt -> fallback chấm điểm giữ thông số cứng).
     * INPUT: Builder $baseQuery (đã áp filter status/category...), string $rawKeyword, int $limit.
     * OUTPUT: EloquentCollection<int, Product>.
     *
     * @return EloquentCollection<int, Product>
     */
    public function searchRanked(Builder $baseQuery, string $rawKeyword, int $limit = 10): EloquentCollection
    {
        $limit = max(1, $limit);
        $parsed = $this->normalizeQuery($rawKeyword);
        $tokens = $parsed['tokens'];
        $hardSpecs = $parsed['hard_specs'];

        if ($tokens === []) {
            return (clone $baseQuery)->search($rawKeyword)->limit($limit)->get();
        }

        // Bước 1: Thử khớp AND nghiêm ngặt trên câu gốc.
        $strictRaw = (clone $baseQuery)->search($rawKeyword)->limit($limit)->get();
        if ($strictRaw->isNotEmpty()) {
            return $strictRaw;
        }

        // Bước 2: Thử khớp AND trên các token đã làm sạch (bỏ dấu câu & từ đệm).
        $cleanTerm = implode(' ', array_slice($tokens, 0, 6));
        if ($cleanTerm !== '' && $cleanTerm !== trim($rawKeyword)) {
            $strictClean = (clone $baseQuery)->search($cleanTerm)->limit($limit)->get();
            if ($strictClean->isNotEmpty()) {
                return $strictClean;
            }
        }

        // Bước 3: Fallback chấm điểm trong bộ nhớ trên tập ứng viên (khóa cứng mọi thông số `hard_specs`).
        $candidateQuery = clone $baseQuery;
        $candidateQuery->with(['variants' => static fn ($q) => $q->where('is_active', true)]);

        if ($hardSpecs !== []) {
            foreach ($hardSpecs as $spec) {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $spec);
                $like = "%{$escaped}%";
                $candidateQuery->where(static function (Builder $sub) use ($like): void {
                    $sub->where('name', 'like', $like)
                        ->orWhere('sku', 'like', $like)
                        ->orWhere('short_description', 'like', $like)
                        ->orWhere('consultation_notes', 'like', $like)
                        ->orWhereHas('variants', static function (Builder $vq) use ($like): void {
                            $vq->where('name', 'like', $like)
                                ->orWhere('sku', 'like', $like);
                        });
                });
            }
        }

        $candidates = $candidateQuery->limit(250)->get();
        if ($candidates->isEmpty()) {
            return new EloquentCollection();
        }

        $scored = [];
        $hasPhraseCommon = str_contains($parsed['normalized'], 'thông dụng')
            || str_contains($parsed['normalized'], 'phổ thông');

        foreach ($candidates as $product) {
            $score = $this->scoreProduct($product, $tokens, $hardSpecs, $hasPhraseCommon);
            if ($score > 0) {
                $scored[] = ['product' => $product, 'score' => $score];
            }
        }

        if ($scored === []) {
            return new EloquentCollection();
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            /** @var Product $pa */
            $pa = $a['product'];
            /** @var Product $pb */
            $pb = $b['product'];

            if ((bool) $pa->is_featured !== (bool) $pb->is_featured) {
                return (bool) $pb->is_featured <=> (bool) $pa->is_featured;
            }

            if ((int) $pa->sort_order !== (int) $pb->sort_order) {
                return (int) $pa->sort_order <=> (int) $pb->sort_order;
            }

            return (int) $pb->id <=> (int) $pa->id;
        });

        return new EloquentCollection(array_slice(array_column($scored, 'product'), 0, $limit));
    }

    /**
     * CHỨC NĂNG: Dựng danh mục sản phẩm đang bán rút gọn (có cache) phục vụ LLM chọn `product_id`.
     * INPUT: Giới hạn sản phẩm. OUTPUT: Danh mục rút gọn; SIDE EFFECT: đọc DB, lưu cache.
     * @return list<array<string, mixed>>
     */
    public function buildCompactCatalog(int $limit = self::MAX_COMPACT_PRODUCTS_FOR_LLM): array
    {
        return Cache::remember(
            self::COMPACT_CATALOG_CACHE_KEY,
            self::COMPACT_CATALOG_TTL_SECONDS,
            static function () use ($limit): array {
                return Product::query()
                    ->where('status', ProductStatus::Active->value)
                    ->with(['variants' => static fn ($q) => $q->where('is_active', true)->orderBy('sort_order')])
                    ->orderByDesc('is_featured')
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->limit($limit)
                    ->get()
                    ->map(static function (Product $p): array {
                        $hintParts = array_filter([
                            trim((string) ($p->short_description ?? '')),
                            trim((string) ($p->consultation_notes ?? '')),
                        ]);
                        $hint = mb_substr(implode(' | ', $hintParts), 0, 120, 'UTF-8');

                        return [
                            'id'           => (int) $p->id,
                            'name'         => (string) $p->name,
                            'sku'          => (string) ($p->sku ?? ''),
                            'price'        => (float) $p->price,
                            'unit'         => (string) ($p->unit ?? 'cái'),
                            'has_variants' => (bool) $p->has_variants,
                            'variants'     => $p->variants->map(static fn ($v): string => "{$v->name}:" . (int) $v->price)->values()->all(),
                            'hint'         => $hint,
                        ];
                    })
                    ->values()
                    ->all();
            },
        );
    }

    /**
     * CHỨC NĂNG: Xóa cache danh mục gọn khi sản phẩm được tạo/cập nhật/xóa.
     * INPUT: Không. OUTPUT: void; SIDE EFFECT: xóa cache danh mục.
     */
    public static function forgetCache(): void
    {
        Cache::forget(self::COMPACT_CATALOG_CACHE_KEY);
    }

    /**
     * CHỨC NĂNG: Để LLM tầng Fast chọn `product_id` từ danh mục rút gọn, luôn xác thực ID thật trong DB.
     * Tự fallback sang `searchRanked()` thuần PHP nếu AI Gateway không khả dụng hoặc lỗi.
     * INPUT: Mô tả, kích thước, giới hạn, model. OUTPUT: Kết quả khớp; SIDE EFFECT: đọc DB/cache, gọi CoreAi.
     * @return array{
     *     ok: bool,
     *     source: string,
     *     confidence: string,
     *     reason: string,
     *     matched_product_id: ?int,
     *     candidate_ids: list<int>,
     *     items: Collection<int, Product>
     * }
     */
    public function matchWithLlm(
        string $query,
        ?string $size = null,
        int $limit = 5,
        ?string $providerKey = null,
        ?string $modelId = null,
    ): array {
        $combined = trim($query . ($size !== null && trim($size) !== '' && ! str_contains(mb_strtolower($query), mb_strtolower(trim($size))) ? ' ' . trim($size) : ''));
        $limit = max(1, min(20, $limit));

        if ($combined === '') {
            return [
                'ok'                 => true,
                'source'             => 'php_fallback',
                'confidence'         => 'low',
                'reason'             => 'Thiếu mô tả sản phẩm.',
                'matched_product_id' => null,
                'candidate_ids'      => [],
                'items'              => collect(),
            ];
        }

        $activeCount = Product::query()->where('status', ProductStatus::Active->value)->count();
        if ($activeCount > self::MAX_COMPACT_PRODUCTS_FOR_LLM) {
            $prefiltered = $this->searchRanked(
                Product::query()->where('status', ProductStatus::Active->value),
                $combined,
                30,
            );
            $catalog = $prefiltered->map(static fn (Product $p): array => [
                'id'           => (int) $p->id,
                'name'         => (string) $p->name,
                'sku'          => (string) ($p->sku ?? ''),
                'price'        => (float) $p->price,
                'unit'         => (string) ($p->unit ?? 'cái'),
                'has_variants' => (bool) $p->has_variants,
                'hint'         => mb_substr(trim((string) ($p->short_description ?: $p->consultation_notes ?: '')), 0, 100, 'UTF-8'),
            ])->values()->all();
        } else {
            $catalog = $this->buildCompactCatalog();
        }

        $validIds = array_fill_keys(array_map(static fn (array $row): int => (int) $row['id'], $catalog), true);

        if ($catalog !== [] && app()->bound(CoreAiGatewayContract::class)) {
            try {
                $catalogLines = array_map(static function (array $row): string {
                    $line = "#{$row['id']} | {$row['name']}";
                    if ($row['sku'] !== '') {
                        $line .= " | SKU:{$row['sku']}";
                    }
                    $line .= ' | ' . number_format((float) $row['price'], 0, ',', '.') . "đ/{$row['unit']}";
                    if (! empty($row['variants'])) {
                        $line .= ' | BT:[' . implode(', ', array_slice($row['variants'], 0, 5)) . ']';
                    }
                    if ($row['hint'] !== '') {
                        $line .= " | {$row['hint']}";
                    }

                    return $line;
                }, $catalog);

                $schema = [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => ['matched_product_id', 'candidate_ids', 'confidence', 'reason'],
                    'properties'           => [
                        'matched_product_id' => ['type' => ['integer', 'null']],
                        'candidate_ids'      => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'confidence'         => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                        'reason'             => ['type' => 'string'],
                    ],
                ];

                $response = app(CoreAiGatewayContract::class)->executeStructured(new AiStructuredRequest(
                    messages: [
                        [
                            'role'    => 'system',
                            'content' => "Bạn là bộ khớp sản phẩm chính xác. CHỈ chọn ID có trong danh mục bên dưới (TUYỆT ĐỐI KHÔNG bịa ID).\n"
                                . "- Nếu mô tả khớp rõ ràng 1 sản phẩm duy nhất (vd 'ly 500ml thông dụng' -> 'Ly nhựa PP 500ml thường'): đặt `matched_product_id = id`, `confidence = \"high\"`, `candidate_ids = [id]`.\n"
                                . "- Nếu có 2–3 sản phẩm cùng dung tích/loại mà chưa rõ phân loại (vd thường/dày/đáy bầu): đặt `matched_product_id = null`, `confidence = \"medium\"`, liệt kê đúng các ID đó trong `candidate_ids`.\n"
                                . "- Nếu KHÔNG có sản phẩm nào phù hợp (hoặc khác hẳn dung tích/kích thước): đặt `matched_product_id = null`, `candidate_ids = []`, `confidence = \"low\"`.\n"
                                . "- Lưu ý đồng nghĩa: 'thông dụng'/'phổ thông' ≈ 'thường', 'cốc' ≈ 'ly', 'phiếu' ≈ 'voucher'/'thẻ', 'sticker'/'nhãn' ≈ 'tem'/'decal'.",
                        ],
                        [
                            'role'    => 'user',
                            'content' => "Yêu cầu cần khớp: \"{$combined}\"\n\nDANH MỤC SẢN PHẨM ĐANG BÁN:\n" . implode("\n", $catalogLines),
                        ],
                    ],
                    schema: $schema,
                    options: ['temperature' => 0.0, 'max_tokens' => 250],
                    providerKey: $providerKey,
                    modelId: $modelId,
                    module: 'product',
                    operation: 'product.match_catalog',
                    tier: AiModelTier::Fast,
                ));

                $parsed = is_array($response->data) ? $response->data : (json_decode($response->text, true) ?: []);
                $rawMatched = isset($parsed['matched_product_id']) && is_numeric($parsed['matched_product_id'])
                    ? (int) $parsed['matched_product_id']
                    : null;
                $matchedId = ($rawMatched !== null && isset($validIds[$rawMatched])) ? $rawMatched : null;

                $rawCandidates = is_array($parsed['candidate_ids'] ?? null) ? $parsed['candidate_ids'] : [];
                $candidateIds = [];
                foreach ($rawCandidates as $cid) {
                    $intId = (int) $cid;
                    if ($intId > 0 && isset($validIds[$intId]) && ! in_array($intId, $candidateIds, true)) {
                        $candidateIds[] = $intId;
                    }
                }
                if ($matchedId !== null && ! in_array($matchedId, $candidateIds, true)) {
                    array_unshift($candidateIds, $matchedId);
                }

                $candidateIds = array_slice($candidateIds, 0, $limit);
                $confidence = in_array($parsed['confidence'] ?? '', ['high', 'medium', 'low'], true)
                    ? (string) $parsed['confidence']
                    : ($matchedId !== null ? 'high' : ($candidateIds !== [] ? 'medium' : 'low'));

                $productsById = $candidateIds === []
                    ? collect()
                    : Product::query()
                        ->where('status', ProductStatus::Active->value)
                        ->whereIn('id', $candidateIds)
                        ->with(['variants' => static fn ($q) => $q->where('is_active', true)->with('priceTiers')->orderBy('sort_order'), 'priceTiers'])
                        ->get()
                        ->keyBy('id');

                $ordered = collect($candidateIds)
                    ->map(static fn (int $id): ?Product => $productsById->get($id))
                    ->filter()
                    ->values();

                return [
                    'ok'                 => true,
                    'source'             => 'llm',
                    'confidence'         => $ordered->isEmpty() ? 'low' : $confidence,
                    'reason'             => trim((string) ($parsed['reason'] ?? '')),
                    'matched_product_id' => ($matchedId !== null && $productsById->has($matchedId)) ? $matchedId : null,
                    'candidate_ids'      => $ordered->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
                    'items'              => $ordered,
                ];
            } catch (Throwable) {
                // Fallback êm xuống PHP scoring bên dưới.
            }
        }

        $fallbackItems = $this->searchRanked(
            Product::query()->where('status', ProductStatus::Active->value),
            $combined,
            $limit,
        );

        return [
            'ok'                 => true,
            'source'             => 'php_fallback',
            'confidence'         => $fallbackItems->count() === 1 ? 'high' : ($fallbackItems->count() > 1 ? 'medium' : 'low'),
            'reason'             => $fallbackItems->isEmpty() ? 'Không tìm thấy sản phẩm phù hợp.' : 'Khớp bằng chấm điểm từ khóa.',
            'matched_product_id' => $fallbackItems->count() === 1 ? (int) $fallbackItems->first()->id : null,
            'candidate_ids'      => $fallbackItems->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
            'items'              => $fallbackItems,
        ];
    }

    /**
     * CHỨC NĂNG: Chấm điểm độ khớp 1 sản phẩm theo token sạch, thông số cứng và từ đồng nghĩa.
     * INPUT: Sản phẩm, token, thông số cứng, cờ thông dụng. OUTPUT: Điểm khớp nguyên.
     * @param  list<string>  $tokens
     * @param  list<string>  $hardSpecs
     */
    protected function scoreProduct(Product $product, array $tokens, array $hardSpecs, bool $hasPhraseCommon): int
    {
        $name = mb_strtolower((string) $product->name, 'UTF-8');
        $sku = mb_strtolower((string) ($product->sku ?? ''), 'UTF-8');
        $short = mb_strtolower((string) ($product->short_description ?? ''), 'UTF-8');
        $notes = mb_strtolower((string) ($product->consultation_notes ?? ''), 'UTF-8');
        $desc = mb_strtolower(strip_tags((string) ($product->description ?? '')), 'UTF-8');
        $variantText = $product->relationLoaded('variants')
            ? mb_strtolower($product->variants->map(static fn ($v): string => "{$v->name} {$v->sku}")->implode(' '), 'UTF-8')
            : '';

        $score = 0;

        foreach ($hardSpecs as $spec) {
            if (str_contains($name, $spec) || str_contains($sku, $spec) || str_contains($variantText, $spec)) {
                $score += 5;
            } elseif (str_contains($short, $spec) || str_contains($notes, $spec)) {
                $score += 3;
            }
        }

        foreach ($tokens as $token) {
            if (in_array($token, $hardSpecs, true)) {
                continue;
            }

            $matchedDirect = false;
            if (str_contains($name, $token)) {
                $score += 4;
                $matchedDirect = true;
            } elseif (str_contains($sku, $token) || str_contains($variantText, $token)) {
                $score += 3;
                $matchedDirect = true;
            } elseif (str_contains($short, $token) || str_contains($notes, $token)) {
                $score += 2;
                $matchedDirect = true;
            } elseif (str_contains($desc, $token)) {
                $score += 1;
                $matchedDirect = true;
            }

            if (! $matchedDirect && isset(self::SYNONYMS[$token])) {
                foreach (self::SYNONYMS[$token] as $syn) {
                    if (str_contains($name, $syn) || str_contains($short, $syn) || str_contains($notes, $syn)) {
                        $score += 3;

                        break;
                    }
                }
            }
        }

        if ($hasPhraseCommon && str_contains($name, 'thường')) {
            $score += 5;
        }

        return $score;
    }
}
