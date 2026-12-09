/*
 * =====================================================================
 * CHỨC NĂNG FILE: Các hàm thuần định dạng hiển thị tài nguyên media
 * trong cột ngữ cảnh hội thoại OmniInbox.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt trong `utils/` với tiền tố domain `omniMedia*` để tránh trùng tên
 *   khi `unplugin-auto-import` quét toàn cục.
 *
 * CÁC HÀM EXPORT TRONG FILE:
 * - omniMediaOriginColor(origin): Trả màu Vuetify theo nguồn ảnh (`ai`/`customer`/`staff`).
 * - omniMediaOriginLabel(origin): Trả nhãn ngắn gọn (`AI`/`Khách`/`NV`).
 * - formatOmniMediaDate(iso)    : Định dạng thời gian ngắn gọn theo locale vi-VN.
 * - formatOmniMediaSize(bytes)  : Định dạng dung lượng tệp sang B / KB / MB.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : `origin` (string), `iso` (string), `bytes` (number).
 * - OUTPUT: Chuỗi hiển thị thuần.
 * =====================================================================
 */

export function omniMediaOriginColor(origin) {
  if (origin === 'ai')
    return 'primary'
  if (origin === 'customer')
    return 'success'

  return 'info'
}

export function omniMediaOriginLabel(origin) {
  if (origin === 'ai')
    return 'AI'
  if (origin === 'customer')
    return 'Khách'

  return 'NV'
}

export function formatOmniMediaDate(iso) {
  if (!iso)
    return ''

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return ''

  return d.toLocaleString('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function formatOmniMediaSize(bytes) {
  const n = Number(bytes || 0)
  if (!n)
    return ''
  if (n < 1024)
    return `${n} B`
  if (n < 1024 * 1024)
    return `${(n / 1024).toFixed(1)} KB`

  return `${(n / (1024 * 1024)).toFixed(1)} MB`
}
