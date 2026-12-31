<?php

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo schema nhóm cài đặt 'order_notices'
 * (tin báo khách theo trạng thái đơn và tin báo nợ cho chủ shop).
 * =====================================================================
 */
$field = static fn (string $type, mixed $default, array $rules, string $label, ?string $description = null): array => [
    'type'        => $type,
    'default'     => $default,
    'rules'       => array_merge(['sometimes', 'required'], $rules),
    'label'       => $label,
    'description' => $description,
    'public'      => false,
    'ai_readable' => false,
    'secret'      => false,
];

$modeRules = ['string', 'in:off,manual,auto'];
$timeRules = ['string', 'date_format:H:i'];
$templateRules = ['string', 'max:1000'];
$moneyTemplateRules = [...$templateRules, 'regex:/\{con_lai\}/'];

return [
    'group'       => 'order_notices',
    'label'       => 'Tin báo đơn hàng',
    'description' => 'Tin nhắn cho khách khi đơn làm xong, đã giao và tin báo nợ cho chủ shop.',
    'fields'      => [
        'completed_mode' => $field('string', 'manual', $modeRules, 'Tin Đơn làm xong', 'off: không soạn tin; manual: soạn sẵn, shop bấm gửi; auto: tự gửi.'),
        'delivered_mode' => $field('string', 'manual', $modeRules, 'Tin Đơn đã giao', 'off: không soạn tin; manual: soạn sẵn, shop bấm gửi; auto: tự gửi.'),
        'delay_minutes'  => $field('integer', 10, ['integer', 'min:0', 'max:1440'], 'Số phút chờ trước khi soạn tin'),

        'quiet_hours_enabled' => $field('boolean', true, ['boolean'], 'Không tự gửi trong khung giờ nghỉ'),
        'quiet_hours_start'   => $field('string', '23:00', $timeRules, 'Bắt đầu giờ nghỉ'),
        'quiet_hours_end'     => $field('string', '10:00', $timeRules, 'Hết giờ nghỉ'),

        'template_completed_pickup' => $field(
            'string',
            'Dạ đơn của mình làm xong rồi ạ, mình ghé lấy lúc nào tiện nha.',
            $templateRules,
            'Đơn làm xong, khách tới lấy',
        ),
        'template_completed_shipping' => $field(
            'string',
            'Dạ đơn của mình làm xong rồi ạ, bên em chuẩn bị giao cho mình nha.',
            $templateRules,
            'Đơn làm xong, shop giao',
        ),
        'template_delivered_unpaid' => $field(
            'string',
            'Dạ đơn của mình đã giao rồi ạ. Phần còn lại là {con_lai}, mình chuyển khoản theo mã QR giúp em nha. Nếu mình đã thanh toán rồi thì bỏ qua tin này giúp em ạ.',
            $moneyTemplateRules,
            'Đã giao, còn thiếu tiền',
            'Bắt buộc có {con_lai}. Gửi kèm ảnh đơn có mã QR.',
        ),
        'template_delivered_unpaid_without_image' => $field(
            'string',
            'Dạ đơn của mình đã giao rồi ạ. Phần còn lại là {con_lai} ạ. Nếu mình đã thanh toán rồi thì bỏ qua tin này giúp em ạ.',
            $moneyTemplateRules,
            'Đã giao, còn thiếu tiền, không tạo được ảnh',
            'Bắt buộc có {con_lai}. Dùng khi tạo ảnh đơn bị lỗi.',
        ),
        'template_delivered_paid' => $field(
            'string',
            'Dạ đơn của mình đã giao rồi ạ, em cảm ơn mình nhiều nha.',
            $templateRules,
            'Đã giao, đã trả đủ',
        ),

        'debt_alert_enabled' => $field('boolean', true, ['boolean'], 'Báo chủ shop đơn đã giao còn thiếu tiền'),
        'debt_alert_days'    => $field('integer', 5, ['integer', 'min:1', 'max:90'], 'Số ngày sau khi giao thì báo'),
    ],
];
