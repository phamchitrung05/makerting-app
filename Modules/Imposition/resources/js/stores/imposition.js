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

  // Cache Object URL cho ảnh preview: key = `${itemId}:${variant}:${version}` -> blobUrl
  const previewUrls = ref({})
  const previewVersions = ref({})

  const loadingPresets = shallowRef(false)
  const loadingProject = shallowRef(false)
  const loadingLayout = shallowRef(false)
  const analyzingItem = shallowRef(false)
  const exporting = shallowRef(false)
  const lastTaskRunId = shallowRef(null)

  let exportPollTimer = null

  const activePreset = computed(() => {
    if (currentProject.value?.sheet_preset)
      return currentProject.value.sheet_preset

    return presets.value.find(p => p.id === currentProject.value?.sheet_preset_id)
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

  async function ensureItemPreviewUrl(projectId, item, variant = 'processed', force = false) {
    if (!projectId || !item?.id)
      return null

    if (variant === 'bleed' && !item.has_bleed_image)
      return null

    const key = `${item.id}:${variant}`
    const ver = item.updated_at || String(Date.now())

    if (!force && previewUrls.value[key] && previewVersions.value[key] === ver)
      return previewUrls.value[key]

    try {
      const blob = await api.fetchItemPreviewBlob(projectId, item.id, variant)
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

    await Promise.all(
      project.items.map(async item => {
        await ensureItemPreviewUrl(project.id, item, 'processed', force)
        if (item.has_bleed_image)
          await ensureItemPreviewUrl(project.id, item, 'bleed', force)
      }),
    )
  }

  function getItemPreviewUrl(itemId, variant = 'processed') {
    return previewUrls.value[`${itemId}:${variant}`] ?? null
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

  async function openProject(projectId) {
    stopExportPolling()
    loadingProject.value = true
    try {
      const project = await api.getProject(projectId)
      currentProject.value = project
      syncActiveItem(project)
      await preloadAllItemPreviews(project)
      if (!project.last_layout)
        await runPreviewLayout()

      return project
    } finally {
      loadingProject.value = false
    }
  }

  async function createNewProject(payload = {}) {
    stopExportPolling()
    loadingProject.value = true
    try {
      const project = await api.createProject(payload)
      currentProject.value = project
      syncActiveItem(project)
      await runPreviewLayout()
      await fetchProjects()

      return project
    } finally {
      loadingProject.value = false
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

    const updated = await api.updateProject(currentProject.value.id, patch)
    currentProject.value = updated
    syncActiveItem(updated)
    await preloadAllItemPreviews(updated)

    if (autoPreview)
      await runPreviewLayout()

    return currentProject.value
  }

  async function uploadItemFile(file, options = {}) {
    if (!currentProject.value?.id)
      return null

    analyzingItem.value = true
    try {
      const fd = new FormData()
      fd.append('image', file)
      if (options.label)
        fd.append('label', options.label)
      if (options.quantity)
        fd.append('quantity', String(options.quantity))
      fd.append('bg_removal_mode', options.bg_removal_mode ?? 'flood_fill')
      fd.append('bg_tolerance', String(options.bg_tolerance ?? 15))
      fd.append('remove_inner_holes', options.remove_inner_holes ? '1' : '0')
      if (options.dimension_mode)
        fd.append('dimension_mode', options.dimension_mode)

      const res = await api.analyzeItem(currentProject.value.id, fd)
      currentProject.value = res.project
      activeItemId.value = res.item.id
      await preloadAllItemPreviews(res.project, true)
      await runPreviewLayout()

      return res
    } finally {
      analyzingItem.value = false
    }
  }

  async function reanalyzeItem(itemId, options = {}) {
    if (!currentProject.value?.id || !itemId)
      return null

    analyzingItem.value = true
    try {
      const res = await api.analyzeItem(currentProject.value.id, {
        item_id: itemId,
        bg_removal_mode: options.bg_removal_mode,
        bg_tolerance: options.bg_tolerance,
        remove_inner_holes: Boolean(options.remove_inner_holes),
        dimension_mode: options.dimension_mode ?? 'cut_size',
      })
      currentProject.value = res.project
      activeItemId.value = res.item.id
      await ensureItemPreviewUrl(currentProject.value.id, res.item, 'processed', true)
      if (res.item.has_bleed_image)
        await ensureItemPreviewUrl(currentProject.value.id, res.item, 'bleed', true)
      await runPreviewLayout()

      return res
    } finally {
      analyzingItem.value = false
    }
  }

  async function patchItem(itemId, patch) {
    if (!currentProject.value?.id)
      return null

    const updatedItem = await api.updateItem(currentProject.value.id, itemId, patch)
    if (Array.isArray(currentProject.value.items)) {
      currentProject.value = {
        ...currentProject.value,
        items: currentProject.value.items.map(i => (i.id === itemId ? { ...i, ...updatedItem } : i)),
      }
    }
    await runPreviewLayout()

    return updatedItem
  }

  async function removeItem(itemId) {
    if (!currentProject.value?.id)
      return

    await api.deleteItem(currentProject.value.id, itemId)
    revokePreviewUrlKey(`${itemId}:processed`)
    revokePreviewUrlKey(`${itemId}:bleed`)
    const fresh = await api.getProject(currentProject.value.id)
    currentProject.value = fresh
    syncActiveItem(fresh)
    await runPreviewLayout()
  }

  async function runPreviewLayout(overrides = {}) {
    if (!currentProject.value?.id)
      return null

    loadingLayout.value = true
    try {
      const res = await api.previewLayout(currentProject.value.id, {
        material: selectedMaterial.value,
        ...overrides,
      })
      currentProject.value = res.project
      syncActiveItem(res.project)

      return res
    } finally {
      loadingLayout.value = false
    }
  }

  async function attachOrder(orderId) {
    if (!currentProject.value?.id)
      return null

    const updated = await api.linkOrder(currentProject.value.id, orderId)
    currentProject.value = updated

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

      // Theo dõi trạng thái project mỗi 2s tối đa 90s cho đến khi xuất xong/lỗi
      let attempts = 0
      exportPollTimer = setInterval(async () => {
        attempts++
        if (!currentProject.value?.id || attempts > 45) {
          stopExportPolling()
          exporting.value = false
          return
        }
        try {
          const fresh = await api.getProject(currentProject.value.id)
          currentProject.value = fresh
          if (fresh.status === 'exported' || fresh.status === 'failed') {
            stopExportPolling()
            exporting.value = false
            onFinished?.(fresh)
          }
        } catch {
          stopExportPolling()
          exporting.value = false
        }
      }, 2000)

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
    previewUrls,
    loadingPresets,
    loadingProject,
    loadingLayout,
    analyzingItem,
    exporting,
    lastTaskRunId,
    activePreset,
    items,
    activeItem,
    lastLayout,
    lastPricing,
    getItemPreviewUrl,
    ensureItemPreviewUrl,
    clearPreviewCache,
    fetchEngineHealth,
    fetchPresets,
    fetchProjects,
    openProject,
    createNewProject,
    deleteProjectById,
    saveProjectParams,
    uploadItemFile,
    reanalyzeItem,
    patchItem,
    removeItem,
    runPreviewLayout,
    attachOrder,
    startExport,
    stopExportPolling,
  }
})
