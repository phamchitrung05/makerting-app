<?php

namespace Modules\Order\Exceptions;

use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Ngoại lệ nghiệp vụ khi AI sắp tạo mới 1 khách hàng CRM
 * nhưng hệ thống phát hiện đã có khách cũ khớp mờ tương tự (tránh tạo
 * khách trùng kiểu `BAPHOUSE` vs `BẮP HOUSE - FB HƯƠNG GIANG`).
 * =====================================================================
 */
class PossibleDuplicateCustomerException extends RuntimeException
{
    /**
     * @param  list<array<string, mixed>>  $candidates
     */
    public function __construct(
        public readonly string $requestedName,
        public readonly ?string $requestedPhone,
        public readonly array $candidates,
        string $message = '',
    ) {
        parent::__construct(
            $message !== ''
                ? $message
                : sprintf(
                    'Phát hiện %d khách hàng CRM tương tự "%s" đã tồn tại — chưa tạo khách mới để tránh trùng dữ liệu. Hãy đối chiếu danh sách `candidates`: nếu đúng là khách cũ thì gọi lại `order.upsert_draft_from_chat` với `customer_id` tương ứng; nếu có nhiều khách gần giống chưa chắc chắn thì hỏi lại chủ shop chọn; chỉ truyền `confirm_create_new_customer: true` khi chắc chắn là khách hoàn toàn mới.',
                    count($candidates),
                    $requestedName,
                ),
        );
    }
}
