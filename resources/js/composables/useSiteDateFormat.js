/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable chuẩn hóa định dạng ngày/giờ theo Setting `site.date_format`.
 * =====================================================================
 *
 * Đồng bộ cấu hình `date_format` (`DD/MM/YYYY` | `YYYY-MM-DD` | `MM/DD/YYYY`)
 * từ API `/v1/admin/settings/public` (cache singleton toàn SPA) để toàn bộ
 * bảng dữ liệu và `AppDateTimePicker` hiển thị thống nhất theo cài đặt chung,
 * đồng thời chuyển đổi an toàn về ISO `YYYY-MM-DD` trước khi gửi Backend Laravel.
 *
 * CÁC HÀM EXPORT:
 * - syncSiteDateFormat(fmt): cập nhật cache định dạng ngày từ Settings.
 * - ensureSiteDateFormat(): gọi API lấy setting `site.date_format` (dedupe).
 * - useSiteDateFormat(): trả về `dateFormat`, `flatpickrDateFormat`, `formatDate`,
 *   `formatDateTime`, `toIsoDate`, `ensureSiteDateFormat`.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : giá trị ngày ISO/string từ API hoặc picker và cấu hình `site.date_format`.
 * - OUTPUT: chuỗi ngày hiển thị đúng định dạng Setting & chuỗi `YYYY-MM-DD` gửi API.
 * =====================================================================
 */
import { computed, ref } from 'vue'
import { $api } from '@/utils/api'

const VALID_FORMATS = new Set(['DD/MM/YYYY', 'YYYY-MM-DD', 'MM/DD/YYYY'])

const FLATPICKR_MAP = {
  'DD/MM/YYYY': 'd/m/Y',
  'YYYY-MM-DD': 'Y-m-d',
  'MM/DD/YYYY': 'm/d/Y',
}

const currentDateFormat = ref('DD/MM/YYYY')
let loaded = false
let inFlightPromise = null

/**
 * CHỨC NĂNG: Đồng bộ giá trị `date_format` hợp lệ vào cache singleton của composable.
 * INPUT: format (string). OUTPUT: void.
 */
export function syncSiteDateFormat(format) {
  if (typeof format === 'string' && VALID_FORMATS.has(format)) {
    currentDateFormat.value = format
    loaded = true
  }
}

/**
 * CHỨC NĂNG: Nạp `site.date_format` từ API public settings một lần duy nhất (dedupe).
 * INPUT: không. OUTPUT: Promise<string>.
 */
export async function ensureSiteDateFormat() {
  if (loaded)
    return currentDateFormat.value

  if (!inFlightPromise) {
    inFlightPromise = $api('/v1/admin/settings/public')
      .then(data => {
        if (data?.date_format)
          syncSiteDateFormat(data.date_format)
        else
          loaded = true

        return currentDateFormat.value
      })
      .catch(() => currentDateFormat.value)
      .finally(() => {
        inFlightPromise = null
      })
  }

  return inFlightPromise
}

/**
 * CHỨC NĂNG: Tách thành phần năm/tháng/ngày theo giờ local từ chuỗi ISO hoặc `YYYY-MM-DD` / `DD/MM/YYYY`.
 * INPUT: value (string|Date|null), formatHint (string). OUTPUT: { year, month, day, hours, minutes }|null.
 */
function parseDateParts(value, formatHint = currentDateFormat.value) {
  if (!value)
    return null

  if (value instanceof Date) {
    if (Number.isNaN(value.getTime()))
      return null

    return {
      year: value.getFullYear(),
      month: value.getMonth() + 1,
      day: value.getDate(),
      hours: value.getHours(),
      minutes: value.getMinutes(),
    }
  }

  const raw = String(value).trim()
  if (!raw)
    return null

  // Chuỗi dạng YYYY-MM-DD (không có timezone -> đọc trực tiếp tránh lệch múi giờ UTC)
  const isoDateOnly = raw.match(/^(\d{4})-(\d{2})-(\d{2})$/)
  if (isoDateOnly) {
    return {
      year: Number(isoDateOnly[1]),
      month: Number(isoDateOnly[2]),
      day: Number(isoDateOnly[3]),
      hours: 0,
      minutes: 0,
    }
  }

  // Chuỗi dạng có dấu gạch chéo DD/MM/YYYY hoặc MM/DD/YYYY
  const slashMatch = raw.match(/^(\d{2})\/(\d{2})\/(\d{4})$/)
  if (slashMatch) {
    const first = Number(slashMatch[1])
    const second = Number(slashMatch[2])
    const year = Number(slashMatch[3])
    const isMonthFirst = formatHint === 'MM/DD/YYYY'

    return {
      year,
      month: isMonthFirst ? first : second,
      day: isMonthFirst ? second : first,
      hours: 0,
      minutes: 0,
    }
  }

  const parsed = new Date(raw)
  if (Number.isNaN(parsed.getTime()))
    return null

  return {
    year: parsed.getFullYear(),
    month: parsed.getMonth() + 1,
    day: parsed.getDate(),
    hours: parsed.getHours(),
    minutes: parsed.getMinutes(),
  }
}

/**
 * CHỨC NĂNG: Composable cung cấp định dạng ngày & hàm format/parse theo `site.date_format`.
 * INPUT: không. OUTPUT: Object { dateFormat, flatpickrDateFormat, ensureSiteDateFormat, formatDate, formatDateTime, toIsoDate }.
 */
export function useSiteDateFormat() {
  const flatpickrDateFormat = computed(() => FLATPICKR_MAP[currentDateFormat.value] || 'd/m/Y')

  function formatDate(value, emptyFallback = 'Chưa có') {
    if (!value)
      return emptyFallback

    const parts = parseDateParts(value)
    if (!parts)
      return emptyFallback === '' ? '' : '—'

    const dd = String(parts.day).padStart(2, '0')
    const mm = String(parts.month).padStart(2, '0')
    const yyyy = String(parts.year)

    if (currentDateFormat.value === 'YYYY-MM-DD')
      return `${yyyy}-${mm}-${dd}`

    if (currentDateFormat.value === 'MM/DD/YYYY')
      return `${mm}/${dd}/${yyyy}`

    return `${dd}/${mm}/${yyyy}`
  }

  function formatDateTime(value, emptyFallback = 'Chưa có') {
    const datePart = formatDate(value, emptyFallback)
    if (!value || datePart === emptyFallback || datePart === '—')
      return datePart

    const parts = parseDateParts(value)
    if (!parts)
      return datePart

    const hh = String(parts.hours).padStart(2, '0')
    const min = String(parts.minutes).padStart(2, '0')

    return `${datePart} ${hh}:${min}`
  }

  function toIsoDate(value) {
    if (!value)
      return null

    const parts = parseDateParts(value)
    if (!parts)
      return null

    const yyyy = String(parts.year)
    const mm = String(parts.month).padStart(2, '0')
    const dd = String(parts.day).padStart(2, '0')

    return `${yyyy}-${mm}-${dd}`
  }

  return {
    dateFormat: computed(() => currentDateFormat.value),
    flatpickrDateFormat,
    ensureSiteDateFormat,
    formatDate,
    formatDateTime,
    toIsoDate,
  }
}
