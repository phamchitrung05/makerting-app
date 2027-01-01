/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable điều phối toàn bộ state & gọi API cho Tab
 * Playground Tìm Style 3 kiểu & Phối DNA 3 lớp (0 tốn tiền tạo ảnh).
 * =====================================================================
 *
 * CÁC HÀM/COMPUTED TRONG FILE:
 * - setDesignatedIngredient() / clearDesignatedIngredient(): chọn hoặc gỡ từng nguồn kể cả bảng màu.
 * - handleMediaPicked(): tạo VisualReference `case_only` từ ảnh chọn trong MediaPicker.
 * - clearReference(): gỡ ảnh tham khảo hiện tại khỏi truy vấn.
 * - runMatch(): gọi `POST /styles/match` lấy Top 3 Style / `no_match` / `needs_clarification`.
 * - runResolveMix(styleId): gọi `POST /styles/mix/resolve` chốt bản phối 3 lớp & nạp lịch sử case.
 * - loadCaseHistory(): gọi `GET /styles/mixes/{caseId}` tải các phiên bản bản phối của case.
 * - lockCurrentMix(): khóa cố định bản phối hiện tại để sửa nhỏ giữ nguyên Style & bố cục.
 * - loadChutSample() / resetPlayground(): nạp nhanh ca mẫu CHÚT hoặc làm mới trắng.
 * - colorIntent: đọc và xác nhận màu trước khi tìm hoặc phối, xóa khi đổi ca.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Bộ chọn ảnh → trạng thái, kết quả và thao tác Playground.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { visualStyleV2Api } from '../services/visualStyleV2Api'
import { useVisualColorIntent } from './useVisualColorIntent'

function defaultCaseId() {
  return `pg-${new Date().toISOString().slice(0, 10).replace(/-/g, '')}-${Math.floor(100 + Math.random() * 900)}`
}

export function useVisualStylePlayground({ mediaPickerRef } = {}) {
  const snackbar = useSnackbar()

  const caseId = shallowRef(defaultCaseId())
  const queryText = shallowRef('')
  const colorIntent = useVisualColorIntent(queryText, visualStyleV2Api.readColorIntent)
  const designType = shallowRef('print_label')
  const widthMm = shallowRef(40)
  const heightMm = shallowRef(70)
  const bleedMm = shallowRef(2)
  const maxColors = shallowRef(null)
  const brandName = shallowRef('')
  const productName = shallowRef('')
  const phone = shallowRef('')

  const queryReferenceId = shallowRef(null)
  const queryReferencePreview = shallowRef('')
  const referenceBusy = shallowRef(false)

  // 5 khe Phối thêm chất liệu lẻ (`dna_sources`) từ Kho Chất liệu & Pinterest (0đ)
  const designatedIngredients = ref({
    typography: null,
    composition: null,
    environment: null,
    decoration: null,
    color_mood: null,
  })

  const matching = shallowRef(false)
  const resolvingMix = shallowRef(false)
  const lockingMix = shallowRef(false)
  const loadingHistory = shallowRef(false)
  const submittingFeedback = shallowRef(false)

  const matchResult = ref(null)
  const mixResult = ref(null)
  const mixHistory = ref([])
  const selectedStyleId = shallowRef(null)
  const lastFeedback = ref(null)

  const hasQueryInput = computed(() => Boolean(queryText.value.trim() || queryReferenceId.value))

  function buildPrintProfile() {
    const profile = {}
    if (Number(widthMm.value) > 0 && Number(heightMm.value) > 0) {
      profile.width_mm = Number(widthMm.value)
      profile.height_mm = Number(heightMm.value)
    }
    if (Number(bleedMm.value) >= 0)
      profile.bleed_mm = Number(bleedMm.value)
    if (Number(maxColors.value) > 0)
      profile.max_colors = Number(maxColors.value)

    return profile
  }

  function buildBriefObject() {
    const brief = {}
    if (brandName.value.trim())
      brief.brand_name = brandName.value.trim()
    if (productName.value.trim())
      brief.product_name = productName.value.trim()
    if (phone.value.trim())
      brief.phone = phone.value.trim()

    return brief
  }

  function openMediaPicker() {
    mediaPickerRef?.value?.open?.()
  }

  async function handleMediaPicked(selected) {
    const asset = Array.isArray(selected) ? selected[0] : selected
    if (!asset?.id)
      return

    referenceBusy.value = true
    try {
      const res = await visualStyleV2Api.createReference({
        media_asset_id: Number(asset.id),
        source_type: 'customer',
        usage_scope: 'case_only',
        run_analysis: false,
        design_type: designType.value || 'print_label',
      })

      const refId = res?.reference?.id
      if (refId) {
        queryReferenceId.value = Number(refId)
        queryReferencePreview.value = asset.url || asset.thumb_url || ''
        snackbar.success(`Đã gắn ảnh tham khảo #${refId} (phạm vi case_only).`)
      }
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không tạo được ảnh tham khảo cho Playground.')
    } finally {
      referenceBusy.value = false
    }
  }

  function clearReference() {
    queryReferenceId.value = null
    queryReferencePreview.value = ''
  }

  /** INPUT: Nhóm và nguồn. OUTPUT: Cập nhật đúng khe, chỉ nhận bảng màu từ ngăn riêng. */
  function setDesignatedIngredient(section, reference) {
    if (!Object.hasOwn(designatedIngredients.value, section))
      return
    if (section === 'color_mood' && reference && reference.ingredient_category !== 'color_palette')
      return

    designatedIngredients.value = {
      ...designatedIngredients.value,
      [section]: reference || null,
    }
  }

  function clearDesignatedIngredient(section) {
    setDesignatedIngredient(section, null)
  }

  /** INPUT: Dữ liệu form. OUTPUT: Top Style sau khi chờ màu, bỏ lượt gửi đã đổi ca. */
  async function runMatch() {
    if (!hasQueryInput.value) {
      snackbar.warning('Hãy nhập tin nhắn brief hoặc chọn 1 ảnh tham khảo trước khi tìm Style.')

      return
    }

    matching.value = true
    try {
      const payload = await colorIntent.preparePayload({
        case_id: caseId.value.trim() || defaultCaseId(),
        query_text: queryText.value.trim() || null,
        query_reference_id: queryReferenceId.value || null,
        design_type: designType.value || null,
        print_profile: buildPrintProfile(),
        top_k: 3,
        persist: true,
      })

      if (!payload)
        return

      const res = await visualStyleV2Api.matchStyles(payload)

      matchResult.value = res
      selectedStyleId.value = res?.candidates?.[0]?.style_id ?? null

      if (res?.decision === 'needs_clarification')
        snackbar.warning('Phát hiện mâu thuẫn trong brief — cần hỏi làm rõ trước khi chọn Style.')
      else if (res?.decision === 'no_match')
        snackbar.info('Không có Style nào đạt ngưỡng khớp an toàn trong kho.')
      else
        snackbar.success(`Tìm thấy ${res?.candidates?.length || 0} Style phù hợp (0đ chi phí sinh ảnh).`)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Lỗi khi tìm kiếm Visual Style.')
    } finally {
      matching.value = false
    }
  }

  /** INPUT: Style tùy chọn. OUTPUT: Bản phối và lịch sử theo yêu cầu màu hiện tại. */
  async function runResolveMix(styleIdOverride = null) {
    const targetStyleId = styleIdOverride ?? selectedStyleId.value
    if (!caseId.value.trim())
      caseId.value = defaultCaseId()

    resolvingMix.value = true
    try {
      const dnaSources = {}
      if (queryReferenceId.value) {
        const kept = Array.isArray(matchResult.value?.parsed_brief?.kept_sections)
          && matchResult.value.parsed_brief.kept_sections.length
          ? matchResult.value.parsed_brief.kept_sections
          : ['typography', 'illustration']

        kept.forEach(sec => {
          dnaSources[sec] = `ref:${queryReferenceId.value}`
        })
      }

      Object.entries(designatedIngredients.value).forEach(([sec, refObj]) => {
        if (refObj?.id)
          dnaSources[sec] = `ref:${refObj.id}`
      })

      const payload = await colorIntent.preparePayload({
        case_id: caseId.value.trim(),
        style_id: targetStyleId || null,
        design_type: designType.value || null,
        brief_text: queryText.value.trim() || null,
        brief: buildBriefObject(),
        dna_sources: dnaSources,
        print_profile: buildPrintProfile(),
        persist: true,
      })

      if (!payload)
        return

      const res = await visualStyleV2Api.resolveMix(payload)

      mixResult.value = res
      if (targetStyleId)
        selectedStyleId.value = targetStyleId

      snackbar.success(`Đã chốt bản phối DNA v${res?.brief_version} (0đ chi phí sinh ảnh).`)
      await loadCaseHistory()
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không tổng hợp được bản phối DNA 3 lớp.')
    } finally {
      resolvingMix.value = false
    }
  }

  async function loadCaseHistory() {
    if (!caseId.value.trim())
      return

    loadingHistory.value = true
    try {
      const res = await visualStyleV2Api.listMixesByCase(caseId.value.trim())

      mixHistory.value = Array.isArray(res?.items) ? res.items : []
    } catch {
      mixHistory.value = []
    } finally {
      loadingHistory.value = false
    }
  }

  async function lockCurrentMix() {
    const mixId = mixResult.value?.mix_id
    if (!mixId)
      return

    lockingMix.value = true
    try {
      const res = await visualStyleV2Api.lockMix(mixId)
      if (mixResult.value) {
        mixResult.value = {
          ...mixResult.value,
          status: res?.status || 'locked',
          locked_by_user: true,
        }
      }
      snackbar.success(`Đã khóa cố định bản phối v${mixResult.value?.brief_version}.`)
      await loadCaseHistory()
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không khóa được bản phối.')
    } finally {
      lockingMix.value = false
    }
  }

  async function submitMatchFeedback({ matchId, feedbackReason, feedbackNote, selectedStyleId: chosenStyleId }) {
    if (!matchId || !feedbackReason)
      return

    submittingFeedback.value = true
    try {
      const res = await visualStyleV2Api.submitMatchFeedback(matchId, {
        feedback_reason: feedbackReason,
        feedback_note: feedbackNote || null,
        selected_style_id: chosenStyleId || null,
      })

      lastFeedback.value = res
      snackbar.success('Đã lưu phản hồi vận hành cho lượt tìm Style.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không lưu được phản hồi vận hành.')
    } finally {
      submittingFeedback.value = false
    }
  }

  /** INPUT: Không. OUTPUT: Xóa màu cũ và nạp ca mẫu CHÚT. */
  function loadChutSample() {
    colorIntent.reset()
    caseId.value = `chut-${Math.floor(100 + Math.random() * 900)}`
    designType.value = 'print_label'
    queryText.value = 'kiểu chữ viết tay và nét vẽ màu nước thủ công, đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4x7cm'
    widthMm.value = 40
    heightMm.value = 70
    bleedMm.value = 2
    maxColors.value = null
    brandName.value = 'CHÚT'
    productName.value = 'TRÀ SỮA HẠT XOÀI'
    phone.value = '0909 888 777'
    matchResult.value = null
    mixResult.value = null
    mixHistory.value = []
  }

  /** INPUT: Không. OUTPUT: Hủy đọc màu và làm mới form. */
  function resetPlayground() {
    colorIntent.reset()
    caseId.value = defaultCaseId()
    queryText.value = ''
    brandName.value = ''
    productName.value = ''
    phone.value = ''
    maxColors.value = null
    clearReference()
    Object.keys(designatedIngredients.value).forEach(clearDesignatedIngredient)
    matchResult.value = null
    mixResult.value = null
    mixHistory.value = []
    selectedStyleId.value = null
  }

  return {
    caseId,
    queryText,
    colorIntent,
    designType,
    widthMm,
    heightMm,
    bleedMm,
    maxColors,
    brandName,
    productName,
    phone,
    queryReferenceId,
    queryReferencePreview,
    referenceBusy,
    designatedIngredients,
    matching,
    resolvingMix,
    lockingMix,
    loadingHistory,
    submittingFeedback,
    matchResult,
    mixResult,
    mixHistory,
    selectedStyleId,
    lastFeedback,
    hasQueryInput,
    openMediaPicker,
    handleMediaPicked,
    clearReference,
    setDesignatedIngredient,
    clearDesignatedIngredient,
    runMatch,
    runResolveMix,
    loadCaseHistory,
    lockCurrentMix,
    submitMatchFeedback,
    loadChutSample,
    resetPlayground,
  }
}
