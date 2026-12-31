<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum chế độ của từng loại tin báo khách (`OrderNoticeMode`).
 * =====================================================================
 *
 * - `off`    : không soạn tin.
 * - `manual` : soạn sẵn, chờ shop bấm gửi.
 * - `auto`   : soạn xong thì tự gửi.
 * =====================================================================
 */
enum OrderNoticeMode: string
{
    case Off = 'off';
    case Manual = 'manual';
    case Auto = 'auto';
}
