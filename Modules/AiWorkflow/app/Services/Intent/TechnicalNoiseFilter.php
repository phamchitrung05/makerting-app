<?php

namespace Modules\AiWorkflow\Services\Intent;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lọc rác kỹ thuật và xác nhận thuần túy, không chứa từ khóa nghiệp vụ.
 * CÁC HÀM/METHOD TRONG FILE:
 * - normalize(): chuẩn hóa Unicode và khoảng trắng.
 * - isEmptyOrEmojiOnly(): nhận diện tin trống/biểu cảm.
 * - isStandaloneGreetingOrFaq(): nhận diện xã giao và FAQ đứng độc lập.
 * - isPureShortConfirmation(): whitelist câu xác nhận tối đa bốn từ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): văn bản → phân loại thuần PHP, không gọi AI/DB.
 * =====================================================================
 */
class TechnicalNoiseFilter
{
    /** INPUT: Văn bản Unicode. OUTPUT: Chữ thường, chỉ giữ chữ/số/khoảng trắng. */
    public function normalize(string $text): string
    {
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($text, 'UTF-8')) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $clean) ?? '');
    }

    /** INPUT: Tin gốc có thể chứa placeholder ảnh. OUTPUT: Có phải tin trống/thuần emoji. */
    public function isEmptyOrEmojiOnly(string $rawText): bool
    {
        if (str_contains(mb_strtolower($rawText, 'UTF-8'), '[ảnh khách gửi:')) {
            return false;
        }

        return trim($rawText) === '' || $this->normalize($rawText) === '';
    }

    /** INPUT: Tin gốc. OUTPUT: Mã rác kỹ thuật hoặc null nếu có thể mang ngữ cảnh. */
    public function isStandaloneGreetingOrFaq(string $rawText): ?string
    {
        if ($this->isEmptyOrEmojiOnly($rawText)) {
            return 'empty_or_emoji';
        }
        $norm = $this->normalize($rawText);
        $greeting = '(?:alo|hi|hello|xin chào|xin chao|chào|chao|cảm ơn|cam on|thanks|tks|thank you)';
        $address = '(?:shop|em|ad|bạn|ban|anh|chị|chi)';
        if (preg_match('/^(?:' . $greeting . '(?: ' . $address . ')?(?: ạ| nha| nhé)?|'
            . $address . ' (?:ơi|oi)|dạ(?: ok)?|da(?: ok)?|vâng|vang|ok|oke|okay|'
            . 'có ai không|co ai khong|có đó không|co do khong|shop còn mở không|shop con mo khong)$/u', $norm) === 1) {
            return 'greeting_or_smalltalk';
        }
        $faq = '(?:mấy giờ mở(?: cửa)?|mấy giờ đóng(?: cửa)?|mở(?: cửa)? tới(?: mấy giờ)?|'
            . 'giờ làm việc|địa chỉ(?: shop| ở đâu)?|shop ở đâu|số điện thoại(?: shop)?|hotline|'
            . 'may gio mo|may gio dong|mo cua toi(?: may gio)?|gio lam viec|dia chi shop|shop o dau)';
        if (preg_match('/^(?:(?:shop|em|cho mình hỏi|cho chị hỏi) )?' . $faq
            . '(?: (?:shop|là gì|ở đâu|vậy|ạ|em|nhỉ|nhé|nha))*$/u', $norm) === 1) {
            return 'greeting_or_smalltalk';
        }
        // Chỉ nhận thán từ vô nghĩa đứng riêng; tên riêng và tín hiệu ngắn vẫn đi tiếp.
        if (count(explode(' ', $norm)) <= 2 && preg_match('/\d/u', $rawText) !== 1
            && preg_match('/^(?:ơ|ơi|hả|à|ờ|ủa|hử)(?: (?:ơ|ơi|hả|à|ờ|ủa|hử))?$/u', $norm) === 1) {
            return 'short_noise';
        }

        return null;
    }

    /** INPUT: Phản hồi khách. OUTPUT: true chỉ khi xác nhận thuần túy, không số/mô tả mới. */
    public function isPureShortConfirmation(string $rawText): bool
    {
        $norm = $this->normalize($rawText);
        if ($norm === '' || preg_match('/\d/u', $rawText) === 1 || count(explode(' ', $norm)) > 4) {
            return false;
        }
        $agree = '(?:ok|oke|okay|okie|dạ|da|vâng|vang|ừ|uh|chốt|chot|duyệt|duyet|'
            . 'đồng ý|dong y|đúng(?: rồi)?|dung(?: roi)?|chuẩn(?: rồi)?|chuan(?: roi)?|'
            . 'được(?: rồi)?|duoc(?: roi)?|nhất trí|nhat tri|tiến hành|tien hanh)';
        $suffix = '(?:em|shop|nhé|nhe|nha|ạ|a|nhỉ|đi|di|luôn|luon|mẫu này|mau nay|phương án này|vậy đi)';

        return preg_match('/^' . $agree . '(?: ' . $agree . ')*(?: ' . $suffix . ')*$/u', $norm) === 1;
    }
}
