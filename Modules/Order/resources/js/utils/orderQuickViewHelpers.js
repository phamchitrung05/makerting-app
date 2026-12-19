/*
 * =====================================================================
 * CHỨC NĂNG FILE: Helper định dạng, in phiếu, sao chép và dựng timeline cho `OrderQuickViewDialog`.
 * =====================================================================
 *
 * Tách riêng logic thuần ra ngoài Vue component để `OrderQuickViewDialog.vue` gọn nhẹ,
 * dễ kiểm tra lint và không trùng lặp xử lý.
 *
 * CÁC HÀM EXPORT:
 * - formatCompactMoney(value): định dạng tiền VND dạng `45.000đ`.
 * - getCustomerInitials(name): lấy chữ cái đại diện (vd `M.` hoặc 2 ký tự đầu).
 * - resolveShippingMethodLabel(method): nhãn phương thức vận chuyển.
 * - buildOrderCopyText(order, formatDateTime): tạo chuỗi tóm tắt đơn để copy clipboard.
 * - buildOrderTimelineEvents(order, payments, shipments, formatCompact): dựng danh sách mốc lịch sử.
 * - printOrderSummary(order, helpers): mở hộp thoại in trình duyệt cho đơn hàng.
 * =====================================================================
 */
/* eslint-disable camelcase */

const SHIPPING_METHOD_LABELS = {
  express: 'Chuyển phát nhanh',
  local_courier: 'Giao nội thành / Shipper',
  freight: 'Chành xe / Vận tải',
  pickup: 'Khách tự nhận tại xưởng',
}

/**
 * CHỨC NĂNG: Định dạng số tiền kiểu `45.000đ` không khoảng trắng.
 * INPUT: value (number|string|null). OUTPUT: string.
 */
export function formatCompactMoney(value) {
  const num = Number(value || 0)

  return `${new Intl.NumberFormat('vi-VN').format(Number.isFinite(num) ? num : 0)}đ`
}

/**
 * CHỨC NĂNG: Lấy ký tự viết tắt đại diện cho khách hàng (khớp avatar trong modal xem nhanh).
 * INPUT: name (string|null). OUTPUT: string.
 */
export function getCustomerInitials(name) {
  const clean = String(name || '').trim()
  if (!clean)
    return 'KH'

  const first = clean.charAt(0).toUpperCase()

  return `${first}.`
}

/**
 * CHỨC NĂNG: Chuyển mã `shipping_method` sang nhãn tiếng Việt dễ đọc.
 * INPUT: method (string|null). OUTPUT: string.
 */
export function resolveShippingMethodLabel(method) {
  if (!method)
    return 'Chưa chỉ định'

  return SHIPPING_METHOD_LABELS[method] || method
}

/**
 * CHỨC NĂNG: Dựng nội dung text sạch để sao chép nhanh thông tin đơn hàng.
 * INPUT: order (Object), formatDateTime (Function). OUTPUT: string.
 */
export function buildOrderCopyText(order, formatDateTime) {
  if (!order)
    return ''

  const lines = [
    `Đơn hàng #${order.order_code || ''}`,
    `Khách hàng: ${order.customer?.name || order.customer_name || 'Khách lẻ'}`,
    `SĐT: ${order.customer?.phone || order.customer_phone || '-'}`,
    `Trạng thái: ${order.status_label || '-'}`,
    `Giao hàng: ${order.delivery_status_label || '-'}`,
    ...(order.shipping_method_name || order.shipping_method ? [`Vận chuyển: ${order.shipping_method_name || resolveShippingMethodLabel(order.shipping_method)}`] : []),
    ...(order.driver_name ? [`Tài xế: ${[order.driver_name, order.driver_phone].filter(Boolean).join(' • ')}`] : []),
    `Thanh toán: ${order.payment_status_label || '-'}`,
    `Ngày tạo: ${formatDateTime(order.created_at) || '-'}`,
    `Tổng cộng: ${formatCompactMoney(order.total_amount)}`,
  ]

  return lines.join('\n')
}

/**
 * CHỨC NĂNG: Tổng hợp dòng thời gian lịch sử đơn hàng từ mốc hệ thống, thanh toán và giao hàng.
 * INPUT: order (Object), payments (Array), shipments (Array). OUTPUT: Array<Object>.
 */
export function buildOrderTimelineEvents(order, payments = [], shipments = []) {
  if (!order)
    return []

  const events = []

  if (order.created_at) {
    events.push({
      id: 'order-created',
      title: 'Khởi tạo đơn hàng',
      description: `Mã đơn #${order.order_code} (${order.order_type_label || 'Đơn giao 1 lần'})`,
      timestamp: order.created_at,
      color: 'primary',
      icon: 'tabler-file-plus',
    })
  }

  if (order.confirmed_at) {
    events.push({
      id: 'order-confirmed',
      title: 'Bắt đầu xử lý sản xuất',
      description: 'Đơn hàng được chuyển sang công đoạn Đang xử lý',
      timestamp: order.confirmed_at,
      color: 'info',
      icon: 'tabler-settings',
    })
  }

  if (order.completed_at) {
    events.push({
      id: 'order-completed',
      title: 'Hoàn thành sản xuất',
      description: order.order_type === 'consignment'
        ? 'Đã hoàn thành và đồng bộ vào Kho ký gửi'
        : 'Đơn hàng hoàn thành sản xuất',
      timestamp: order.completed_at,
      color: 'success',
      icon: 'tabler-circle-check',
    })
  }

  if (order.cancelled_at) {
    events.push({
      id: 'order-cancelled',
      title: 'Đơn hàng đã hủy',
      description: order.cancel_reason || 'Không có lý do hủy cụ thể',
      timestamp: order.cancelled_at,
      color: 'error',
      icon: 'tabler-circle-x',
    })
  }

  payments.forEach(p => {
    const ts = p.paid_at || p.created_at
    if (!ts)
      return

    events.push({
      id: `payment-${p.id}`,
      title: `${p.transaction_type_label || 'Thanh toán'} #${p.payment_code}`,
      description: `${formatCompactMoney(p.amount)} • ${p.method_label || p.method} (${p.status_label || p.status})`,
      timestamp: ts,
      color: p.status === 'cancelled' ? 'secondary' : (p.transaction_type === 'refund' ? 'warning' : 'success'),
      icon: 'tabler-credit-card',
    })
  })

  shipments.forEach(s => {
    const ts = s.delivered_at || s.dispatched_at || s.created_at
    if (!ts)
      return

    events.push({
      id: `shipment-${s.id}`,
      title: `Phiếu giao hàng #${s.shipment_code}`,
      description: `${s.shipment_type_label || ''} • ${s.total_quantity || 0} sp (${s.status_label || s.status})`,
      timestamp: ts,
      color: s.status === 'delivered' ? 'success' : (s.status === 'cancelled' ? 'error' : 'primary'),
      icon: 'tabler-truck-delivery',
    })
  })

  return events.sort((a, b) => new Date(b.timestamp).getTime() - new Date(a.timestamp).getTime())
}

/**
 * CHỨC NĂNG: Escape ký tự HTML an toàn trước khi render bản in đơn hàng.
 * INPUT: text (string|null). OUTPUT: string.
 */
function escapeHtml(text) {
  return String(text ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;')
}

/**
 * CHỨC NĂNG: Mở cửa sổ in sạch cho chi tiết đơn hàng đang xem nhanh.
 * INPUT: order (Object), formatDateTime (Function). OUTPUT: boolean.
 */
export function printOrderSummary(order, formatDateTime) {
  if (!order)
    return false

  const win = window.open('', '_blank', 'width=900,height=700')
  if (!win)
    return false

  const items = Array.isArray(order.items) ? order.items : []

  const itemRowsHtml = items.map(item => {
    const qty = Number(item.quantity || 0)
    const serviceUnitPrice = Number(item.service_unit_price || 0)
    const serviceTotal = Number(item.service_total ?? (serviceUnitPrice * qty))
    const hasService = Boolean(item.service_name) || serviceUnitPrice > 0 || serviceTotal > 0

    const serviceHtml = hasService
      ? `${escapeHtml(item.service_name || 'Dịch vụ kèm theo')}<br><small>${escapeHtml(formatCompactMoney(serviceUnitPrice))} × ${qty} = ${escapeHtml(formatCompactMoney(serviceTotal))}</small>`
      : '-'

    return `
    <tr>
      <td>${escapeHtml(item.product_name)}${item.variant_name ? `<br><small>Biến thể: ${escapeHtml(item.variant_name)}</small>` : ''}${item.specifications_note ? `<br><small>Quy cách: ${escapeHtml(item.specifications_note)}</small>` : ''}</td>
      <td>${escapeHtml(item.sku || '-')}</td>
      <td style="text-align:right">${qty} ${escapeHtml(item.unit || 'cái')}</td>
      <td style="text-align:right">${escapeHtml(formatCompactMoney(item.unit_price))}</td>
      <td>${serviceHtml}</td>
      <td style="text-align:right">${escapeHtml(formatCompactMoney(item.line_total))}</td>
    </tr>`
  }).join('')

  const html = `<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8" />
  <title>Đơn hàng #${escapeHtml(order.order_code)}</title>
  <style>
    body { font-family: Arial, sans-serif; color: #1f2937; padding: 24px; line-height: 1.5; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    .meta { color: #6b7280; font-size: 13px; margin-bottom: 16px; }
    .grid { display: flex; gap: 16px; margin-bottom: 16px; }
    .box { flex: 1; border: 1px solid #e5e7eb; border-radius: 8px; padding: 12px; font-size: 13px; }
    .box h3 { margin: 0 0 8px; font-size: 14px; }
    table { width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 13px; }
    th, td { border: 1px solid #e5e7eb; padding: 8px; text-align: left; }
    th { background: #f9fafb; }
    .totals { margin-top: 16px; width: 320px; margin-left: auto; font-size: 13px; }
    .totals div { display: flex; justify-content: space-between; padding: 4px 0; }
    .totals .grand { font-weight: bold; font-size: 15px; border-top: 1px solid #d1d5db; padding-top: 8px; margin-top: 4px; }
  </style>
</head>
<body>
  <h1>Chi tiết đơn hàng #${escapeHtml(order.order_code)}</h1>
  <div class="meta">Ngày tạo: ${escapeHtml(formatDateTime(order.created_at) || '-')} • Trạng thái: ${escapeHtml(order.status_label || '-')}</div>
  <div class="grid">
    <div class="box">
      <h3>Thông tin khách hàng</h3>
      <div><strong>${escapeHtml(order.customer?.name || order.customer_name || '-')}</strong></div>
      <div>SĐT: ${escapeHtml(order.customer?.phone || order.customer_phone || '-')}</div>
      <div>Địa chỉ: ${escapeHtml(order.customer?.address || order.customer_address || '-')}</div>
    </div>
    <div class="box">
      <h3>Thông tin xử lý</h3>
      <div>Loại đơn: ${escapeHtml(order.order_type_label || '-')}</div>
      <div>Giao hàng: ${escapeHtml(order.delivery_status_label || '-')}</div>
      <div>Thanh toán: ${escapeHtml(order.payment_status_label || '-')}</div>
    </div>
  </div>
  <table>
    <thead>
      <tr>
        <th>Sản phẩm</th>
        <th>SKU</th>
        <th style="text-align:right">SL</th>
        <th style="text-align:right">Đơn giá</th>
        <th>Dịch vụ</th>
        <th style="text-align:right">Thành tiền</th>
      </tr>
    </thead>
    <tbody>${itemRowsHtml}</tbody>
  </table>
  <div class="totals">
    <div><span>Tiền sản phẩm</span><span>${escapeHtml(formatCompactMoney(order.subtotal))}</span></div>
    <div><span>Tiền dịch vụ</span><span>${escapeHtml(formatCompactMoney(order.service_fee))}</span></div>
    <div><span>Giảm giá</span><span>${escapeHtml(formatCompactMoney(order.discount_amount))}</span></div>
    <div><span>Phí vận chuyển</span><span>${escapeHtml(formatCompactMoney(order.shipping_fee))}</span></div>
    <div class="grand"><span>Tổng cộng</span><span>${escapeHtml(formatCompactMoney(order.total_amount))}</span></div>
  </div>
</body>
</html>`

  win.document.open()
  win.document.write(html)
  win.document.close()
  win.focus()
  win.print()

  return true
}
