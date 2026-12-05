/* eslint-disable camelcase */
/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state & thao tác API WritingStyle.
 * =====================================================================
 *
 * Quản lý:
 * - Cache cấu hình `options` (`dna_blueprint`, `content_types`, `statuses`,
 *   `sample_limits`, `text_models`) kèm in-flight dedupe.
 * - Danh sách hồ sơ `items`, `total`, `statusCounts`, trạng thái `loading`,
 *   `saving` và danh sách `analyzingIds`.
 * - Đóng gói toàn bộ action gọi `writingStyleApi` đồng bộ cache cục bộ.
 *
 * INPUT/OUTPUT CỦA STORE (tổng thể):
 * - INPUT : tham số từ các view/component của module WritingStyle.
 * - OUTPUT: reactive state + Promise dữ liệu từ Backend.
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { ref } from 'vue'
import { writingStyleApi } from '../services/writingStyleApi'

export const useWritingStyleStore = defineStore('writingStyle', () => {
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
   * CHỨC NĂNG: Đánh dấu hoặc gỡ 1 writing_profile_id đang chạy giải mã DNA.
   * INPUT: id (number|string), active (boolean). OUTPUT: void.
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
   * CHỨC NĂNG: Nạp và cache cấu hình Blueprint 7 DNA + enums từ GET /options.
   * INPUT: force (boolean). OUTPUT: Promise<Object>.
   */
  async function fetchOptions(force = false) {
    if (optionsLoaded.value && !force && options.value)
      return options.value

    if (optionsInFlight && !force)
      return optionsInFlight

    optionsLoading.value = true
    optionsInFlight = writingStyleApi.options()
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
   * CHỨC NĂNG: Nạp danh sách hồ sơ phân trang + KPI (chống race-condition).
   * INPUT: params (Object), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  async function fetchProfiles(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await writingStyleApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      const list = Array.isArray(data?.items) ? data.items : []

      items.value = list
      total.value = Number(data?.itemsLength ?? list.length)

      if (data?.status_counts) {
        statusCounts.value = {
          ...statusCounts.value,
          ...data.status_counts,
        }
      }

      const activeAnalyzing = list
        .filter(item => item.status === 'analyzing')
        .map(item => Number(item.id))

      analyzingIds.value = activeAnalyzing

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  /*
   * CHỨC NĂNG: Đọc chi tiết 1 Writing Profile theo ID.
   * INPUT: id (number|string), opts ({ signal? }). OUTPUT: Promise<Object>.
   */
  async function fetchProfile(id, opts = {}) {
    const data = await writingStyleApi.show(id, opts)
    if (data && data.status !== 'analyzing')
      setAnalyzing(data.id ?? id, false)

    return data
  }

  /*
   * CHỨC NĂNG: Tạo mới hồ sơ Writing Profile và đồng bộ cache danh sách.
   * INPUT: payload (Object). OUTPUT: Promise<Object>.
   */
  async function createProfile(payload) {
    saving.value = true
    try {
      const created = await writingStyleApi.create(payload)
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
   * CHỨC NĂNG: Cập nhật hồ sơ Writing Profile và cập nhật item trong store.
   * INPUT: id (number|string), payload (Object). OUTPUT: Promise<Object>.
   */
  async function updateProfile(id, payload) {
    saving.value = true
    try {
      const updated = await writingStyleApi.update(id, payload)
      if (updated?.id) {
        items.value = items.value.map(item => {
          if (item.id === updated.id)
            return updated
          if (updated.is_default && item.is_default)
            return { ...item, is_default: false }

          return item
        })
      }

      return updated
    } finally {
      saving.value = false
    }
  }

  /*
   * CHỨC NĂNG: Xóa mềm hồ sơ Writing Profile và loại khỏi cache danh sách.
   * INPUT: id (number|string). OUTPUT: Promise<void>.
   */
  async function deleteProfile(id) {
    await writingStyleApi.remove(id)

    const numId = Number(id)

    items.value = items.value.filter(i => i.id !== numId)
    total.value = Math.max(0, total.value - 1)
    setAnalyzing(numId, false)
  }

  /*
   * CHỨC NĂNG: Trích xuất nội dung bài mẫu từ URL hoặc tệp tải lên.
   */
  async function extractSample(payload) {
    return writingStyleApi.extractSample(payload)
  }

  /*
   * CHỨC NĂNG: Đẩy yêu cầu giải mã 7 DNA (stateless hoặc gắn writing_profile_id).
   */
  async function analyzeSamples(payload) {
    const res = await writingStyleApi.analyze(payload)
    if (res?.writing_profile_id)
      setAnalyzing(res.writing_profile_id, true)

    return res
  }

  /*
   * CHỨC NĂNG: Poll tiến độ giải mã DNA theo task_run_id.
   */
  async function fetchAnalysisStatus(taskRunId, opts = {}) {
    return writingStyleApi.analysisStatus(taskRunId, opts)
  }

  /*
   * CHỨC NĂNG: Đẩy phiên chạy Phòng thử Văn phong (202 Accepted).
   */
  async function runDnaLab(profileId, payload) {
    return writingStyleApi.runDnaLab(profileId, payload)
  }

  /*
   * CHỨC NĂNG: Poll trạng thái & bài viết thử của Phòng thử Văn phong.
   */
  async function fetchDnaLabStatus(taskRunId, opts = {}) {
    return writingStyleApi.dnaLabStatus(taskRunId, opts)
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
    fetchProfiles,
    fetchProfile,
    createProfile,
    updateProfile,
    deleteProfile,
    extractSample,
    analyzeSamples,
    fetchAnalysisStatus,
    runDnaLab,
    fetchDnaLabStatus,
  }
})
