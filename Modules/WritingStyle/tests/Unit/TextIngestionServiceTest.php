<?php

namespace Modules\WritingStyle\Tests\Unit;

use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\SafeRemoteFetcherContract;
use Modules\Core\DTOs\RemoteFetchResultDto;
use Modules\Core\Services\SafeRemoteFetcher;
use Modules\WritingStyle\Services\LinguisticMetricsCalculator;
use Modules\WritingStyle\Services\TextIngestionService;
use Tests\TestCase;
use ZipArchive;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Unit test TextIngestionService (Paste, URL SSRF, File).
 * =====================================================================
 */
class TextIngestionServiceTest extends TestCase
{
    public function test_normalize_and_extract_html_preserves_paragraphs_and_strips_scripts(): void
    {
        $service = app(TextIngestionService::class);

        $raw = "\xEF\xBB\xBF  Dòng một   \r\n\r\n\r\n\r\n- Gạch ý 1\r\n- Gạch ý 2  ";
        $this->assertSame("Dòng một\n\n- Gạch ý 1\n- Gạch ý 2", $service->normalizeText($raw));

        $html = '<html><head><title>Bài viết mẫu</title><style>.x{}</style></head><body><nav>Menu</nav><article><p>Đoạn mở đầu rất thật.</p><ul><li>Ý một</li><li>Ý hai</li></ul><script>alert(1)</script></article><footer>Bản quyền</footer></body></html>';
        $extracted = $service->extractFromHtml($html);

        $this->assertSame('Bài viết mẫu', $extracted['title']);
        $this->assertStringContainsString('Đoạn mở đầu rất thật.', $extracted['text']);
        $this->assertStringContainsString('- Ý một', $extracted['text']);
        $this->assertStringNotContainsString('alert(1)', $extracted['text']);
        $this->assertStringNotContainsString('Menu', $extracted['text']);
    }

    public function test_extract_from_url_handles_redirects_and_real_fetcher_blocks_ssrf(): void
    {
        // 1. Kiểm tra fetcher thật từ Core chặn localhost / 127.0.0.1.
        $realService = new TextIngestionService(new SafeRemoteFetcher(), new LinguisticMetricsCalculator());
        $this->expectException(ValidationException::class);
        $realService->extractFromUrl('http://127.0.0.1/secret');
    }

    public function test_extract_from_url_follows_redirects_through_safe_fetcher(): void
    {
        $calls = [];
        $fakeFetcher = new class($calls) implements SafeRemoteFetcherContract
        {
            /** @var list<string> */
            public array $visited = [];

            public function fetch(string $url, array $options = []): RemoteFetchResultDto
            {
                $this->visited[] = $url;
                if ($url === 'https://example.test/old') {
                    return new RemoteFetchResultDto(
                        status: 301,
                        body: '',
                        headers: ['location' => '/new-article'],
                        finalUrl: $url,
                    );
                }

                return new RemoteFetchResultDto(
                    status: 200,
                    body: '<html><head><title>Redirect OK</title></head><body><article><p>Nội dung bài viết sau chuyển hướng.</p></article></body></html>',
                    headers: ['content-type' => 'text/html; charset=utf-8'],
                    finalUrl: $url,
                    contentType: 'text/html; charset=utf-8',
                );
            }
        };

        $service = new TextIngestionService($fakeFetcher, new LinguisticMetricsCalculator());
        $res = $service->extractFromUrl('https://example.test/old');

        $this->assertSame(['https://example.test/old', 'https://example.test/new-article'], $fakeFetcher->visited);
        $this->assertSame('Redirect OK', $res['title']);
        $this->assertStringContainsString('Nội dung bài viết sau chuyển hướng.', $res['text']);
        $this->assertSame('https://example.test/new-article', $res['final_url']);
    }

    public function test_extract_from_path_reads_txt_md_and_docx_and_rejects_unsupported(): void
    {
        $service = app(TextIngestionService::class);
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ws_ingest_' . uniqid();
        mkdir($tmpDir, 0777, true);

        try {
            // Markdown
            $mdPath = $tmpDir . DIRECTORY_SEPARATOR . 'sample.md';
            file_put_contents($mdPath, "# Tiêu đề\n\nĐoạn văn bản mẫu tiếng Việt.");
            $mdOut = $service->extractFromPath($mdPath, 'md', 'sample.md');
            $this->assertStringContainsString('Đoạn văn bản mẫu tiếng Việt.', $mdOut['text']);

            // DOCX tạo bằng ZipArchive thật
            $docxPath = $tmpDir . DIRECTORY_SEPARATOR . 'sample.docx';
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($docxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
                . '<w:p><w:r><w:t>Đoạn một trong Word.</w:t></w:r></w:p>'
                . '<w:p><w:r><w:t>Đoạn hai kết bài thôi mà!</w:t></w:r></w:p>'
                . '</w:body></w:document>');
            $zip->close();

            $docxOut = $service->extractFromPath($docxPath, 'docx', 'sample.docx');
            $this->assertSame("Đoạn một trong Word.\n\nĐoạn hai kết bài thôi mà!", $docxOut['text']);
            $this->assertSame(10, $docxOut['word_count']);

            // Extension không hợp lệ -> ValidationException
            $badPath = $tmpDir . DIRECTORY_SEPARATOR . 'malware.exe';
            file_put_contents($badPath, 'binary');
            $this->expectException(ValidationException::class);
            $service->extractFromPath($badPath, 'exe', 'malware.exe');
        } finally {
            @unlink($tmpDir . DIRECTORY_SEPARATOR . 'sample.md');
            @unlink($tmpDir . DIRECTORY_SEPARATOR . 'sample.docx');
            @unlink($tmpDir . DIRECTORY_SEPARATOR . 'malware.exe');
            @rmdir($tmpDir);
        }
    }

    public function test_ingest_many_validates_limits_and_emits_short_sample_warning(): void
    {
        $service = app(TextIngestionService::class);
        $out = $service->ingestMany([
            [
                'source_type'  => 'paste',
                'source_label' => 'Mẫu ngắn',
                'raw_content'  => 'Hôm nay chạy xưởng hơi mệt nhưng vui nha!',
            ],
        ]);

        $this->assertCount(1, $out['samples']);
        $this->assertSame(9, $out['total_words']);
        $this->assertNotEmpty($out['warnings']);
        $this->assertSame(1, $out['aggregated_metrics']['sample_count']);
    }
}
