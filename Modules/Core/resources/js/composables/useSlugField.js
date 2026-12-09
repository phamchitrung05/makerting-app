/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable dùng chung toàn hệ thống quản lý trạng thái,
 * gọi API gợi ý/kiểm tra trùng và chuẩn hóa Slug cho `SlugField.vue`.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt trong `Modules/Core/resources/js/composables/` cạnh `SlugField.vue`
 *   và `slugApi.js` để mọi module (VisualStyle, WritingStyle, Taxonomy, ...)
 *   tái sử dụng thay vì viết lặp lại state và logic gọi `slugApi.suggest`.
 *
 * CÁC HÀM/COMPUTED TRONG FILE:
 * - Computed: slugPrefix.
 * - Functions: suggestSlug, onSlugInput, onSourceBlur, onSlugBlur,
 *   syncInitialSlug, resetSlugState, ensureValidSlug.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `{ sluggableType, sluggableId, slug, source, locale, prefix }`.
 * - OUTPUT: state (`slugTouched`, `slugSuggesting`, `slugAvailable`,
 *   `slugTakenBy`, `slugPrefix`) và các action xử lý slug.
 * =====================================================================
 */

/* eslint-disable camelcase */
import { computed, isRef, ref, toValue } from 'vue'
import { slugApi } from '../services/slugApi'
import { isValidSlugFormat, resolveSlugPrefix, slugifyFallback } from '../utils/slugHelper'

export function useSlugField({
  sluggableType,
  sluggableId = null,
  slug,
  source,
  locale = 'vi',
  prefix = undefined,
} = {}) {
  const slugTouched = ref(false)
  const slugSuggesting = ref(false)
  const slugAvailable = ref(null)
  const slugTakenBy = ref(null)

  let slugRequestSeq = 0
  let lastAutoSlugSource = ''

  const slugPrefix = computed(() => resolveSlugPrefix(toValue(sluggableType), toValue(prefix)))

  /**
   * CHỨC NĂNG: Đọc chuỗi slug hiện tại từ ref hoặc accessor `{ get, set }`.
   */
  function getSlugValue() {
    if (isRef(slug))
      return String(slug.value || '')
    if (slug && typeof slug.get === 'function')
      return String(slug.get() || '')

    return ''
  }

  /**
   * CHỨC NĂNG: Ghi chuỗi slug mới vào ref hoặc accessor `{ get, set }`.
   */
  function setSlugValue(nextValue) {
    const clean = String(nextValue ?? '')
    if (isRef(slug))
      slug.value = clean
    else if (slug && typeof slug.set === 'function')
      slug.set(clean)
  }

  /**
   * CHỨC NĂNG: Đọc chuỗi nguồn (tên/tiêu đề) dùng để tự động gợi ý slug.
   */
  function getSourceValue() {
    return String(toValue(source) || '')
  }

  /**
   * CHỨC NĂNG: Gọi Core `slugApi.suggest` (kèm chống race-condition và fallback offline).
   * INPUT: rawSource (string), opts ({ applySlug?: boolean }).
   * OUTPUT: Promise<string> — chuỗi slug hiện tại sau khi xử lý.
   */
  async function suggestSlug(rawSource, { applySlug = true } = {}) {
    const src = String(rawSource || '').trim()
    if (!src)
      return getSlugValue().trim()

    const seq = ++slugRequestSeq
    const resolvedId = toValue(sluggableId)

    slugSuggesting.value = true
    try {
      const res = await slugApi.suggest({
        source: src,
        sluggable_type: toValue(sluggableType),
        sluggable_id: resolvedId ? Number(resolvedId) : null,
        locale: toValue(locale) || 'vi',
      })

      if (seq !== slugRequestSeq || !res)
        return getSlugValue().trim()

      if (applySlug && res.slug) {
        setSlugValue(res.slug)
        if (!slugTouched.value)
          lastAutoSlugSource = src
      }
      slugAvailable.value = res.available ?? null
      slugTakenBy.value = res.taken_by ?? null
    } catch {
      if (seq !== slugRequestSeq)
        return getSlugValue().trim()

      if (applySlug) {
        setSlugValue(slugifyFallback(src))
        if (!slugTouched.value)
          lastAutoSlugSource = src
      }
      slugAvailable.value = null
      slugTakenBy.value = null
    } finally {
      if (seq === slugRequestSeq)
        slugSuggesting.value = false
    }

    return getSlugValue().trim()
  }

  /**
   * CHỨC NĂNG: Đánh dấu người dùng tự sửa ô Slug để blur Tên/Tiêu đề không ghi đè.
   * INPUT: value (string). OUTPUT: void.
   */
  function onSlugInput(value) {
    slugTouched.value = String(value || '').trim().length > 0
    slugAvailable.value = null
    slugTakenBy.value = null
  }

  /**
   * CHỨC NĂNG: Gợi ý slug tự động khi rời ô Tên/Tiêu đề (không ghi đè nếu đã khóa tay).
   * INPUT: không. OUTPUT: void.
   */
  function onSourceBlur() {
    const src = getSourceValue().trim()
    if (!src)
      return

    suggestSlug(src, { applySlug: !slugTouched.value })
  }

  /**
   * CHỨC NĂNG: Chuẩn hóa và kiểm tra trùng khi người dùng rời ô Slug.
   * INPUT: không. OUTPUT: void.
   */
  function onSlugBlur() {
    const target = getSlugValue().trim() || getSourceValue().trim()
    if (!target)
      return

    suggestSlug(target, { applySlug: true })
  }

  /**
   * CHỨC NĂNG: Đồng bộ trạng thái slug ban đầu sau khi nạp bản ghi ở màn Edit.
   * INPUT: { slugValue?: string, sourceValue?: string }. OUTPUT: void.
   */
  function syncInitialSlug({ slugValue, sourceValue } = {}) {
    const currentSlug = slugValue !== undefined ? String(slugValue || '') : getSlugValue()
    const currentSource = sourceValue !== undefined ? String(sourceValue || '') : getSourceValue()

    slugRequestSeq += 1
    slugTouched.value = currentSlug.trim().length > 0
    lastAutoSlugSource = currentSource.trim()
    slugSuggesting.value = false
    slugAvailable.value = null
    slugTakenBy.value = null
  }

  /**
   * CHỨC NĂNG: Đưa toàn bộ trạng thái gợi ý slug về mặc định.
   * INPUT: không. OUTPUT: void.
   */
  function resetSlugState() {
    slugRequestSeq += 1
    slugTouched.value = false
    lastAutoSlugSource = ''
    slugSuggesting.value = false
    slugAvailable.value = null
    slugTakenBy.value = null
  }

  /**
   * CHỨC NĂNG: Đảm bảo slug đã được đồng bộ và đúng định dạng chuẩn trước khi gửi API lưu.
   * INPUT: sourceOverride (string|undefined).
   * OUTPUT: Promise<string> — chuỗi slug cuối cùng đã chuẩn hóa.
   */
  async function ensureValidSlug(sourceOverride) {
    const trimmedSource = String(sourceOverride ?? getSourceValue()).trim()
    const currentSlug = getSlugValue().trim()

    if (!slugTouched.value && currentSlug && lastAutoSlugSource && trimmedSource && trimmedSource !== lastAutoSlugSource)
      await suggestSlug(trimmedSource, { applySlug: true })

    let finalSlug = getSlugValue().trim()
    if (finalSlug && !isValidSlugFormat(finalSlug)) {
      await suggestSlug(finalSlug, { applySlug: true })
      finalSlug = getSlugValue().trim()
      if (finalSlug && !isValidSlugFormat(finalSlug)) {
        finalSlug = slugifyFallback(finalSlug)
        setSlugValue(finalSlug)
      }
    }

    return finalSlug
  }

  return {
    slugTouched,
    slugSuggesting,
    slugAvailable,
    slugTakenBy,
    slugPrefix,
    suggestSlug,
    onSlugInput,
    onSourceBlur,
    onSlugBlur,
    syncInitialSlug,
    resetSlugState,
    ensureValidSlug,
  }
}
