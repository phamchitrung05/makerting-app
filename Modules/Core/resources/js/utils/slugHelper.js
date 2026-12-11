/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập hợp hằng số và hàm thuần chuẩn hóa Slug & Prefix
 * dùng chung toàn hệ thống (module Core).
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt trong `Modules/Core/resources/js/utils/` vì toàn bộ hàm thuần,
 *   không phụ thuộc Vue reactivity.
 * - Quy chuẩn định dạng hiển thị prefix thống nhất: `/<segment>/`
 *   (ví dụ `/visual-style/`, `/writing-style/`, `/ai-agent/`).
 *
 * CÁC HÀM & HẰNG SỐ EXPORT TRONG FILE:
 * - CORE_SLUG_REGEX           : Biểu thức kiểm tra định dạng slug chuẩn kebab-case.
 * - CORE_SLUG_PREFIX_MAP      : Bản đồ ánh xạ `sluggable_type` -> prefix URL chuẩn.
 * - normalizeSlugPrefix()     : Chuẩn hóa chuỗi prefix bất kỳ về `/<segment>/`.
 * - resolveSlugPrefix()       : Tự suy ra prefix chuẩn từ `sluggableType` hoặc customPrefix.
 * - isValidSlugFormat()       : Kiểm tra chuỗi có đúng định dạng slug hợp lệ không.
 * - slugifyFallback()         : Chuyển chuỗi tiếng Việt có dấu thành slug ASCII (fallback).
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : `sluggableType` (string), `prefix` (string|null|undefined), chuỗi tiêu đề/slug.
 * - OUTPUT: Chuỗi prefix/slug chuẩn hóa hoặc boolean hợp lệ.
 * =====================================================================
 */

/* eslint-disable camelcase */
export const CORE_SLUG_REGEX = /^[a-z0-9]+(?:-[a-z0-9]+)*$/

export const CORE_SLUG_PREFIX_MAP = {
  visual_style: '/visual-style/',
  writing_profile: '/writing-style/',
  ai_agent: '/ai-agent/',
  product: '/product/',
  category: '/category/',
  tag: '/tag/',
}

/**
 * CHỨC NĂNG: Chuẩn hóa chuỗi prefix hiển thị cho ô slug về dạng thống nhất `/<segment>/`.
 * INPUT: prefix (string|null|undefined).
 * OUTPUT: string — chuỗi `/<segment>/` hoặc `''` nếu trống.
 */
export function normalizeSlugPrefix(prefix) {
  const cleaned = String(prefix ?? '')
    .trim()
    .replace(/^\/+|\/+$/g, '')
    .replace(/_/g, '-')

  return cleaned ? `/${cleaned}/` : ''
}

/**
 * CHỨC NĂNG: Suy ra prefix chuẩn cho `SlugField` từ `sluggableType` hoặc `customPrefix`.
 * - Nếu truyền `customPrefix === ''` (chuỗi rỗng): cố ý ẩn prefix -> trả `''`.
 * - Nếu truyền `customPrefix` khác rỗng: chuẩn hóa qua `normalizeSlugPrefix`.
 * - Nếu không truyền `customPrefix`: tra `CORE_SLUG_PREFIX_MAP`, nếu chưa khai báo
 *   thì tự chuẩn hóa từ `sluggableType` (vd `landing_page` -> `/landing-page/`).
 * INPUT: sluggableType (string), customPrefix (string|null|undefined).
 * OUTPUT: string.
 */
export function resolveSlugPrefix(sluggableType = '', customPrefix = undefined) {
  if (customPrefix === '')
    return ''

  if (customPrefix !== undefined && customPrefix !== null)
    return normalizeSlugPrefix(customPrefix)

  const key = String(sluggableType || '').trim()
  if (!key)
    return ''

  if (Object.prototype.hasOwnProperty.call(CORE_SLUG_PREFIX_MAP, key))
    return CORE_SLUG_PREFIX_MAP[key]

  return normalizeSlugPrefix(key)
}

/**
 * CHỨC NĂNG: Kiểm tra định dạng slug có hợp lệ theo `CORE_SLUG_REGEX` hay không.
 * INPUT: value (string).
 * OUTPUT: boolean.
 */
export function isValidSlugFormat(value) {
  return CORE_SLUG_REGEX.test(String(value || '').trim())
}

/**
 * CHỨC NĂNG: Sinh slug ASCII dự phòng phía client khi offline hoặc API `slug-suggest` lỗi.
 * INPUT: text (string).
 * OUTPUT: string.
 */
export function slugifyFallback(text) {
  return String(text || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036F]/g, '')
    .replace(/đ/gi, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 120)
}
