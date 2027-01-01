/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store trung tâm cho Kho Chất liệu Thiết kế
 * & Kết nối Pinterest Cá nhân (`useVisualIngredientStore`).
 * =====================================================================
 * Tuân thủ công thức 3 phần đối xứng FRONTEND_FOLDER_NAMING_STANDARD.md:
 * - File: `stores/visualIngredient.js`
 * - Export: `useVisualIngredientStore`
 * - ID: `'visualIngredient'`
 * CÁC HÀM/METHOD TRONG FILE:
 * - fetchLibrary, uploadFilesToCategory, updateIngredient, revokeIngredient, batchAnalyzeSelected: quản lý kho.
 * - createPalette, updatePalette: lưu bảng màu rồi tải lại danh sách.
 * - loadPinterestWorkspace, selectBoard, updateBoardMapping, triggerBoardSync: đồng bộ Pinterest.
 * - runTopicDiscovery, runSimilarDiscovery, restorePreviousDiscovery, importChosenDiscoverItems: tìm và nhập ảnh.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): bộ lọc, ảnh và dữ liệu nhập → trạng thái kho và kết quả API.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, reactive, ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import { mediaApi } from '@modules/Media/resources/js/services/mediaApi'
import { visualIngredientApi } from '../services/visualIngredientApi'
import { visualStyleV2Api } from '../services/visualStyleV2Api'

export const INGREDIENT_CATEGORIES = [
  { value: 'all', label: 'Tất cả ngăn', icon: 'tabler-layout-grid', default_role: 'overall', color: 'primary' },
  { value: 'full_design', label: 'Mẫu khách đã chốt', icon: 'tabler-circle-check', default_role: 'overall', color: 'success' },
  { value: 'typography', label: 'Kiểu chữ (Typo)', icon: 'tabler-typography', default_role: 'typography_only', color: 'info' },
  { value: 'layout_frame', label: 'Bố cục & Khung', icon: 'tabler-frame', default_role: 'layout_only', color: 'secondary' },
  { value: 'background_texture', label: 'Chất liệu nền', icon: 'tabler-texture', default_role: 'background_only', color: 'warning' },
  { value: 'color_palette', label: 'Bảng màu', icon: 'tabler-palette', default_role: 'color_only', color: 'primary' },
  { value: 'decoration_motif', label: 'Họa tiết trang trí', icon: 'tabler-flower', default_role: 'decoration_only', color: 'error' },
]

export const useVisualIngredientStore = defineStore('visualIngredient', () => {
  const activeArea = shallowRef('library') // 'library' | 'pinterest' | 'discover'

  // 1. Khu vực Kho Chất liệu đã lưu (6 ngăn)
  const loadingLibrary = shallowRef(false)
  const uploadingPaste = shallowRef(false)
  const items = ref([])
  const selectedIds = ref([])
  const webSearchConfigured = shallowRef(false)

  const categoryCounts = ref({
    all: 0,
    full_design: 0,
    typography: 0,
    layout_frame: 0,
    background_texture: 0,
    color_palette: 0,
    decoration_motif: 0,
  })

  const pagination = reactive({
    current_page: 1,
    last_page: 1,
    per_page: 24,
    total: 0,
  })

  const filters = reactive({
    ingredient_category: 'all',
    source_type: '',
    analyzed: '',
    search: '',
  })

  // 2. Khu vực Pinterest của tôi
  const loadingPinterest = shallowRef(false)
  const loadingBoardPins = shallowRef(false)
  const syncingBoardId = shallowRef(null)
  const pinterestStatus = ref(null)
  const boards = ref([])
  const activeBoardId = shallowRef(null)
  const boardPins = ref([])
  const boardPinsBookmark = shallowRef(null)

  // 3. Khu vực Tìm & Khám phá mới (Serper Topic + Google Lens)
  const discovering = shallowRef(false)
  const discoverLoadingMore = shallowRef(false)
  const importingDiscover = shallowRef(false)

  const discoverForm = reactive({
    query: '',
    ingredient_category: 'decoration_motif',
    site_filter: 'pinterest.com',
    limit: 24,
  })

  const discoverMeta = ref(null)
  const discoverItems = ref([])
  const discoverPage = shallowRef(1)
  const discoverHasMore = shallowRef(false)
  const discoverHistorySnapshot = ref(null)
  const selectedDiscoverUrls = ref([])

  const activeBoard = computed(() =>
    boards.value.find(b => Number(b.id) === Number(activeBoardId.value)) || null,
  )

  const targetPasteCategory = computed(() =>
    filters.ingredient_category && filters.ingredient_category !== 'all'
      ? filters.ingredient_category
      : 'decoration_motif',
  )

  async function fetchLibrary(page = 1) {
    loadingLibrary.value = true
    try {
      const params = {
        page,
        per_page: pagination.per_page,
      }

      if (filters.ingredient_category && filters.ingredient_category !== 'all')
        params.ingredient_category = filters.ingredient_category
      if (filters.source_type)
        params.source_type = filters.source_type
      if (filters.analyzed !== '')
        params.analyzed = filters.analyzed
      if (filters.search?.trim())
        params.search = filters.search.trim()

      const res = await visualIngredientApi.list(params)

      items.value = Array.isArray(res?.items) ? res.items : []
      if (res?.category_counts)
        categoryCounts.value = { ...categoryCounts.value, ...res.category_counts }
      if (res?.options)
        webSearchConfigured.value = Boolean(res.options.web_search_configured)
      if (res?.pagination)
        Object.assign(pagination, res.pagination)
    }
    finally {
      loadingLibrary.value = false
    }
  }

  async function uploadFilesToCategory(files, category = null) {
    const fileList = Array.from(files || []).filter(f => f && f.type?.startsWith('image/'))
    if (!fileList.length)
      return []

    const destCategory = category || targetPasteCategory.value

    uploadingPaste.value = true
    try {
      const uploaded = await mediaApi.uploadMany(fileList, {
        folder: 'visual-ingredients',
        visibility: 'public',
      })

      const assetList = Array.isArray(uploaded)
        ? uploaded
        : (Array.isArray(uploaded?.items) ? uploaded.items : (uploaded?.id ? [uploaded] : []))

      const assetIds = assetList.map(a => Number(a.id)).filter(id => id > 0)
      if (!assetIds.length)
        return []

      const batchRes = await visualIngredientApi.storeBatch({
        media_asset_ids: assetIds,
        ingredient_category: destCategory,
        source_type: 'upload',
      })

      await fetchLibrary(1)

      return Array.isArray(batchRes?.items) ? batchRes.items : []
    }
    finally {
      uploadingPaste.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tạo bảng màu và tải lại trang đầu của kho.
   * INPUT: Màu và nguồn tùy chọn. OUTPUT: Kết quả gồm created và reference.
   * SIDE EFFECT: Ghi bảng màu nếu chưa có. EXCEPTION: Chuyển lỗi API cho dialog.
   */
  async function createPalette(payload) {
    const result = await visualIngredientApi.createPalette(payload)

    await fetchLibrary(1)

    return result
  }

  /**
   * CHỨC NĂNG: Sửa bảng màu và tải lại trang hiện tại.
   * INPUT: Mã chất liệu và bản sửa. OUTPUT: Kết quả chứa reference.
   * SIDE EFFECT: Cập nhật kho. EXCEPTION: Chuyển lỗi API cho dialog.
   */
  async function updatePalette(referenceId, payload) {
    const result = await visualIngredientApi.updatePalette(referenceId, payload)

    await fetchLibrary(pagination.current_page)

    return result
  }

  async function updateIngredient(referenceId, payload) {
    const res = await visualIngredientApi.update(referenceId, payload)

    await fetchLibrary(pagination.current_page)

    return res?.reference || null
  }

  async function revokeIngredient(referenceId) {
    await visualStyleV2Api.revokeReference(referenceId, 'Thu hồi từ Kho Chất liệu')
    selectedIds.value = selectedIds.value.filter(id => id !== referenceId)
    await fetchLibrary(pagination.current_page)
  }

  async function batchAnalyzeSelected(referenceIds, designType = 'print_label') {
    const res = await visualIngredientApi.batchAnalyze({
      reference_ids: referenceIds,
      design_type: designType,
    })

    await fetchLibrary(pagination.current_page)

    return res
  }

  async function loadPinterestWorkspace(forceRefreshBoards = false) {
    loadingPinterest.value = true
    try {
      const status = await visualIngredientApi.pinterestStatus()

      pinterestStatus.value = status
      if (status?.connected) {
        const boardRes = await visualIngredientApi.listBoards(forceRefreshBoards)

        boards.value = Array.isArray(boardRes?.items) ? boardRes.items : []
        if (!activeBoardId.value && boards.value.length)
          await selectBoard(boards.value[0].id)
      }
      else {
        boards.value = []
        boardPins.value = []
      }
    }
    finally {
      loadingPinterest.value = false
    }
  }

  async function selectBoard(boardId, append = false) {
    activeBoardId.value = Number(boardId)
    loadingBoardPins.value = true
    try {
      const params = { page_size: 30 }
      if (append && boardPinsBookmark.value)
        params.bookmark = boardPinsBookmark.value

      const res = await visualIngredientApi.listBoardPins(boardId, params)
      const incoming = Array.isArray(res?.items) ? res.items : []

      boardPins.value = append ? [...boardPins.value, ...incoming] : incoming
      boardPinsBookmark.value = res?.bookmark || null
    }
    finally {
      loadingBoardPins.value = false
    }
  }

  async function updateBoardMapping(boardId, mappedCategory) {
    const res = await visualIngredientApi.updateBoard(boardId, {
      mapped_category: mappedCategory,
    })

    const updated = res?.board
    if (updated) {
      boards.value = boards.value.map(b => (Number(b.id) === Number(boardId) ? updated : b))
    }

    return updated
  }

  async function triggerBoardSync(boardId) {
    syncingBoardId.value = Number(boardId)
    try {
      return await visualIngredientApi.syncBoard(boardId)
    }
    finally {
      syncingBoardId.value = null
    }
  }

  async function runTopicDiscovery({ page = 1, append = false } = {}) {
    if (!discoverForm.query.trim())
      return { addedCount: 0, page: 1 }

    const targetPage = Math.max(1, Math.min(10, Number(page) || 1))
    if (append) {
      discoverLoadingMore.value = true
    }
    else {
      discovering.value = true
      selectedDiscoverUrls.value = []
      discoverHistorySnapshot.value = null
    }

    try {
      const res = await visualIngredientApi.searchTopic({
        query: discoverForm.query.trim(),
        ingredient_category: discoverForm.ingredient_category,
        site_filter: discoverForm.site_filter || null,
        limit: Number(discoverForm.limit) || 24,
        page: targetPage,
      })

      const incoming = Array.isArray(res?.items) ? res.items : []

      discoverMeta.value = res
      discoverPage.value = Number(res?.page || targetPage)
      discoverHasMore.value = Boolean(res?.has_more)

      if (append) {
        const seen = new Set(discoverItems.value.map(i => i.image_url))
        const uniqueNew = incoming.filter(i => i?.image_url && !seen.has(i.image_url))

        discoverItems.value = [...discoverItems.value, ...uniqueNew]

        return { addedCount: uniqueNew.length, page: discoverPage.value }
      }

      discoverItems.value = incoming
      activeArea.value = 'discover'

      return { addedCount: incoming.length, page: discoverPage.value }
    }
    finally {
      discovering.value = false
      discoverLoadingMore.value = false
    }
  }

  async function runSimilarDiscovery({ referenceId = null, imageUrl = null, titleHint = '', category = 'decoration_motif' }) {
    if (discoverMeta.value?.mode === 'topic_search' && discoverItems.value.length > 0) {
      discoverHistorySnapshot.value = {
        meta: discoverMeta.value,
        items: [...discoverItems.value],
        page: discoverPage.value,
        hasMore: discoverHasMore.value,
        selectedUrls: [...selectedDiscoverUrls.value],
      }
    }

    discovering.value = true
    selectedDiscoverUrls.value = []
    activeArea.value = 'discover'
    discoverForm.ingredient_category = category || 'decoration_motif'
    discoverPage.value = 1
    discoverHasMore.value = false
    try {
      const cleanHint = typeof titleHint === 'string' ? titleHint.trim().slice(0, 240) : ''

      const res = await visualIngredientApi.searchSimilar({
        visual_reference_id: referenceId || undefined,
        image_url: imageUrl || undefined,
        query_hint: cleanHint || undefined,
        ingredient_category: discoverForm.ingredient_category,
        limit: Number(discoverForm.limit) || 24,
      })

      discoverMeta.value = res
      discoverItems.value = Array.isArray(res?.items) ? res.items : []

      return res
    }
    finally {
      discovering.value = false
    }
  }

  function restorePreviousDiscovery() {
    const snap = discoverHistorySnapshot.value
    if (!snap)
      return false

    discoverMeta.value = snap.meta
    discoverItems.value = snap.items
    discoverPage.value = snap.page
    discoverHasMore.value = snap.hasMore
    selectedDiscoverUrls.value = snap.selectedUrls
    discoverHistorySnapshot.value = null

    return true
  }

  async function importChosenDiscoverItems(itemsToImport, targetCategory = null) {
    const category = targetCategory || discoverForm.ingredient_category || 'decoration_motif'

    importingDiscover.value = true
    try {
      const summary = await visualIngredientApi.importSelected({
        ingredient_category: category,
        items: itemsToImport,
      })

      const savedUrls = new Set(itemsToImport.map(i => i.image_url))

      discoverItems.value = discoverItems.value.map(item => (
        savedUrls.has(item.image_url) ? { ...item, already_saved: true } : item
      ))
      boardPins.value = boardPins.value.map(pin => (
        savedUrls.has(pin.image_url) ? { ...pin, already_saved: true } : pin
      ))
      selectedDiscoverUrls.value = []
      await fetchLibrary(1)

      return summary
    }
    finally {
      importingDiscover.value = false
    }
  }

  return {
    activeArea,
    loadingLibrary,
    uploadingPaste,
    items,
    selectedIds,
    webSearchConfigured,
    categoryCounts,
    pagination,
    filters,
    loadingPinterest,
    loadingBoardPins,
    syncingBoardId,
    pinterestStatus,
    boards,
    activeBoardId,
    activeBoard,
    boardPins,
    boardPinsBookmark,
    discovering,
    discoverLoadingMore,
    importingDiscover,
    discoverForm,
    discoverMeta,
    discoverItems,
    discoverPage,
    discoverHasMore,
    discoverHistorySnapshot,
    selectedDiscoverUrls,
    targetPasteCategory,
    fetchLibrary,
    uploadFilesToCategory,
    createPalette,
    updatePalette,
    updateIngredient,
    revokeIngredient,
    batchAnalyzeSelected,
    loadPinterestWorkspace,
    selectBoard,
    updateBoardMapping,
    triggerBoardSync,
    runTopicDiscovery,
    runSimilarDiscovery,
    restorePreviousDiscovery,
    importChosenDiscoverItems,
  }
})
