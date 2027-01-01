/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý danh sách, KPI, danh mục Catalog
 * và lịch sử phiên bản cho module AiWorkflow (`useAiWorkflowStore`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: useAiWorkflowStore, syncItemInList, fetchCatalog,
 * fetchWorkflows, fetchWorkflow, createWorkflow, updateWorkflow, toggleActive,
 * duplicateWorkflow, archiveWorkflow, publishWorkflow, deleteWorkflow, fetchVersions,
 * rollbackToVersion, fetchRuns, fetchRun, simulateWorkflow, simulateRunTimeout,
 * approveRun, cancelRun, escalateRun.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): ID/bộ lọc/payload → state và dữ liệu API;
 * các thao tác có trạng thái tải riêng, lỗi được truyền về caller.
 * Tuân thủ quy tắc 3 phần đối xứng trong `FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - File: `stores/aiWorkflow.js`
 * - Export: `useAiWorkflowStore`
 * - ID: `'aiWorkflow'`
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref, shallowRef } from 'vue'
import { aiWorkflowApi } from '../services/aiWorkflowApi'

/** INPUT: Pinia hiện hành. OUTPUT: store danh sách/catalog/phiên và các action gọi API. */
export const useAiWorkflowStore = defineStore('aiWorkflow', () => {
  const items = ref([])
  const total = shallowRef(0)

  const statusCounts = ref({
    all: 0,
    published: 0,
    draft: 0,
    archived: 0,
    waiting_runs: 0,
  })

  const currentWorkflow = ref(null)

  const catalog = ref({
    node_types: [],
    triggers: [],
    workflow_status: [],
    run_status: [],
    expression_roots: ['slots', 'state', 'contact', 'message'],
    tools: [],
    agents: [],
    skills: [],
    writing_profiles: [],
  })

  const versions = ref([])
  const runs = ref([])
  const runsTotal = shallowRef(0)

  const runsSummary = ref({
    all: 0,
    live: 0,
    shadow: 0,
    sandbox: 0,
    waiting: 0,
    failed: 0,
  })

  const currentRun = ref(null)

  const loading = shallowRef(false)
  const loadingCatalog = shallowRef(false)
  const loadingVersions = shallowRef(false)
  const loadingRuns = shallowRef(false)
  const simulating = shallowRef(false)
  const saving = shallowRef(false)
  const mutatingId = shallowRef(null)

  let listRequestSeq = 0
  let catalogPromise = null

  /** INPUT: workflow đã cập nhật. OUTPUT: đồng bộ item và workflow hiện tại nếu trùng ID. */
  function syncItemInList(updated) {
    if (!updated?.id)
      return

    const idx = items.value.findIndex(row => row.id === Number(updated.id))
    if (idx !== -1)
      items.value[idx] = { ...items.value[idx], ...updated }

    if (currentWorkflow.value?.id === Number(updated.id))
      currentWorkflow.value = { ...currentWorkflow.value, ...updated }
  }

  /**
   * CHỨC NĂNG: Tải danh mục Node, Trigger, Agents, Skills, Tools (có cache chống gọi trùng).
   * INPUT: force = false, opts = {}. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function fetchCatalog(force = false, opts = {}) {
    if (catalogPromise && !force)
      return catalogPromise

    loadingCatalog.value = true
    catalogPromise = aiWorkflowApi.catalog(opts)
      .then(data => {
        if (data && typeof data === 'object') {
          catalog.value = {
            node_types: Array.isArray(data.node_types) ? data.node_types : [],
            triggers: Array.isArray(data.triggers) ? data.triggers : [],
            workflow_status: Array.isArray(data.workflow_status) ? data.workflow_status : [],
            run_status: Array.isArray(data.run_status) ? data.run_status : [],
            expression_roots: Array.isArray(data.expression_roots) ? data.expression_roots : ['slots', 'state', 'contact', 'message'],
            tools: Array.isArray(data.tools) ? data.tools : [],
            agents: Array.isArray(data.agents) ? data.agents : [],
            skills: Array.isArray(data.skills) ? data.skills : [],
            writing_profiles: Array.isArray(data.writing_profiles) ? data.writing_profiles : [],
          }
        }

        return catalog.value
      })
      .catch(err => {
        catalogPromise = null
        throw err
      })
      .finally(() => {
        loadingCatalog.value = false
      })

    return catalogPromise
  }

  /**
   * CHỨC NĂNG: Tải danh sách quy trình phân trang & KPI (chống race-condition bằng sequence).
   * INPUT: params = {}, opts = {}. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function fetchWorkflows(params = {}, opts = {}) {
    const seq = ++listRequestSeq

    loading.value = true
    try {
      const data = await aiWorkflowApi.list(params, opts)
      if (seq !== listRequestSeq)
        return data

      items.value = Array.isArray(data?.items) ? data.items : []
      total.value = Number(data?.itemsLength ?? items.value.length)

      if (data?.status_counts && typeof data.status_counts === 'object') {
        statusCounts.value = {
          all: Number(data.status_counts.all ?? 0),
          published: Number(data.status_counts.published ?? 0),
          draft: Number(data.status_counts.draft ?? 0),
          archived: Number(data.status_counts.archived ?? 0),
          waiting_runs: Number(data.status_counts.waiting_runs ?? 0),
        }
      }

      return data
    } finally {
      if (seq === listRequestSeq)
        loading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải chi tiết một quy trình theo ID.
   * INPUT: id, opts = {}. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function fetchWorkflow(id, opts = {}) {
    loading.value = true
    try {
      const data = await aiWorkflowApi.show(id, opts)

      currentWorkflow.value = data

      return data
    } finally {
      loading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tạo mới quy trình (từ mẫu hoặc trống).
   * INPUT: payload. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function createWorkflow(payload) {
    saving.value = true
    try {
      const created = await aiWorkflowApi.create(payload)

      currentWorkflow.value = created

      return created
    } finally {
      saving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật bản nháp quy trình.
   * INPUT: id, payload. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function updateWorkflow(id, payload) {
    saving.value = true
    mutatingId.value = Number(id)
    try {
      const updated = await aiWorkflowApi.update(id, payload)

      syncItemInList(updated)

      return updated
    } finally {
      saving.value = false
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Bật / tắt nhanh trạng thái kích hoạt (`is_active`) ngay trên bảng danh sách.
   * INPUT: workflow, nextActive. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function toggleActive(workflow, nextActive) {
    return await updateWorkflow(workflow.id, {
      is_active: Boolean(nextActive),
    })
  }

  /**
   * CHỨC NĂNG: Nhân bản một quy trình thành bản sao nháp mới.
   * INPUT: id. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function duplicateWorkflow(id) {
    mutatingId.value = Number(id)
    try {
      return await aiWorkflowApi.duplicate(id)
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Chuyển quy trình sang trạng thái lưu trữ (`archived`).
   * INPUT: id. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function archiveWorkflow(id) {
    mutatingId.value = Number(id)
    try {
      const archived = await aiWorkflowApi.archive(id)

      syncItemInList(archived)

      return archived
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Xuất bản phiên bản bất biến mới (`vN`) cho quy trình.
   * INPUT: id, changeNote = ''. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function publishWorkflow(id, changeNote = '') {
    saving.value = true
    mutatingId.value = Number(id)
    try {
      const data = await aiWorkflowApi.publish(id, {
        change_note: changeNote || undefined,
      })

      if (data?.workflow)
        syncItemInList(data.workflow)

      return data
    } finally {
      saving.value = false
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Xóa mềm một quy trình khỏi danh sách.
   * INPUT: id. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function deleteWorkflow(id) {
    mutatingId.value = Number(id)
    try {
      await aiWorkflowApi.remove(id)
      items.value = items.value.filter(row => row.id !== Number(id))
      total.value = Math.max(0, total.value - 1)
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Nạp danh sách các snapshot phiên bản đã xuất bản của quy trình.
   * INPUT: workflowId, opts = {}. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function fetchVersions(workflowId, opts = {}) {
    loadingVersions.value = true
    try {
      const data = await aiWorkflowApi.listVersions(workflowId, { limit: 50 }, opts)

      versions.value = Array.isArray(data?.items) ? data.items : []

      return versions.value
    } finally {
      loadingVersions.value = false
    }
  }

  /**
   * CHỨC NĂNG: Khôi phục quy trình về một phiên bản bất biến cũ (`vN`).
   * INPUT: workflowId, versionNumber. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function rollbackToVersion(workflowId, versionNumber) {
    saving.value = true
    mutatingId.value = Number(workflowId)
    try {
      const restored = await aiWorkflowApi.rollbackVersion(workflowId, versionNumber)

      syncItemInList(restored)

      return restored
    } finally {
      saving.value = false
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Nạp phiên chạy và KPI đủ ba chế độ Live, Shadow, Sandbox.
   * INPUT: workflowId, params, opts. OUTPUT: dữ liệu API; cập nhật danh sách và KPI.
   * SIDE EFFECT: gọi API; lỗi truyền cho màn hình, luôn kết thúc trạng thái tải.
   */
  async function fetchRuns(workflowId, params = {}, opts = {}) {
    loadingRuns.value = true
    try {
      const data = await aiWorkflowApi.listRuns(workflowId, params, opts)

      runs.value = Array.isArray(data?.items) ? data.items : []
      runsTotal.value = Number(data?.itemsLength ?? runs.value.length)

      if (data?.summary && typeof data.summary === 'object') {
        runsSummary.value = {
          all: Number(data.summary.all ?? 0),
          live: Number(data.summary.live ?? 0),
          shadow: Number(data.summary.shadow || 0),
          sandbox: Number(data.summary.sandbox ?? 0),
          waiting: Number(data.summary.waiting ?? 0),
          failed: Number(data.summary.failed ?? 0),
        }
      }

      return data
    } finally {
      loadingRuns.value = false
    }
  }

  /**
   * CHỨC NĂNG: Nạp chi tiết 1 phiên chạy kèm toàn bộ nhật ký bước (`steps`).
   * INPUT: workflowId, runId, opts = {}. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function fetchRun(workflowId, runId, opts = {}) {
    loadingRuns.value = true
    try {
      const data = await aiWorkflowApi.showRun(workflowId, runId, opts)

      currentRun.value = data

      return data
    } finally {
      loadingRuns.value = false
    }
  }

  /**
   * CHỨC NĂNG: Chạy thử 1 lượt chat giả lập Sandbox (`is_sandbox = true`).
   * INPUT: workflowId, payload = {}. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function simulateWorkflow(workflowId, payload = {}) {
    simulating.value = true
    try {
      return await aiWorkflowApi.simulate(workflowId, payload)
    } finally {
      simulating.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tua nhanh đồng hồ Timeout trên phiên Sandbox.
   * INPUT: workflowId, runId. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function simulateRunTimeout(workflowId, runId) {
    simulating.value = true
    try {
      return await aiWorkflowApi.simulateTimeout(workflowId, runId)
    } finally {
      simulating.value = false
    }
  }

  /**
   * CHỨC NĂNG: Duyệt / từ chối cổng chờ duyệt (`waiting_approval`).
   * INPUT: workflowId, runId, decision, note = ''. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function approveRun(workflowId, runId, decision, note = '') {
    simulating.value = true
    mutatingId.value = Number(runId)
    try {
      return await aiWorkflowApi.approveRun(workflowId, runId, decision, note)
    } finally {
      simulating.value = false
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Hủy một phiên chạy đang hoạt động.
   * INPUT: workflowId, runId, reason = ''. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function cancelRun(workflowId, runId, reason = '') {
    mutatingId.value = Number(runId)
    try {
      const updated = await aiWorkflowApi.cancelRun(workflowId, runId, reason)

      currentRun.value = updated

      return updated
    } finally {
      mutatingId.value = null
    }
  }

  /**
   * CHỨC NĂNG: Chuyển nhân viên thủ công cho một phiên chạy đang hoạt động.
   * INPUT: workflowId, runId, reason = ''. OUTPUT: kết quả API và state liên quan.
   * SIDE EFFECT: gọi service; lỗi API truyền về caller, trạng thái tải được dọn khi kết thúc.
   */
  async function escalateRun(workflowId, runId, reason = '') {
    mutatingId.value = Number(runId)
    try {
      const updated = await aiWorkflowApi.escalateRun(workflowId, runId, reason)

      currentRun.value = updated

      return updated
    } finally {
      mutatingId.value = null
    }
  }

  return {
    items,
    total,
    statusCounts,
    currentWorkflow,
    catalog,
    versions,
    runs,
    runsTotal,
    runsSummary,
    currentRun,
    loading,
    loadingCatalog,
    loadingVersions,
    loadingRuns,
    simulating,
    saving,
    mutatingId,
    fetchCatalog,
    fetchWorkflows,
    fetchWorkflow,
    createWorkflow,
    updateWorkflow,
    toggleActive,
    duplicateWorkflow,
    archiveWorkflow,
    publishWorkflow,
    deleteWorkflow,
    fetchVersions,
    rollbackToVersion,
    fetchRuns,
    fetchRun,
    simulateWorkflow,
    simulateRunTimeout,
    approveRun,
    cancelRun,
    escalateRun,
  }
})
