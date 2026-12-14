<?php

namespace Modules\OmniInbox\Ai\Learning;

use Modules\AiAgentStudio\Services\StudioPiiAnonymizer;
use Modules\OmniInbox\Models\InboxContact;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter ẩn danh PII cho `OmniInbox` (`PiiAnonymizer`).
 * =====================================================================
 *
 * Trích thông tin nhạy cảm từ `InboxContact` (`address`, `email`, `phone`,
 * `display_name`) rồi ủy quyền toàn bộ logic regex/ẩn danh xuống bộ lõi
 * dùng chung `StudioPiiAnonymizer` của `AiAgentStudio` (không lặp code).
 * =====================================================================
 */
class PiiAnonymizer
{
    public const TOKEN_PHONE = StudioPiiAnonymizer::TOKEN_PHONE;
    public const TOKEN_EMAIL = StudioPiiAnonymizer::TOKEN_EMAIL;
    public const TOKEN_ADDRESS = StudioPiiAnonymizer::TOKEN_ADDRESS;
    public const TOKEN_NAME = StudioPiiAnonymizer::TOKEN_NAME;
    public const TOKEN_PROFILE_LINK = StudioPiiAnonymizer::TOKEN_PROFILE_LINK;

    protected readonly StudioPiiAnonymizer $studioAnonymizer;

    public function __construct(?StudioPiiAnonymizer $studioAnonymizer = null)
    {
        $this->studioAnonymizer = $studioAnonymizer ?? app(StudioPiiAnonymizer::class);
    }

    /**
     * CHỨC NĂNG: Ẩn danh toàn bộ PII trong văn bản bằng `StudioPiiAnonymizer` kèm ngữ cảnh `InboxContact`.
     *
     * @param  list<string>  $extraNames
     * @param  list<string>  $extraAddresses
     */
    public function anonymize(
        string $text,
        ?InboxContact $contact = null,
        array $extraNames = [],
        array $extraAddresses = [],
    ): string {
        $context = [
            'names'     => $extraNames,
            'addresses' => $extraAddresses,
        ];

        if ($contact !== null) {
            if (is_string($contact->display_name) && trim($contact->display_name) !== '') {
                $context['display_name'] = trim($contact->display_name);
            }
            if (is_string($contact->address) && trim($contact->address) !== '') {
                $context['address'] = trim($contact->address);
            }
            if (is_string($contact->email) && trim($contact->email) !== '') {
                $context['email'] = trim($contact->email);
            }
            if (is_string($contact->phone) && trim($contact->phone) !== '') {
                $context['phone'] = trim($contact->phone);
            }
        }

        return $this->studioAnonymizer->anonymize($text, $context);
    }
}
