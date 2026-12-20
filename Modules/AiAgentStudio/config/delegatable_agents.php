<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Danh sách cho phép (allowlist) các AI Agent mà Center
 * Agent được quyền điều khiển / truyền chỉ thị thông qua cổng duy nhất
 * `studio.delegate_agent`.
 * =====================================================================
 *
 * Nguyên tắc kiến trúc:
 * - Center Agent (`studio.central_assistant`) KHÔNG trực tiếp tham gia
 *   tác nghiệp khách hàng; chỉ báo cáo cho Chủ shop và truyền chỉ thị cho
 *   các Agent tư vấn / tương tác khách nằm trong danh sách dưới đây.
 * - Các Agent kỹ thuật (`writing_style.analyzer`, `visual_style.dna_analyzer`,
 *   `visual_style.art_director`, `writing_style.writer`...) và chính Center
 *   Agent bị loại trừ cứng để tránh gọi nhầm hoặc vòng lặp đệ quy.
 * - Khai báo theo `allowed_scopes` giúp mọi Agent nhân bản mới (vd: Hoa, Hùng
 *   cùng thuộc `omni_inbox`) tự động được nhận diện mà không phải sửa file
 *   config mỗi lần nhân bản.
 *
 * Truy cập qua: `config('aiagentstudio.delegatable_agents.*')`.
 * =====================================================================
 */
return [
    /**
     * Các phạm vi module (`ai_agents.module_scope`) được phép điều phối tự động
     * (bao gồm cả agent gốc lẫn các bản nhân bản đang `is_active = true`).
     */
    'allowed_scopes' => [
        'omni_inbox',
    ],

    /**
     * Danh sách mã agent (`ai_agents.code`) được bật lẻ bổ sung ngoài `allowed_scopes`
     * (nếu sau này có thêm agent tương tác khách ở module khác).
     */
    'allowed_codes' => [
        // Ví dụ: 'customer.care_specialist',
    ],

    /**
     * Danh sách mã agent bị chặn cứng (luôn ưu tiên cao hơn `allowed_scopes` và `allowed_codes`).
     * Tuyệt đối giữ `studio.central_assistant` và các agent kỹ thuật trong nhóm bị loại trừ.
     */
    'blocked_codes' => [
        'studio.central_assistant',
        'writing_style.analyzer',
        'writing_style.writer',
        'visual_style.dna_analyzer',
        'visual_style.art_director',
    ],

    /**
     * Chế độ mặc định khi gọi `studio.delegate_agent(action="dispatch")`.
     * `draft`: agent con tự soạn nháp theo đúng văn phong/skill rồi trả về cho Chủ shop duyệt.
     */
    'default_mode' => 'draft',

    /**
     * Bắt buộc xác nhận 2 bước (`confirmed = true`) trước khi cho phép chế độ `send` / thực thi ra khách.
     */
    'require_confirmation' => true,
];
