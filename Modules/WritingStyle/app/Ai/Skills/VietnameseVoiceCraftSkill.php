<?php

namespace Modules\WritingStyle\Ai\Skills;

use Modules\Core\Contracts\HasSkillDependenciesContract;
use Modules\Core\Contracts\StudioSkillContract;
use Modules\Core\DTOs\SkillDependencySetDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Skill `writing_style.vietnamese_voice_craft` — Kỹ thuật
 * Hành văn & Giữ giọng Tiếng Việt Tự nhiên.
 * =====================================================================
 *
 * Thuộc Tầng 3 trong kiến trúc 3 tầng hướng dẫn Agent của `WritingStyle`:
 * chứa tri thức chuyên sâu về kiểm soát nhịp câu, rải trợ từ/hư từ tiếng Việt,
 * chống sáo rỗng "văn dịch AI" và chống rò rỉ dữ kiện bài mẫu cũ.
 *
 * Được dùng chung cho `writing_style.writer` lẫn các Agent của `Blog`,
 * `SocialPublisher`, `VideoStudio` qua cơ chế `LoadSkill` của `AiAgentStudio`
 * mà không phải nhồi cứng vào `system_prompt`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - code()         : trả `'writing_style.vietnamese_voice_craft'`.
 * - module()       : trả `'writingstyle'`.
 * - name()         : tên hiển thị tiếng Việt trên Studio UI.
 * - description()  : điều kiện kích hoạt để `LoadSkill` nhận diện đúng lúc.
 * - instructions() : cẩm nang kỹ thuật hành văn tiếng Việt tự nhiên.
 * - files()        : nạp 4 tài liệu Markdown phụ trợ (`references/*`, `channels/*`)
 *                    để Agent tra cứu theo nhu cầu qua `LoadSkill(name, path)`.
 * =====================================================================
 */
class VietnameseVoiceCraftSkill implements StudioSkillContract, HasSkillDependenciesContract
{
    public const CODE = 'writing_style.vietnamese_voice_craft';

    /** Danh sách tài liệu tham chiếu phụ trợ theo thứ tự cố định. */
    private const RESOURCE_FILES = [
        'references/banned-calques.md',
        'references/locale-formatting.md',
        'references/register-matrix.md',
        'channels/long-form.md',
    ];

    /**
     * CHỨC NĂNG: Trả mã Skill duy nhất trong hệ thống.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * CHỨC NĂNG: Trả slug module sở hữu (`writingstyle`).
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return 'writingstyle';
    }

    /**
     * CHỨC NĂNG: Trả tên hiển thị tiếng Việt của Skill.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function name(): string
    {
        return 'Kỹ thuật Hành văn & Giữ giọng Tiếng Việt';
    }

    /**
     * CHỨC NĂNG: Mô tả điều kiện kích hoạt để Agent nạp Skill đúng lúc.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function description(): string
    {
        return 'Cẩm nang giữ nhịp tiếng Việt tự nhiên, rải trợ từ/hư từ chuẩn mực, chống sáo rỗng văn dịch AI và cách ly dữ kiện mẫu khi viết bài bám sát Writing Profile DNA.';
    }

    /**
     * CHỨC NĂNG: Trả nội dung Markdown cẩm nang kỹ thuật hành văn tiếng Việt.
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function instructions(): string
    {
        return <<<'MARKDOWN'
# Kỹ thuật Hành văn & Giữ giọng Tiếng Việt Tự nhiên (Vietnamese Voice Craft)

Áp dụng cẩm nang này mỗi khi viết hoặc biên tập nội dung tiếng Việt theo một hồ sơ DNA văn phong (`WritingProfile`).

## 1. Khóa chặt Vai vế & Hệ xưng hô (Persona Lock)
- Giữ **một hệ xưng hô thống nhất và tương xứng** từ đầu tới cuối đúng theo DNA (`pronoun_pairing_rules`, `self_pronouns` ↔ `audience_pronouns`).
- Không trượt ngôi hoặc ghép lệch vai vế (vd: đã gọi *bạn* thì tự xưng *mình / bên mình*, **không** xưng *em ↔ bạn*; đã xưng *em* thì gọi *anh / chị / anh/chị*).
- Khi cần tra trục **thuần Việt vs Hán-Việt**, lượng từ và bảng vai vế: gọi `LoadSkill` với `path: "references/register-matrix.md"`.

## 2. Nhịp thở, Độ dài câu & Cấu trúc đoạn
- Xen kẽ **câu ngắn tạo điểm nhấn** với **câu trung bình/dài giải thích mạch ý**, bám sát `metrics` của DNA.
- Tránh lặp 5–6 câu liền cùng cấu trúc ngữ pháp (vd: `[Chủ ngữ] không chỉ [A] mà còn [B]`).
- Giữ đoạn ngắn dễ đọc trên điện thoại; không nhồi chữ thành khối dày đặc.

## 3. Rải Trợ từ, Hư từ & Dấu câu đúng liều lượng
- Chỉ dùng trợ từ (*nha, nhé, luôn, á, nè, thật sự...*) khi xuất hiện trong DNA; rải điểm xuyết ở vị trí tự nhiên — **không** gắn trợ từ hoặc emoji cuối mọi câu.
- Tuân thủ thói quen dấu câu của DNA (`—`, `...`, ngoặc đơn, `?` / `!`).

## 4. Triệt tiêu "Văn dịch AI" & Chuẩn Định dạng Việt Nam
- Tránh mở bài khuôn mẫu AI, cấu trúc dịch từng chữ từ tiếng Anh và từ khẳng định tuyệt đối (*số 1, tốt nhất, 100% đảm bảo*) khi không có căn cứ.
- Dùng định dạng chuẩn Việt Nam (`695.000đ`, `dd/MM/yyyy`, giờ 24h, SĐT nhóm rõ, địa chỉ từ nhỏ đến lớn).
- Khi cần đối chiếu chi tiết: gọi `LoadSkill` với `path: "references/banned-calques.md"` hoặc `path: "references/locale-formatting.md"`.

## 5. Tách tuyệt đối Giọng văn khỏi Dữ kiện Bài mẫu
- `style_anchors` chỉ để học **nhịp điệu và cách chuyển ý** — **không sao chép câu chữ hay ý tưởng nội dung**.
- Không để lọt dữ kiện trong `source_specific_items` (tên shop, giá, SĐT, địa chỉ cũ) sang nội dung mới; chỉ dùng dữ kiện thật trong ngữ cảnh/tool.

## 6. Tài liệu Chuyên sâu theo Kênh (Nạp khi cần)
- **Tư vấn bán hàng (`sales_consultation`):** Ưu tiên thuần Việt gọn 2–4 câu, xử lý băn khoăn mềm mỏng (cặp câu Sai/Đúng nằm ở skill `omni_inbox.sales_consultation`).
- **AI Agent / Trợ lý (`agent`):** Đi thẳng ý chính, tránh thuật ngữ kỹ thuật, tách nhóm ý bằng icon & highlight `【...】` (cấm Markdown thô `**...**` trên Zalo/Messenger).
- **Nội dung dài & Kịch bản (`social_post`, `article`, `video_script`):** Gọi `LoadSkill` với `path: "channels/long-form.md"`.
MARKDOWN;
    }

    /**
     * CHỨC NĂNG: Đọc các tài liệu Markdown phụ trợ của Skill thành map `path => content`.
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: đọc file nội bộ module.
     */
    public function files(): array
    {
        $baseDir = dirname(__DIR__, 3) . '/resources/ai/skills/vietnamese_voice_craft';
        $files = [];

        foreach (self::RESOURCE_FILES as $relativePath) {
            $fullPath = $baseDir . '/' . $relativePath;
            if (! is_file($fullPath)) {
                continue;
            }

            $content = file_get_contents($fullPath);
            if ($content !== false) {
                $files[$relativePath] = $content;
            }
        }

        return $files;
    }

    /**
     * CHỨC NĂNG: Khai báo Skill thuần hướng dẫn (`pure_instruction`, `SK03`).
     * INPUT: không. OUTPUT: SkillDependencySetDto.
     */
    public function dependencies(): SkillDependencySetDto
    {
        return SkillDependencySetDto::empty();
    }
}
