<?php

namespace Modules\WritingStyle\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\SafeRemoteFetcherContract;
use Modules\Core\Exceptions\RemoteFetchException;
use Modules\WritingStyle\DTOs\WritingSampleInputDto;
use Modules\WritingStyle\Enums\SampleSourceType;
use ZipArchive;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa & trích xuất nội dung bài mẫu đa nguồn
 * (Dán text, URL chống SSRF và Tệp `.txt`/`.md`/`.docx`).
 * =====================================================================
 *
 * - URL luôn đi qua `SafeRemoteFetcherContract` (chặn IP nội bộ + DNS pinning),
 *   kèm vòng xử lý redirect thủ công tối đa `url_fetch.max_redirects` chặng
 *   để mọi URL chuyển hướng đều được kiểm tra SSRF.
 * - `.docx` đọc trực tiếp `word/document.xml` bằng `ZipArchive` + `DOMDocument`
 *   (tắt entity ngoài chống XXE), bảo toàn ngắt đoạn.
 * - Văn bản đầu ra giữ nguyên cấu trúc đoạn, xuống dòng và bullet để
 *   `LinguisticMetricsCalculator` đo đếm chính xác.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : văn bản thô, URL công khai, UploadedFile hoặc danh sách mẫu.
 * - OUTPUT: văn bản sạch, số từ, cảnh báo hoặc danh sách `WritingSampleInputDto`.
 * =====================================================================
 */
class TextIngestionService
{
    public function __construct(
        protected readonly SafeRemoteFetcherContract $fetcher,
        protected readonly LinguisticMetricsCalculator $metrics,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Làm sạch văn bản thuần, giữ nguyên cấu trúc đoạn & bullet.
     * =====================================================================
     * INPUT: string $text. OUTPUT: string. SIDE EFFECT: không.
     */
    public function normalizeText(string $text): string
    {
        $text = str_replace("\xEF\xBB\xBF", '', $text); // Xóa UTF-8 BOM nếu có
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $text = preg_replace("/[ \t]+(\n)/", '$1', $text) ?? $text;
        $text = preg_replace("/\n[ \t]+\n/", "\n\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển HTML thành văn bản thuần sạch, giữ ngắt đoạn & bullet.
     * =====================================================================
     *
     * @return array{title: ?string, text: string}
     */
    public function extractFromHtml(string $html): array
    {
        if (trim($html) === '') {
            return ['title' => null, 'text' => ''];
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = $dom->loadHTML(
            '<?xml encoding="UTF-8">' . $html,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (! $loaded) {
            return ['title' => null, 'text' => $this->normalizeText(strip_tags($html))];
        }

        $title = null;
        $titleNodes = $dom->getElementsByTagName('title');
        if ($titleNodes->length > 0) {
            $rawTitle = $this->normalizeText((string) $titleNodes->item(0)?->textContent);
            $title = $rawTitle !== '' ? $rawTitle : null;
        }

        foreach (['script', 'style', 'noscript', 'svg', 'iframe', 'nav', 'footer', 'aside', 'form'] as $tag) {
            $nodes = [];
            foreach ($dom->getElementsByTagName($tag) as $node) {
                $nodes[] = $node;
            }
            foreach ($nodes as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $root = $dom->getElementsByTagName('article')->item(0)
            ?? $dom->getElementsByTagName('main')->item(0)
            ?? $dom->getElementsByTagName('body')->item(0)
            ?? $dom->documentElement;

        $buffer = '';
        if ($root !== null) {
            $this->collectTextFromDom($root, $buffer);
        }

        return [
            'title' => $title,
            'text'  => $this->normalizeText($buffer),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tải & trích nội dung văn bản từ URL công khai (chống SSRF).
     * =====================================================================
     * Hỗ trợ redirect 301/302/303/307/308 qua vòng lặp kiểm soát bởi chính
     * `SafeRemoteFetcherContract` để mọi chặng chuyển hướng đều bị kiểm IP.
     *
     * @return array{title: ?string, text: string, word_count: int, final_url: string}
     */
    public function extractFromUrl(string $url): array
    {
        $currentUrl = trim($url);
        if ($currentUrl === '' || ! filter_var($currentUrl, FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessages([
                'url' => ['Đường dẫn URL không hợp lệ.'],
            ]);
        }

        $timeout = (int) config('writingstyle.url_fetch.timeout_seconds', 12);
        $maxBytes = (int) config('writingstyle.url_fetch.max_bytes', 2 * 1024 * 1024);
        $maxRedirects = max(0, (int) config('writingstyle.url_fetch.max_redirects', 3));
        $userAgent = (string) config('writingstyle.url_fetch.user_agent', 'MakertingApp-WritingStyleBot/1.0');

        $result = null;

        try {
            for ($hop = 0; $hop <= $maxRedirects; $hop++) {
                $result = $this->fetcher->fetch($currentUrl, [
                    'timeout'   => $timeout,
                    'maxBytes'  => $maxBytes,
                    'userAgent' => $userAgent,
                    'headers'   => ['Accept' => 'text/html,text/plain,text/markdown,application/xhtml+xml;q=0.9,*/*;q=0.5'],
                ]);

                if (in_array($result->status, [301, 302, 303, 307, 308], true)) {
                    $location = trim((string) ($result->headers['location'] ?? ''));
                    if ($location === '') {
                        break;
                    }
                    if ($hop === $maxRedirects) {
                        throw ValidationException::withMessages([
                            'url' => ['URL chuyển hướng quá số lần cho phép.'],
                        ]);
                    }
                    $currentUrl = $this->resolveRedirectUrl($currentUrl, $location);

                    continue;
                }

                break;
            }
        } catch (RemoteFetchException $e) {
            throw ValidationException::withMessages([
                'url' => [$e->getMessage()],
            ]);
        }

        if ($result === null || ! $result->isSuccess()) {
            $status = $result?->status ?? 0;

            throw ValidationException::withMessages([
                'url' => ["Không thể tải nội dung từ URL (HTTP {$status})."],
            ]);
        }

        $contentType = strtolower((string) ($result->contentType ?? ''));
        $mime = trim(explode(';', $contentType)[0]);

        if ($mime !== '' && ! in_array($mime, ['text/html', 'application/xhtml+xml', 'text/plain', 'text/markdown', 'application/octet-stream'], true)) {
            throw ValidationException::withMessages([
                'url' => ["Định dạng nội dung từ URL ({$mime}) không phải văn bản hoặc trang web."],
            ]);
        }

        if ($mime === 'text/plain' || $mime === 'text/markdown') {
            $text = $this->normalizeText($result->body);
            $title = null;
        } else {
            $extracted = $this->extractFromHtml($result->body);
            $text = $extracted['text'];
            $title = $extracted['title'];
        }

        if ($text === '') {
            throw ValidationException::withMessages([
                'url' => ['Không trích xuất được nội dung văn bản nào từ URL này.'],
            ]);
        }

        return [
            'title'      => $title,
            'text'       => $text,
            'word_count' => $this->metrics->countWords($text),
            'final_url'  => $result->finalUrl !== '' ? $result->finalUrl : $currentUrl,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trích nội dung từ file người dùng upload (`.txt`, `.md`, `.docx`).
     * =====================================================================
     *
     * @return array{title: string, text: string, word_count: int}
     */
    public function extractFromUploadedFile(UploadedFile $file): array
    {
        $maxBytes = (int) config('writingstyle.samples.max_file_bytes', 2 * 1024 * 1024);
        $size = (int) $file->getSize();
        if ($size > $maxBytes) {
            throw ValidationException::withMessages([
                'file' => ['Dung lượng tệp vượt quá giới hạn cho phép (' . round($maxBytes / 1048576, 1) . ' MB).'],
            ]);
        }

        $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension()));
        $originalName = $file->getClientOriginalName();
        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw ValidationException::withMessages([
                'file' => ['Không đọc được tệp tải lên trên máy chủ.'],
            ]);
        }

        return $this->extractFromPath($realPath, $ext, $originalName);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc nội dung sạch từ đường dẫn file cục bộ theo extension.
     * =====================================================================
     *
     * @return array{title: string, text: string, word_count: int}
     */
    public function extractFromPath(string $path, string $extension, ?string $originalName = null): array
    {
        $ext = strtolower(ltrim(trim($extension), '.'));
        $allowed = array_map('strtolower', (array) config('writingstyle.samples.allowed_extensions', ['txt', 'md', 'markdown', 'docx']));

        if (! in_array($ext, $allowed, true)) {
            throw ValidationException::withMessages([
                'file' => ['Chỉ hỗ trợ tệp định dạng: ' . implode(', ', array_map(static fn (string $e): string => '.' . $e, $allowed)) . '.'],
            ]);
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw ValidationException::withMessages([
                'file' => ['Tệp mẫu không tồn tại hoặc không thể đọc.'],
            ]);
        }

        $text = match ($ext) {
            'docx'  => $this->readDocx($path),
            default => $this->readPlainTextFile($path),
        };

        $clean = $this->normalizeText($text);
        if ($clean === '') {
            throw ValidationException::withMessages([
                'file' => ['Tệp không có nội dung văn bản hợp lệ.'],
            ]);
        }

        return [
            'title'      => $originalName ?: basename($path),
            'text'       => $clean,
            'word_count' => $this->metrics->countWords($clean),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp & chuẩn hóa tập 1–5 bài mẫu đầu vào kèm chỉ số định lượng.
     * =====================================================================
     *
     * @param  array<int, array<string, mixed>|WritingSampleInputDto>  $rawSamples
     * @return array{
     *     samples: list<WritingSampleInputDto>,
     *     total_words: int,
     *     aggregated_metrics: array<string, mixed>,
     *     warnings: list<string>
     * }
     */
    public function ingestMany(array $rawSamples): array
    {
        $minCount = (int) config('writingstyle.samples.min_count', 1);
        $maxCount = (int) config('writingstyle.samples.max_count', 5);
        $maxCharsPerSample = (int) config('writingstyle.samples.max_chars_per_sample', 30000);
        $maxTotalChars = (int) config('writingstyle.samples.max_total_chars', 90000);
        $minWordsWarning = (int) config('writingstyle.samples.min_words_warning', 80);

        if (count($rawSamples) < $minCount) {
            throw ValidationException::withMessages([
                'samples' => ["Cần cung cấp ít nhất {$minCount} bài viết mẫu để giải mã văn phong."],
            ]);
        }

        if (count($rawSamples) > $maxCount) {
            throw ValidationException::withMessages([
                'samples' => ["Chỉ hỗ trợ tối đa {$maxCount} bài viết mẫu trong mỗi lần phân tích."],
            ]);
        }

        $normalized = [];
        $totalChars = 0;
        $totalWords = 0;
        $warnings = [];

        foreach (array_values($rawSamples) as $index => $item) {
            $dto = $item instanceof WritingSampleInputDto
                ? $item
                : WritingSampleInputDto::fromArray((array) $item, $index);

            $rawText = $this->normalizeText($dto->rawContent);
            $sourceLabel = $dto->sourceLabel;
            $sourceUrl = $dto->sourceUrl;

            if ($rawText === '' && $dto->sourceType === SampleSourceType::Url->value && $sourceUrl !== null) {
                $fetched = $this->extractFromUrl($sourceUrl);
                $rawText = $fetched['text'];
                $sourceUrl = $fetched['final_url'];
                $sourceLabel = $sourceLabel ?? $fetched['title'] ?? $sourceUrl;
            }

            if ($rawText === '') {
                throw ValidationException::withMessages([
                    "samples.{$index}.raw_content" => ['Bài mẫu số ' . ($index + 1) . ' đang trống nội dung.'],
                ]);
            }

            if (mb_strlen($rawText, 'UTF-8') > $maxCharsPerSample) {
                $rawText = mb_substr($rawText, 0, $maxCharsPerSample, 'UTF-8');
                $warnings[] = 'Bài mẫu số ' . ($index + 1) . " đã được cắt gọn về giới hạn {$maxCharsPerSample} ký tự.";
            }

            $totalChars += mb_strlen($rawText, 'UTF-8');
            if ($totalChars > $maxTotalChars) {
                throw ValidationException::withMessages([
                    'samples' => ["Tổng dung lượng bài mẫu vượt quá giới hạn {$maxTotalChars} ký tự."],
                ]);
            }

            $sampleMetrics = $this->metrics->analyzeSample($rawText);
            $wordCount = (int) ($sampleMetrics['word_count'] ?? 0);
            $totalWords += $wordCount;

            $normalized[] = new WritingSampleInputDto(
                sourceType:  $dto->sourceType,
                sourceLabel: $sourceLabel ?: ('Bài mẫu #' . ($index + 1)),
                sourceUrl:   $sourceUrl,
                rawContent:  $rawText,
                wordCount:   $wordCount,
                metrics:     $sampleMetrics,
                sortOrder:   $index,
            );
        }

        if ($totalWords < $minWordsWarning) {
            $warnings[] = "Tổng lượng chữ của các bài mẫu mới đạt {$totalWords} từ (< {$minWordsWarning} từ) — một số tiêu chí có thể được đánh dấu unknown do chưa đủ bằng chứng.";
        }

        return [
            'samples'            => $normalized,
            'total_words'        => $totalWords,
            'aggregated_metrics' => $this->metrics->aggregate($normalized),
            'warnings'           => $warnings,
        ];
    }

    /* =====================================================================
     * HELPER NỘI BỘ
     * ===================================================================== */

    private function readPlainTextFile(string $path): string
    {
        $raw = file_get_contents($path);
        if (! is_string($raw)) {
            return '';
        }

        if (! mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1258,ISO-8859-1,ASCII');
            if (is_string($converted)) {
                $raw = $converted;
            }
        }

        return $raw;
    }

    private function readDocx(string $path): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages([
                'file' => ['Máy chủ chưa bật extension PHP zip để đọc tệp .docx.'],
            ]);
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages([
                'file' => ['Tệp .docx không hợp lệ hoặc bị hỏng.'],
            ]);
        }

        try {
            $xml = $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }

        if (! is_string($xml) || trim($xml) === '') {
            throw ValidationException::withMessages([
                'file' => ['Không tìm thấy nội dung văn bản trong tệp .docx.'],
            ]);
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (! $loaded) {
            throw ValidationException::withMessages([
                'file' => ['Cấu trúc XML bên trong tệp .docx không hợp lệ.'],
            ]);
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $paragraphs = [];
        foreach ($xpath->query('//w:body//w:p') ?: [] as $paragraphNode) {
            $line = '';
            foreach ($xpath->query('.//w:t | .//w:tab | .//w:br', $paragraphNode) ?: [] as $node) {
                $localName = $node->localName;
                if ($localName === 'br') {
                    $line .= "\n";
                } elseif ($localName === 'tab') {
                    $line .= ' ';
                } else {
                    $line .= (string) $node->textContent;
                }
            }

            $cleanLine = trim($line);
            if ($cleanLine !== '') {
                $paragraphs[] = $cleanLine;
            }
        }

        return implode("\n\n", $paragraphs);
    }

    private function collectTextFromDom(DOMNode $node, string &$buffer): void
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            $text = preg_replace('/\s+/u', ' ', (string) $node->nodeValue) ?? '';
            $buffer .= $text;

            return;
        }

        if (! $node instanceof DOMElement) {
            foreach ($node->childNodes as $child) {
                $this->collectTextFromDom($child, $buffer);
            }

            return;
        }

        $tag = strtolower($node->tagName);
        if ($tag === 'br') {
            $buffer .= "\n";

            return;
        }

        $isBlock = in_array($tag, ['p', 'div', 'section', 'article', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'tr'], true);
        if ($isBlock && $buffer !== '' && ! str_ends_with($buffer, "\n")) {
            $buffer .= "\n";
        }
        if ($tag === 'li') {
            $buffer .= '- ';
        }

        foreach ($node->childNodes as $child) {
            $this->collectTextFromDom($child, $buffer);
        }

        if ($isBlock) {
            $buffer .= in_array($tag, ['p', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)
                ? "\n\n"
                : "\n";
        }
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (Str::startsWith($location, ['http://', 'https://'])) {
            return $location;
        }

        $parsed = parse_url($baseUrl);
        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return $location;
        }

        $origin = $parsed['scheme'] . '://' . $parsed['host']
            . (isset($parsed['port']) ? ':' . $parsed['port'] : '');

        if (str_starts_with($location, '//')) {
            return $parsed['scheme'] . ':' . $location;
        }

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $basePath = (string) ($parsed['path'] ?? '/');
        $dir = str_contains($basePath, '/') ? substr($basePath, 0, (int) strrpos($basePath, '/') + 1) : '/';

        return $origin . $dir . $location;
    }
}
