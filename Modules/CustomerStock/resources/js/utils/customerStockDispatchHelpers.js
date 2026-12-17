/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pure helpers định dạng tiền, ngày, avatar và in phiếu thu xuất kho ký gửi.
 * =====================================================================
 *
 * Không chứa trạng thái reactive hay lời gọi API, đặt tại `utils/` theo chuẩn
 * `FRONTEND-FOLDER-NAMING-STANDARD`.
 *
 * CÁC HÀM EXPORT:
 * - formatStockMoney(value, withSpace): định dạng tiền VND (`170.000đ` hoặc `170.000 đ`).
 * - formatDispatchDateLines(iso, formatDateFn): tách ngày & giờ để hiển thị 2 dòng trong bảng.
 * - getDispatchCustomerInitials(name): lấy 2 ký tự viết tắt đại diện khách hàng.
 * - printStockDispatchReceipt(row, customer, order, formatDateFn): mở cửa sổ in phiếu thu.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { formatStockNumber } from '../data/customerStockStaticData'

/**
 * CHỨC NĂNG: Định dạng tiền tệ VNĐ làm tròn nguyên.
 * INPUT: value (number|string|null), withSpace (boolean). OUTPUT: string.
 */
export function formatStockMoney(value, withSpace = false) {
  const num = Number(value || 0)
  const formatted = new Intl.NumberFormat('vi-VN').format(Number.isFinite(num) ? Math.round(num) : 0)

  return withSpace ? `${formatted} đ` : `${formatted}đ`
}

/**
 * CHỨC NĂNG: Tách ngày và giờ (`HH:mm`) từ chuỗi ISO để hiển thị gọn trên 2 dòng.
 * INPUT: iso (string|null), formatDateFn (Function). OUTPUT: { date: string, time: string }.
 */
export function formatDispatchDateLines(iso, formatDateFn) {
  if (!iso)
    return { date: '', time: '' }

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return { date: '', time: '' }

  const pad = n => String(n).padStart(2, '0')

  return {
    date: formatDateFn(iso),
    time: `${pad(d.getHours())}:${pad(d.getMinutes())}`,
  }
}

/**
 * CHỨC NĂNG: Tạo chuỗi 2 ký tự viết tắt cho avatar khách hàng.
 * INPUT: name (string|null). OUTPUT: string.
 */
export function getDispatchCustomerInitials(name) {
  const clean = String(name || 'KH').trim()
  if (!clean)
    return 'KH'

  const parts = clean.split(/\s+/).filter(Boolean)
  if (parts.length === 1)
    return parts[0].slice(0, 2).toUpperCase()

  return `${parts[0][0] || ''}${parts[parts.length - 1][0] || ''}`.toUpperCase()
}

/**
 * CHỨC NĂNG: Escape HTML an toàn khi dựng mẫu HTML in phiếu thu xuất kho.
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
 * CHỨC NĂNG: Mở cửa sổ in nhanh phiếu thu & xác nhận xuất kho cho một đợt giao.
 * INPUT: row (Object), customer (?Object), order (?Object), formatDateFn (Function).
 * OUTPUT: boolean (`false` nếu trình duyệt chặn popup).
 */
export function printStockDispatchReceipt(row, customer, order, formatDateFn) {
  const code = row.payment_code || row.shipment_code
  const dateInfo = formatDispatchDateLines(row.collected_at, formatDateFn)

  const itemsHtml = (row.items || []).map((item, idx) => `
    <tr>
      <td>${idx + 1}</td>
      <td>${escapeHtml(item.product_name)}${item.variant_name ? `<div style="font-size:12px;color:#666">${escapeHtml(item.variant_name)}</div>` : ''}</td>
      <td>${escapeHtml(item.sku || '—')}</td>
      <td>${escapeHtml(item.unit || 'cái')}</td>
      <td style="text-align:right">${formatStockNumber(item.quantity)}</td>
    </tr>
  `).join('')

  const statusText = row.payment_status === 'confirmed' ? 'Đã xác nhận thu tiền' : 'Chưa xác nhận thu tiền'

  const html = `<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8" />
  <title>Phiếu thu ${escapeHtml(code)}</title>
  <style>
    body { font-family: Arial, sans-serif; color: #111827; padding: 24px; max-width: 780px; margin: 0 auto; }
    h2 { margin: 0 0 4px; }
    .meta { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 24px; margin: 16px 0; font-size: 14px; }
    table { width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px; }
    th, td { border: 1px solid #e5e7eb; padding: 8px 10px; text-align: left; }
    th { background: #f9fafb; }
    .totals { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-top: 16px; }
    .card { border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px; }
    .card .label { font-size: 12px; color: #6b7280; margin-bottom: 4px; }
    .card .val { font-size: 16px; font-weight: 700; }
  </style>
</head>
<body>
  <h2>PHIẾU THU & XÁC NHẬN XUẤT KHO</h2>
  <div style="color:#6b7280;font-size:13px">Mã phiếu: <strong>${escapeHtml(code)}</strong> • Đợt xuất: <strong>${escapeHtml(row.shipment_code)}</strong></div>
  <div class="meta">
    <div><strong>Khách hàng:</strong> ${escapeHtml(customer?.name || 'Khách lẻ')}</div>
    <div><strong>Mã Order:</strong> ${escapeHtml(order?.order_code || '—')}</div>
    <div><strong>Điện thoại:</strong> ${escapeHtml(customer?.phone || '—')}</div>
    <div><strong>Ngày:</strong> ${escapeHtml(`${dateInfo.date} ${dateInfo.time}`.trim())}</div>
    <div><strong>Địa chỉ:</strong> ${escapeHtml(customer?.address || '—')}</div>
    <div><strong>Trạng thái:</strong> ${escapeHtml(statusText)}</div>
  </div>
  <table>
    <thead>
      <tr><th>STT</th><th>Sản phẩm</th><th>SKU</th><th>ĐVT</th><th style="text-align:right">SL xuất</th></tr>
    </thead>
    <tbody>${itemsHtml}</tbody>
  </table>
  <div class="totals">
    <div class="card"><div class="label">Tiền sản phẩm</div><div class="val">${escapeHtml(formatStockMoney(row.product_amount))}</div></div>
    <div class="card"><div class="label">Tiền dịch vụ</div><div class="val" style="color:#2563eb">${escapeHtml(formatStockMoney(row.service_fee))}</div></div>
    <div class="card"><div class="label">Phí giao hàng</div><div class="val">${escapeHtml(formatStockMoney(row.shipping_fee))}</div></div>
    <div class="card"><div class="label">Tổng số tiền</div><div class="val" style="color:#16a34a">${escapeHtml(formatStockMoney(row.total_amount))}</div></div>
  </div>
</body>
</html>`

  const win = window.open('', '_blank', 'width=860,height=680')
  if (!win)
    return false

  win.document.open()
  win.document.write(html)
  win.document.close()
  win.focus()
  win.print()

  return true
}
