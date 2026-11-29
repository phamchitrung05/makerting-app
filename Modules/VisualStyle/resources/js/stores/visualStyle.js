/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state & thao tác API VisualStyle.
 * =====================================================================
 *
 * Quản lý:
 * - Cache cấu hình `options` (5 nhóm DNA, enum, tỷ lệ khung hình, shot_presets)
 *   kèm in-flight dedupe tránh gọi trùng khi nhiều component mount cùng lúc.
 * - Danh sách hồ sơ `items`, trạng thái `loading`, `saving`, và danh sách
 *   `analyzingIds` theo dõi các style đang chạy giải mã AI Vision.
 * - Các action gọi `visualStyleApi` và đồng bộ state cục bộ (in-place mutation).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : tham số từ các view/component của module VisualStyle.
 * - OUTPUT: reactive state + Promise kết quả từ API.
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { ref } from 'vue'
import { visualStyleApi } from '../services/visualStyleApi'

export const useVisualStyleStore = defineStore('visualStyle', () => {
  const options = ref(null)
  const optionsLoaded = ref(false)
  const optionsLoading = ref(false)
  const items = ref([])
  const total = ref(0)

  const statusCounts = ref({
    all: 0,
    active: 0,
    analyzed: 0,
    draft: 0,
    analyzing: 0,
    failed: 0,
    pending: 0,
    archived: 0,
  })

  const loading = ref(false)
  const saving = ref(false)
  const analyzingIds = ref([])

  let optionsInFlight = null
  let listRequestSeq = 0

  /*
   * CHỨC NĂNG: Đánh dấu hoặc bỏ đánh dấu 1 style_id đang trong trạng thái giải mã.
   * INPUT: id (number|string), active (boolean).
   * OUTPUT: void.
   */
  function setAnalyzing(id, active) {
    const numId = Number(id)
    if (!numId)
      return

    if (active) {
      if (!analyzingIds.value.includes(numId))
        analyzingIds.value = [...analyzingIds.value, numId]
    } else {
      analyzingIds.value = analyzingIds.value.filter(item => item !== numId)
    }
  }

  /*
   * CHỨC NĂNG: Nạp và cache cấu hình DNA + shot presets từ GET /styles/options.
   * INPUT: force (boolean — true để bỏ qua cache và gọi lại).
   * OUTPUT: Promise<Object> dữ liệu options.
   */
  async function fetchOptions(force = false) {
    if (optionsLoaded.value && !force && options.value)
      return options.value

    if (optionsInFlight && !force)
      return optionsInFlight

    optionsLoading.value = true
    optionsInFlight = visualStyleApi.options()
      .then(data => {
        options.value = data
        optionsLoaded.value = true

        return data
      })
      .finally(() => {
        optionsLoading.value = false
        optionsInFlight = null
      })

    return optionsInFlight
  }

  /*
   * CHỨC NĂNG: Lấy danh sách Visual Style có phân trang, bộ lọc và thống kê KPI.
   * INPUT: params (Object), opts ({ signal? }).
   * OUTPUT: Promise<{ items, itemsLength, status_counts }>.
   */
  async function fetchStyles(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await visualStyleApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)
      if (data?.status_counts && typeof data.status_counts === 'object') {
        statusCounts.value = {
          all: Number(data.status_counts.all ?? 0),
          active: Number(data.status_counts.active ?? 0),
          analyzed: Number(data.status_counts.analyzed ?? 0),
          draft: Number(data.status_counts.draft ?? 0),
          analyzing: Number(data.status_counts.analyzing ?? 0),
          failed: Number(data.status_counts.failed ?? 0),
          pending: Number(data.status_counts.pending ?? 0),
          archived: Number(data.status_counts.archived ?? 0),
        }
      }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  /*
   * CHỨC NĂNG: Đẩy yêu cầu giải mã DNA từ ảnh tham chiếu lên queue (202).
   * INPUT: payload ({ reference_media_id, style_id?, name?, slug?, description? }).
   * OUTPUT: Promise<{ style_id, task_run_id, status, style }>.
   */
  async function analyzeImage(payload) {
    const data = await visualStyleApi.analyze(payload)
    if (data?.style_id)
      setAnalyzing(data.style_id, true)

    return data
  }

  /*
   * CHỨC NĂNG: Đọc trạng thái và kết quả DNA của 1 phiên giải mã theo task_run_id.
   * INPUT: taskRunId (string UUID), opts ({ signal? }).
   * OUTPUT: Promise<Object> { task_run_id, status, dna_json, analysis_meta_json, error_message }.
   */
  async function fetchAnalysisStatus(taskRunId, opts = {}) {
    return visualStyleApi.analysisStatus(taskRunId, opts)
  }

  /*
   * CHỨC NĂNG: Đọc chi tiết 1 Visual Style (dùng cho trang Edit).
   * INPUT: id (number|string), opts ({ signal? }).
   * OUTPUT: Promise<Object> chi tiết hồ sơ Visual Style.
   */
  async function fetchStyle(id, opts = {}) {
    const data = await visualStyleApi.show(id, opts)
    if (data && data.status !== 'analyzing')
      setAnalyzing(data.id ?? id, false)

    return data
  }

  /*
   * CHỨC NĂNG: Tạo mới hồ sơ Visual Style và đồng bộ cache danh sách.
   * INPUT: payload (Object chuẩn StoreVisualStyleRequest).
   * OUTPUT: Promise<Object> hồ sơ vừa tạo.
   */
  async function createStyle(payload) {
    saving.value = true
    try {
      const created = await visualStyleApi.create(payload)
      if (created?.id) {
        items.value = [created, ...items.value.filter(i => i.id !== created.id)]
        total.value += 1
      }

      return created
    } finally {
      saving.value = false
    }
  }

  /*
   * CHỨC NĂNG: Cập nhật hồ sơ Visual Style (chốt lưu sau giải mã hoặc sửa).
   * INPUT: id (number|string), payload (Object chuẩn UpdateVisualStyleRequest).
   * OUTPUT: Promise<Object> hồ sơ sau cập nhật.
   */
  async function updateStyle(id, payload) {
    saving.value = true
    try {
      const updated = await visualStyleApi.update(id, payload)
      if (updated?.id) {
        const idx = items.value.findIndex(i => i.id === updated.id)
        if (idx !== -1)
          items.value.splice(idx, 1, updated)
      }

      return updated
    } finally {
      saving.value = false
    }
  }

  /*
   * CHỨC NĂNG: Xóa hồ sơ Visual Style và cập nhật lại cache danh sách cục bộ.
   * INPUT: id (number|string).
   * OUTPUT: Promise<void>.
   */
  async function deleteStyle(id) {
    await visualStyleApi.remove(id)

    const numId = Number(id)

    items.value = items.value.filter(i => i.id !== numId)
    total.value = Math.max(0, total.value - 1)
    setAnalyzing(numId, false)
  }

  /*
   * CHỨC NĂNG: Biên dịch trước Prompt 7 lớp cho Phòng thử DNA.
   * INPUT: id (number|string), payload ({ subject, shot_id?, aspect_ratio?, instructions?, purpose? }).
   * OUTPUT: Promise<{ prompt, negative_prompt, aspect_ratio, layers, has_reference_image }>.
   */
  async function previewPrompt(id, payload) {
    return visualStyleApi.previewPrompt(id, payload)
  }

  /*
   * CHỨC NĂNG: Đẩy yêu cầu sinh ảnh thử từ DNA lên queue ai-media (202).
   * INPUT: id (number|string), payload ({ subject, shot_id?, aspect_ratio?, instructions?, purpose? }).
   * OUTPUT: Promise<{ task_run_id, visual_style_id, status }>.
   */
  async function generateImage(id, payload) {
    return visualStyleApi.generateImage(id, payload)
  }

  /*
   * CHỨC NĂNG: Đọc trạng thái và kết quả ảnh đã sinh theo task_run_id.
   * INPUT: taskRunId (string UUID), opts ({ signal? }).
   * OUTPUT: Promise<Object>.
   */
  async function fetchGenerationStatus(taskRunId, opts = {}) {
    return visualStyleApi.generationStatus(taskRunId, opts)
  }

  return {
    options,
    optionsLoaded,
    optionsLoading,
    items,
    total,
    statusCounts,
    loading,
    saving,
    analyzingIds,
    setAnalyzing,
    fetchOptions,
    fetchStyles,
    analyzeImage,
    fetchAnalysisStatus,
    fetchStyle,
    createStyle,
    updateStyle,
    deleteStyle,
    previewPrompt,
    generateImage,
    fetchGenerationStatus,
  }
})
