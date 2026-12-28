/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store (`useImpositionStore`) quản lý trạng thái
 * Phôi Khổ Giấy, Phiên Bình File Studio, Cache Ảnh Preview & Polling Export.
 * =====================================================================
 *
 * CÁC HÀM/ACTION CHÍNH:
 * - fetchEngineHealth() / fetchPresets(): nạp trạng thái Python Engine & phôi khổ giấy.
 * - fetchProjects() / openProject() / createNewProject() / deleteProjectById(): quản lý phiên bình.
 * - saveProjectParams(): lưu thông số hình học & tự chạy lại `previewLayout`.
 * - uploadItemFile() / reanalyzeItem() / patchItem() / removeItem(): quản lý mẫu tem & tách nền.
 * - runPreviewLayout(): tính tọa độ bình bài & báo giá `DC-A3`.
 * - startExport() / stopExportPolling(): đẩy Queue `TaskCenter` & theo dõi tới khi xuất xong.
 * - ensureItemPreviewUrl() / clearPreviewCache(): quản lý Object URL ảnh preview tránh leak RAM.
 * =====================================================================
 */
import { computed, ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import * as api from '../services/impositionApi'

export const useImpositionStore = defineStore('imposition', () => {
  const engineHealth = ref(null)
  const presets = ref([])
  const projects = ref([])
  const projectsPagination = ref({ current_page: 1, last_page: 1, per_page: 20, total: 0 })
  const currentProject = ref(null)
  const activeItemId = shallowRef(null)
  const selectedMaterial = shallowRef('NHUA')

  // Chế độ làm việc: 'artwork' (Bình ảnh — mặc định trang trắng sạch, chỉ bình khi có ảnh)
  // | 'cutline_only' (Chỉ bình đường bế — hiện hình xanh + đường bế để tính khuôn / xuất PLT không cần ảnh)
  const studioMode = shallowRef('artwork')

  // Thông số nháp cục bộ trên trình duyệt khi chưa lưu DB (không tạo bản ghi rác trong DB!)
  function createDefaultDraftParams() {
    const defPreset = presets.value.find(p => p.is_default) ?? presets.value[0] ?? null
    return {
      sheet_preset_id: defPreset?.id ?? null,
      shape: 'circle',
      width_mm: 42,
      height_mm: 42,
      offset_mm: -0.5,
      bleed_mm: 0,
      gap_x_mm: 0,
      gap_y_mm: 0,
      layout_mode: 'auto',
      multi_item_policy: 'separate_sheets',
      cutline_style: 'per_item',
      cutline_overcut_mm: 0,
    }
  }
  const draftParams = ref(createDefaultDraftParams())

  // Cache Object URL cho ảnh preview: key = `${itemId}:${variant}:${version}` -> blobUrl
  const previewUrls = ref({})
  const previewVersions = ref({})

  const loadingPresets = shallowRef(false)
  const loadingProject = shallowRef(false)
  const loadingLayout = shallowRef(false)
  const savingProject = shallowRef(false)
  const analyzingItem = shallowRef(false)
  const exporting = shallowRef(false)
  const lastTaskRunId = shallowRef(null)

  let exportPollTimer = null
  let analyzeSeq = 0
  let analyzeAbortCtrl = null
  let layoutSeq = 0
  let layoutAbortCtrl = null
  let paramsSeq = 0
  let paramsAbortCtrl = null
  let itemPatchSeq = 0
  let itemPatchAbortCtrl = null

  const aiBgAvailable = computed(() => Boolean(engineHealth.value?.ai_bg_available))

  const activePreset = computed(() => {
    if (currentProject.value?.sheet_preset)
      return currentProject.value.sheet_preset

    const targetPresetId = currentProject.value?.sheet_preset_id ?? draftParams.value.sheet_preset_id
    return presets.value.find(p => p.id === targetPresetId)
      ?? presets.value.find(p => p.is_default)
      ?? presets.value[0]
      ?? null
  })

  const items = computed(() => currentProject.value?.items ?? [])

  const activeItem = computed(() => {
    if (!items.value.length)
      return null

    return items.value.find(i => i.id === activeItemId.value) ?? items.value[0]
  })

  const lastLayout = computed(() => currentProject.value?.last_layout ?? null)
  const lastPricing = computed(() => currentProject.value?.last_pricing ?? null)
  const hasBlockingCutlineErrors = computed(() =>
    items.value.some(it =>
      it?.validation?.valid === false
      || (Array.isArray(it?.validation?.blocking_errors) && it.validation.blocking_errors.length > 0),
    ),
  )

  function syncActiveItem(project) {
    const list = project?.items ?? []
    if (!list.length) {
      activeItemId.value = null
      return
    }
    if (!list.some(i => i.id === activeItemId.value))
      activeItemId.value = list[0].id
  }

  function revokePreviewUrlKey(cacheKey) {
    const existing = previewUrls.value[cacheKey]
    if (existing) {
      URL.revokeObjectURL(existing)
      delete previewUrls.value[cacheKey]
    }
  }

  function clearPreviewCache() {
    for (const url of Object.values(previewUrls.value))
      URL.revokeObjectURL(url)
    previewUrls.value = {}
    previewVersions.value = {}
  }

  async function ensureItemPreviewUrl(projectId, item, variant = 'preview', force = false) {
    if (!projectId || !item?.id)
      return null

    if (variant === 'bleed' && !item.has_bleed_image)
      return null
    if (variant === 'mask' && !item.has_mask_image)
      return null

    const key = `${item.id}:${variant}`
    // Dùng preview_version (hash processed_path) cho ảnh in để đổi shape/size/offset (cache mask) KHÔNG tải lại ảnh
    const ver = (variant === 'preview' || variant === 'processed')
      ? (item.preview_version || item.updated_at || String(Date.now()))
      : (item.updated_at || String(Date.now()))

    if (!force && previewUrls.value[key] && previewVersions.value[key] === ver)
      return previewUrls.value[key]

    try {
      const blob = await api.fetchItemPreviewBlob(projectId, item.id, variant, ver)
      revokePreviewUrlKey(key)
      const objectUrl = URL.createObjectURL(blob)
      previewUrls.value = { ...previewUrls.value, [key]: objectUrl }
      previewVersions.value = { ...previewVersions.value, [key]: ver }

      return objectUrl
    } catch {
      return null
    }
  }

  async function preloadAllItemPreviews(project, force = false) {
    if (!project?.id || !Array.isArray(project.items))
      return

    // Chỉ tải bản preview nhẹ (<= 640px WebP ~40KB); mask & full processed chỉ tải lazy khi mở Cọ Mask
    await Promise.all(
      project.items.map(item => ensureItemPreviewUrl(project.id, item, 'preview', force)),
    )
  }

  function getItemPreviewUrl(itemId, variant = 'preview') {
    return previewUrls.value[`${itemId}:${variant}`] ?? previewUrls.value[`${itemId}:processed`] ?? null
  }

  async function fetchEngineHealth() {
    try {
      engineHealth.value = await api.getEngineHealth()
    } catch (e) {
      engineHealth.value = { ok: false, error: e?.message || 'Không kết nối được Python Engine' }
    }

    return engineHealth.value
  }

  async function fetchPresets(onlyActive = false) {
    loadingPresets.value = true
    try {
      const res = await api.listPresets({ onlyActive })
      presets.value = res?.items ?? []
      if (!draftParams.value.sheet_preset_id && presets.value.length > 0) {
        const def = presets.value.find(p => p.is_default) ?? presets.value[0]
        draftParams.value = {
          ...draftParams.value,
          sheet_preset_id: def.id,
        }
      }

      return presets.value
    } finally {
      loadingPresets.value = false
    }
  }

  async function fetchProjects(params = {}) {
    const res = await api.listProjects(params)
    projects.value = res?.items ?? []
    if (res?.pagination)
      projectsPagination.value = res.pagination

    return projects.value
  }

  function startBlankDraft(mode = 'artwork') {
    stopExportPolling()
    analyzeAbortCtrl?.abort()
    layoutAbortCtrl?.abort()
    paramsAbortCtrl?.abort()
    itemPatchAbortCtrl?.abort()
    clearPreviewCache()
    currentProject.value = null
    activeItemId.value = null
    studioMode.value = mode
    draftParams.value = createDefaultDraftParams()
  }

  function updateDraftParams(patch = {}) {
    draftParams.value = { ...draftParams.value, ...patch }
  }

  async function openProject(projectId) {
    stopExportPolling()
    loadingProject.value = true
    try {
      const project = await api.getProject(projectId)
      currentProject.value = project
      syncActiveItem(project)
      // Phiên đã có ảnh -> chế độ Bình ảnh; phiên chưa có ảnh nhưng đã có bố cục -> Chỉ bình đường bế
      const hasItems = Array.isArray(project.items) && project.items.length > 0
      studioMode.value = hasItems ? 'artwork' : (project.last_layout?.items_per_sheet > 0 ? 'cutline_only' : 'artwork')
      if (hasItems)
        await preloadAllItemPreviews(project)
      if (!project.last_layout && (hasItems || studioMode.value === 'cutline_only'))
        await runPreviewLayout()

      return project
    } finally {
      loadingProject.value = false
    }
  }

  async function createNewProject(payload = {}, { autoPreview = false } = {}) {
    stopExportPolling()
    loadingProject.value = true
    try {
      const merged = {
        ...draftParams.value,
        is_saved: false,
        ...payload,
      }
      const project = await api.createProject(merged)
      currentProject.value = project
      syncActiveItem(project)
      if (autoPreview)
        await runPreviewLayout()
      if (project.is_saved)
        await fetchProjects()

      return project
    } finally {
      loadingProject.value = false
    }
  }

  async function saveCurrentProject(title = null) {
    if (!currentProject.value?.id)
      return null

    savingProject.value = true
    try {
      const payload = title && title.trim() ? { title: title.trim() } : {}
      const saved = await api.saveProject(currentProject.value.id, payload)
      currentProject.value = saved
      syncActiveItem(saved)
      await fetchProjects()

      return saved
    } finally {
      savingProject.value = false
    }
  }

  async function discardUnsavedProject({ keepalive = false } = {}) {
    const proj = currentProject.value
    if (!proj?.id || proj.is_saved)
      return

    const id = proj.id
    stopExportPolling()
    analyzeAbortCtrl?.abort()
    layoutAbortCtrl?.abort()
    clearPreviewCache()
    currentProject.value = null
    activeItemId.value = null

    try {
      if (keepalive)
        await api.deleteProjectKeepalive(id)
      else
        await api.deleteProject(id)
    } catch {
      // Bỏ qua nếu phiên tạm đã bị xóa trước đó
    }
  }

  async function deleteProjectById(projectId) {
    await api.deleteProject(projectId)
    if (currentProject.value?.id === projectId) {
      stopExportPolling()
      currentProject.value = null
      activeItemId.value = null
    }
    await fetchProjects()
  }

  async function saveProjectParams(patch, autoPreview = true) {
    if (!currentProject.value?.id)
      return null

    paramsAbortCtrl?.abort()
    if (autoPreview)
      layoutAbortCtrl?.abort()
    paramsAbortCtrl = new AbortController()
    const seq = ++paramsSeq

    if (autoPreview)
      loadingLayout.value = true

    try {
      const body = autoPreview
        ? { ...patch, auto_preview: true, material: selectedMaterial.value }
        : patch
      const updated = await api.updateProject(currentProject.value.id, body, { signal: paramsAbortCtrl.signal })
      if (seq !== paramsSeq)
        return null

      currentProject.value = updated
      syncActiveItem(updated)
      await preloadAllItemPreviews(updated)

      return currentProject.value
    } catch (e) {
      if (e?.name === 'AbortError' || e?.cause?.name === 'AbortError')
        return null
      throw e
    } finally {
      if (autoPreview && seq === paramsSeq)
        loadingLayout.value = false
    }
  }

  async function uploadItemFile(file, options = {}) {
    if (!currentProject.value?.id)
      return null

    const shouldAutoPreview = options.autoPreview !== false
    analyzingItem.value = true
    try {
      const fd = new FormData()
      fd.append('image', file)
      if (options.label)
        fd.append('label', options.label)
      if (options.quantity)
        fd.append('quantity', String(options.quantity))
      fd.append('bg_removal_mode', options.bg_removal_mode ?? 'none')
      fd.append('bg_tolerance', String(options.bg_tolerance ?? 15))
      fd.append('remove_inner_holes', options.remove_inner_holes ? '1' : '0')
      if (options.dimension_mode)
        fd.append('dimension_mode', options.dimension_mode)
      if (shouldAutoPreview) {
        fd.append('auto_preview', '1')
        fd.append('material', selectedMaterial.value)
      }

      const res = await api.analyzeItem(currentProject.value.id, fd)
      currentProject.value = res.project
      activeItemId.value = res.item.id
      await ensureItemPreviewUrl(res.project.id, res.item, 'preview', true)

      return res
    } finally {
      analyzingItem.value = false
    }
  }

  async function reanalyzeItem(itemId, options = {}) {
    if (!currentProject.value?.id || !itemId)
      return null

    // Chống race-condition (T10): hủy request cũ và bỏ qua kết quả đến muộn
    analyzeAbortCtrl?.abort()
    layoutAbortCtrl?.abort()
    analyzeAbortCtrl = new AbortController()
    const seq = ++analyzeSeq

    analyzingItem.value = true
    try {
      const payload = {
        item_id: itemId,
        bg_removal_mode: options.bg_removal_mode,
        bg_tolerance: options.bg_tolerance,
        remove_inner_holes: Boolean(options.remove_inner_holes),
        dimension_mode: options.dimension_mode ?? 'artwork_size',
        cut_shape: options.cut_shape ?? currentProject.value?.shape ?? 'auto',
        cut_mode: options.cut_mode ?? 'single_outer',
        border_mm: Number(options.border_mm ?? 0),
        border_color: options.border_color || '#FFFFFF',
        border_size_mode: options.border_size_mode || 'keep_size',
        close_gap_mm: Number(options.close_gap_mm ?? 0),
        bezier_error_mm: Number(options.bezier_error_mm ?? 0.18),
        auto_preview: options.auto_preview !== false,
        material: selectedMaterial.value,
      }
      if (options.bg_seed_color)
        payload.bg_seed_color = options.bg_seed_color
      if (Array.isArray(options.bg_seed_point) && options.bg_seed_point.length === 2)
        payload.bg_seed_point = options.bg_seed_point

      const res = await api.analyzeItem(currentProject.value.id, payload, { signal: analyzeAbortCtrl.signal })
      if (seq !== analyzeSeq)
        return null

      currentProject.value = res.project
      activeItemId.value = res.item.id
      if (!res.item.used_cached_mask) {
        await Promise.all([
          ensureItemPreviewUrl(currentProject.value.id, res.item, 'preview', true),
          previewUrls.value[`${res.item.id}:processed`]
            ? ensureItemPreviewUrl(currentProject.value.id, res.item, 'processed', true)
            : Promise.resolve(null),
          previewUrls.value[`${res.item.id}:mask`]
            ? ensureItemPreviewUrl(currentProject.value.id, res.item, 'mask', true)
            : Promise.resolve(null),
        ])
      }

      return res
    } catch (e) {
      if (e?.name === 'AbortError' || e?.cause?.name === 'AbortError')
        return null
      throw e
    } finally {
      if (seq === analyzeSeq)
        analyzingItem.value = false
    }
  }

  async function saveCustomMask(itemId, maskBlob, options = {}) {
    if (!currentProject.value?.id || !itemId || !maskBlob)
      return null

    analyzeAbortCtrl?.abort()
    layoutAbortCtrl?.abort()
    analyzeAbortCtrl = new AbortController()
    const seq = ++analyzeSeq

    analyzingItem.value = true
    try {
      const fd = new FormData()
      fd.append('item_id', String(itemId))
      fd.append('mask_image', maskBlob, `mask_${itemId}.png`)
      if (options.dimension_mode)
        fd.append('dimension_mode', options.dimension_mode)
      if (options.cut_shape || currentProject.value?.shape)
        fd.append('cut_shape', options.cut_shape || currentProject.value.shape)
      if (options.cut_mode)
        fd.append('cut_mode', options.cut_mode)
      if (options.border_mm !== undefined)
        fd.append('border_mm', String(options.border_mm))
      if (options.border_color)
        fd.append('border_color', options.border_color)
      if (options.border_size_mode)
        fd.append('border_size_mode', options.border_size_mode)
      if (options.close_gap_mm !== undefined)
        fd.append('close_gap_mm', String(options.close_gap_mm))
      if (options.bezier_error_mm !== undefined)
        fd.append('bezier_error_mm', String(options.bezier_error_mm))
      fd.append('auto_preview', options.auto_preview === false ? '0' : '1')
      fd.append('material', selectedMaterial.value)

      const res = await api.analyzeItem(currentProject.value.id, fd, { signal: analyzeAbortCtrl.signal })
      if (seq !== analyzeSeq)
        return null

      currentProject.value = res.project
      activeItemId.value = res.item.id
      await ensureItemPreviewUrl(currentProject.value.id, res.item, 'mask', true)

      return res
    } catch (e) {
      if (e?.name === 'AbortError' || e?.cause?.name === 'AbortError')
        return null
      throw e
    } finally {
      if (seq === analyzeSeq)
        analyzingItem.value = false
    }
  }

  async function patchItem(itemId, patch) {
    if (!currentProject.value?.id)
      return null

    itemPatchAbortCtrl?.abort()
    layoutAbortCtrl?.abort()
    itemPatchAbortCtrl = new AbortController()
    const seq = ++itemPatchSeq

    try {
      const res = await api.updateItem(
        currentProject.value.id,
        itemId,
        { ...patch, auto_preview: true, material: selectedMaterial.value },
        { signal: itemPatchAbortCtrl.signal },
      )
      if (seq !== itemPatchSeq)
        return null

      if (res?._project) {
        const { _project, ...cleanItem } = res
        currentProject.value = _project
        syncActiveItem(_project)

        return cleanItem
      }

      if (Array.isArray(currentProject.value.items)) {
        currentProject.value = {
          ...currentProject.value,
          items: currentProject.value.items.map(i => (i.id === itemId ? { ...i, ...res } : i)),
        }
      }
      await runPreviewLayout()

      return res
    } catch (e) {
      if (e?.name === 'AbortError' || e?.cause?.name === 'AbortError')
        return null
      throw e
    }
  }

  async function removeItem(itemId) {
    if (!currentProject.value?.id)
      return

    await api.deleteItem(currentProject.value.id, itemId)
    revokePreviewUrlKey(`${itemId}:preview`)
    revokePreviewUrlKey(`${itemId}:processed`)
    revokePreviewUrlKey(`${itemId}:mask`)
    revokePreviewUrlKey(`${itemId}:bleed`)
    const fresh = await api.getProject(currentProject.value.id)
    currentProject.value = fresh
    syncActiveItem(fresh)
    if (fresh.items?.length > 0 || studioMode.value === 'cutline_only')
      await runPreviewLayout()
  }

  async function runPreviewLayout(overrides = {}) {
    if (!currentProject.value?.id)
      return null

    layoutAbortCtrl?.abort()
    layoutAbortCtrl = new AbortController()
    const seq = ++layoutSeq

    loadingLayout.value = true
    try {
      const res = await api.previewLayout(currentProject.value.id, {
        material: selectedMaterial.value,
        ...overrides,
      }, { signal: layoutAbortCtrl.signal })
      if (seq !== layoutSeq)
        return null

      currentProject.value = res.project
      syncActiveItem(res.project)

      return res
    } catch (e) {
      if (e?.name === 'AbortError' || e?.cause?.name === 'AbortError')
        return null
      throw e
    } finally {
      if (seq === layoutSeq)
        loadingLayout.value = false
    }
  }

  async function attachOrder(orderId) {
    if (!currentProject.value?.id)
      return null

    const updated = await api.linkOrder(currentProject.value.id, orderId)
    currentProject.value = updated
    await fetchProjects()

    return updated
  }

  function stopExportPolling() {
    if (exportPollTimer) {
      clearInterval(exportPollTimer)
      exportPollTimer = null
    }
  }

  async function startExport(onFinished) {
    if (!currentProject.value?.id)
      return null

    exporting.value = true
    stopExportPolling()
    try {
      const res = await api.exportProject(currentProject.value.id)
      currentProject.value = res.project
      lastTaskRunId.value = res.task_run_id

      // Theo dõi trạng thái nhẹ (`view=status` ~60B, chống chồng chéo request) mỗi 1.5s tối đa 120s
      let attempts = 0
      let pollInFlight = false
      exportPollTimer = setInterval(async () => {
        if (pollInFlight)
          return

        attempts++
        if (!currentProject.value?.id || attempts > 80) {
          stopExportPolling()
          exporting.value = false
          onFinished?.({
            status: 'timeout',
            last_error: 'Quá thời gian chờ phản hồi xuất file (120s). Hãy kiểm tra tiến trình trên TaskCenter hoặc worker queue.',
          })
          return
        }
        pollInFlight = true
        try {
          const fresh = await api.getProject(currentProject.value.id, { view: 'status' })
          if (fresh?.status === 'exported' || fresh?.status === 'failed') {
            currentProject.value = fresh
            stopExportPolling()
            exporting.value = false
            onFinished?.(fresh)
          }
        } catch {
          stopExportPolling()
          exporting.value = false
        } finally {
          pollInFlight = false
        }
      }, 1500)

      return res
    } catch (e) {
      exporting.value = false
      throw e
    }
  }

  return {
    engineHealth,
    presets,
    projects,
    projectsPagination,
    currentProject,
    activeItemId,
    selectedMaterial,
    studioMode,
    draftParams,
    previewUrls,
    loadingPresets,
    loadingProject,
    loadingLayout,
    savingProject,
    analyzingItem,
    exporting,
    lastTaskRunId,
    activePreset,
    items,
    activeItem,
    lastLayout,
    lastPricing,
    aiBgAvailable,
    hasBlockingCutlineErrors,
    getItemPreviewUrl,
    ensureItemPreviewUrl,
    clearPreviewCache,
    fetchEngineHealth,
    fetchPresets,
    fetchProjects,
    openProject,
    startBlankDraft,
    updateDraftParams,
    createNewProject,
    saveCurrentProject,
    discardUnsavedProject,
    deleteProjectById,
    saveProjectParams,
    uploadItemFile,
    reanalyzeItem,
    saveCustomMask,
    patchItem,
    removeItem,
    runPreviewLayout,
    attachOrder,
    startExport,
    stopExportPolling,
  }
})
