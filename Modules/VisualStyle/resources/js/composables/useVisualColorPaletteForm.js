/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý bản nháp, nguồn xem trước và lưu bảng màu trong một lần mở dialog.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - useVisualColorPaletteForm(): theo dõi dialog, chất liệu và kiểu phối, bỏ qua phản hồi cũ.
 * - changeSource(), selectImage(), preview(): chuyển nguồn, tải một ảnh và đọc màu.
 * - save(): gửi màu đã chọn qua store và báo kết quả cho workspace.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): props và emit → trạng thái biểu mẫu cùng các thao tác.
 * =====================================================================
 */
/* eslint-disable camelcase -- tên trường theo API */
import { computed, reactive, shallowRef, watch } from 'vue'
import { mediaApi } from '@modules/Media/resources/js/services/mediaApi'
import { firstErrorMessage } from '@/utils/api'
import { visualIngredientApi } from '../services/visualIngredientApi'
import { useVisualIngredientStore } from '../stores/visualIngredient'
import { ingredientPaletteColors, visualPalettePayload } from '../utils/visualColorPalette'
import { useVisualPaletteHarmony } from './useVisualPaletteHarmony'

/**
 * CHỨC NĂNG: Khởi tạo biểu mẫu theo nguồn và vòng đời dialog.
 * INPUT: Props và hàm emit. OUTPUT: Bản nháp, trạng thái và các hàm xử lý.
 * SIDE EFFECT: Đo màu khi mở từ chất liệu hoặc khi ảnh cần đo lại.
 */
export function useVisualColorPaletteForm(props, emit) {
  const store = useVisualIngredientStore()
  const editing = computed(() => props.ingredient?.ingredient_category === 'color_palette')
  const draft = reactive({ colors: [], title: '', mood: null, text: '', mode: 'text' })
  const harmony = useVisualPaletteHarmony(draft, visualIngredientApi.paletteHarmonies)
  const error = shallowRef('')
  const measuring = shallowRef(false)
  const saving = shallowRef(false)
  const busy = computed(() => measuring.value || saving.value)
  const file = shallowRef(null)
  let assetId = null
  let session = 0

  /** CHỨC NĂNG: Chọn lại nguồn. INPUT: Chế độ nhập. OUTPUT: Xóa màu và ảnh cũ, giữ tên và cảm xúc. */
  function changeSource(mode) {
    if (busy.value)
      return

    draft.mode = mode
    harmony.reset()
    file.value = null
    assetId = null
    error.value = ''
  }

  /** CHỨC NĂNG: Kiểm tra ảnh chọn hoặc thả. INPUT: FileList. OUTPUT: Đo một ảnh hoặc hiện lỗi. */
  function selectImage(files) {
    if (busy.value || !files?.length)
      return

    changeSource('image')
    if (files.length !== 1 || !files[0].type.startsWith('image/')) {
      error.value = 'Hãy chọn đúng một tệp ảnh.'

      return
    }

    file.value = files[0]
    preview()
  }

  /**
   * CHỨC NĂNG: Đọc đúng một nguồn, dùng lại ảnh đã tải nếu lần đo trước lỗi.
   * INPUT: Chất liệu, tệp hoặc văn bản hiện tại. OUTPUT: Màu và tên đề xuất của đúng lần mở.
   * SIDE EFFECT: Tải ảnh lên Media nếu cần rồi gọi API xem trước.
   * EXCEPTION: Giữ nguồn để thử lại, bỏ qua cả lỗi và kết quả của lần mở cũ.
   */
  async function preview() {
    if (busy.value || !props.modelValue)
      return

    const current = session
    const item = props.ingredient

    measuring.value = true
    error.value = ''
    try {
      if (file.value && !assetId) {
        const asset = await mediaApi.upload(file.value, { folder: 'visual-ingredients', visibility: 'public' })
        if (current !== session)
          return
        if (!asset?.id)
          throw new Error('Không nhận được mã ảnh. Hãy thử tải lại.')

        assetId = asset.id
      }

      const source = item
        ? { source_reference_id: item.id }
        : assetId ? { media_asset_id: assetId } : { text: draft.text.trim() }

      const result = await visualIngredientApi.previewPalette(source)
      if (current !== session)
        return

      harmony.reset(result.colors)
      if (!editing.value && result.suggested_title)
        draft.title = result.suggested_title
    }
    catch (e) {
      if (current === session)
        error.value = firstErrorMessage(e)
    }
    finally {
      if (current === session)
        measuring.value = false
    }
  }

  watch([() => props.modelValue, () => props.ingredient], ([open, item], _, onCleanup) => {
    onCleanup(() => {
      session++
      harmony.cancel()
    })
    if (!open)
      return

    measuring.value = false
    saving.value = false
    changeSource('text')
    draft.text = ''
    draft.title = editing.value ? item.title ?? '' : ''
    draft.mood = editing.value ? item.latest_analysis?.ingredient_dna?.fields?.mood_group ?? null : null
    if (!item)
      return

    // Sau khi cắt, màu đã lưu và kiểu phối còn thuộc vùng cũ nên phải đo lại từ đầu.
    if (editing.value && !(item.needs_reanalysis && item.media_asset_id))
      harmony.reset(ingredientPaletteColors(item), item.latest_analysis)

    if (!draft.colors.length)
      preview()
  }, { immediate: true })

  /**
   * CHỨC NĂNG: Lưu màu hiện tại và kiểu phối kèm bảng gốc, chỉ đính kèm nguồn ảnh khi tạo.
   * INPUT: Tên, cảm xúc và màu đã chỉnh. OUTPUT: Phát saved và đóng khi thành công.
   * SIDE EFFECT: Store lưu và tải lại kho. EXCEPTION: Hiện lỗi, giữ nguyên bản nháp.
   */
  async function save() {
    if (!props.modelValue || busy.value || harmony.state.changing || !draft.colors.length)
      return

    const current = session
    const item = props.ingredient

    const payload = {
      title: draft.title?.trim() || null,
      ...visualPalettePayload(draft.colors, harmony.state.key, harmony.state.source),
    }

    // Nếu thiếu DNA sau khi cắt, bỏ khóa để backend giữ cảm xúc của lần trước.
    if (!editing.value || draft.mood !== (item.latest_analysis?.ingredient_dna?.fields?.mood_group ?? null))
      payload.mood_group = draft.mood ?? null

    if (!editing.value && item)
      payload.source_reference_id = item.id
    else if (!editing.value && assetId)
      payload.media_asset_id = assetId

    saving.value = true
    error.value = ''
    try {
      const result = editing.value
        ? await store.updatePalette(item.id, payload)
        : await store.createPalette(payload)

      if (current === session) {
        emit('saved', result)
        emit('update:modelValue', false)
      }
    }
    catch (e) {
      if (current === session)
        error.value = firstErrorMessage(e)
    }
    finally {
      if (current === session)
        saving.value = false
    }
  }

  return { draft, harmony, editing, busy, saving, measuring, file, error, changeSource, selectImage, preview, save }
}
