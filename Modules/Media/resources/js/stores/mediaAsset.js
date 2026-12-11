/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia store quản lý thư viện Media (Single Source of Truth)
 * làm trung gian giao tiếp đa vùng cho trang Media và các picker nhúng.
 * =====================================================================
 * - Shared state : items, total, folders, slots, stats, loading, filters,
 *                  pagination, viewMode, isDetailOpen, selectedId, selectedIds,
 *                  uploading, uploadingFiles, aiGenerateDialog.
 * - Getters      : itemCount, hasActiveFilters, totalAssets, folderTree,
 *                  isTrashMode, activeQuickFilter, sortKey, quickFilters,
 *                  footerStats, selectedAsset, selectedIndex, canSelectPrev,
 *                  canSelectNext, selectedIdSet, selectedCount, selectedAssets,
 *                  selectedAssetsSizeBytes, selectedSizeBytes, allPageSelected,
 *                  somePageSelected, slotInfo.
 * - Actions      : initWorkspace, refresh, setFilter, clearFilters, setQuickFilter,
 *                  toggleFolderFilter, setSort, setPage, setPerPage, setViewMode,
 *                  setDetailOpen, selectAsset, stepSelectedAsset, toggleSelectId,
 *                  clearSelectionId, toggleSelectAllOnPage, clearSelection,
 *                  openAiGenerateDialog, closeAiGenerateDialog, prependUploaded,
 *                  syncViewAfterUpload, upload, uploadMany, remove, loadFolders,
 *                  loadStats, bulkMoveFolder, bulkMoveFolderSelected,
 *                  bulkDeleteSelected, bulkRestoreSelected, bulkForceDeleteSelected,
 *                  syncPaginationAfterRemoval, handleDetailAssetUpdated,
 *                  handleDetailAssetRemoved, deleteAsset, restoreAsset,
 *                  forceDeleteAsset, updateAsset, loadSlots, attach, detach.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : không (Pinia store global 'mediaAsset').
 * - OUTPUT: state, getters và actions một chiều cho MediaLibraryWorkspace,
 *           MediaNavSidebar, MediaDetailSidebar, MediaPickerDialog,
 *           MediaSlotField, MediaGalleryField và MediaUploadZone.
 * =====================================================================
 */
import { defineStore } from 'pinia'
import { mediaApi } from '../services/mediaApi'

const DEFAULT_FILTERS = () => ({
  kind: '',
  visibility: '',
  folder: '',
  'channel_group_id': '', // eslint-disable-line camelcase
  search: '',
  quick: '',      // bộ lọc nhanh cột trái: 'recent'|'shared'|'ai' ('' = tất cả)
  trashed: '',    // '1' = chỉ asset đã xóa (nhóm Thùng rác)
})

const SORT_MAP = {
  newest: ['id', 'desc'],
  oldest: ['id', 'asc'],
  name: ['title', 'asc'],
}

export const useMediaAssetStore = defineStore('mediaAsset', {
  state: () => ({
    items: [],
    total: 0,
    folders: [],
    slots: [],
    stats: {
      totalFiles: 0,
      totalSizeBytes: 0,
      trashedFiles: 0,
      trashedSizeBytes: 0,
    },
    driveQuota: {
      enabled: false,
      connected: false,
      loading: false,
      usageBytes: 0,
      limitBytes: 0,
      remainingBytes: null,
      percentUsed: 0,
      accountEmail: '',
      message: '',
    },
    folderSaving: false,
    folderSyncingPath: '',
    loading: false,
    filters: DEFAULT_FILTERS(),
    pagination: {
      page: 1,
      itemsPerPage: 24,
      sortBy: 'id',
      orderBy: 'desc',
    },

    /* Trạng thái điều phối chung giữa 3 cột trang Quản lý Thư viện Media. */
    viewMode: 'grid',
    isDetailOpen: true,
    selectedId: null,
    selectedIds: [],
    uploading: false,
    uploadingFiles: [],
    aiGenerateDialog: {
      open: false,
      initialPrompt: '',
      initialStyle: '',
      initialAspectRatio: '',
    },
  }),

  getters: {
    /* Số asset đang hiển thị trên trang. */
    itemCount: state => state.items.length,

    /* Có filter nào đang áp dụng không. */
    hasActiveFilters: state =>
      Object.values(state.filters).some(v => v !== '' && v !== null),

    /* Đang ở chế độ xem Thùng rác hay không. */
    isTrashMode: state => state.filters.trashed === '1',

    /* Mã bộ lọc nhanh đang active ở cột trái ('all'|'recent'|'shared'|'ai'|'trash'). */
    activeQuickFilter: state => {
      if (state.filters.trashed === '1')
        return 'trash'

      return state.filters.quick || 'all'
    },

    /* Khóa sắp xếp hiển thị trên toolbar ('newest'|'oldest'|'name'). */
    sortKey: state => {
      if (state.pagination.sortBy === 'title')
        return 'name'
      if (state.pagination.sortBy === 'id' && state.pagination.orderBy === 'asc')
        return 'oldest'

      return 'newest'
    },

    /* Danh sách bộ lọc nhanh cột trái kèm bộ đếm từ store.stats & store.total. */
    quickFilters: state => [
      { id: 'all', name: 'Tất cả tệp tin', icon: 'tabler-folders', count: state.stats.totalFiles || state.total },
      { id: 'recent', name: 'Gần đây', icon: 'tabler-clock', count: null },
      { id: 'shared', name: 'Đã chia sẻ', icon: 'tabler-share', count: null },
      { id: 'ai', name: 'Ảnh AI', icon: 'tabler-wand', count: null },
      { id: 'trash', name: 'Thùng rác', icon: 'tabler-trash', count: state.stats.trashedFiles > 0 ? state.stats.trashedFiles : null },
    ],

    /* Khối thống kê dung lượng ở đáy cột trái (toàn thư viện hoặc thùng rác). */
    footerStats: state => (
      state.filters.trashed === '1'
        ? {
          label: 'Dung lượng thùng rác',
          sizeBytes: state.stats.trashedSizeBytes,
          filesCount: state.stats.trashedFiles,
        }
        : {
          label: 'Dung lượng thư viện',
          sizeBytes: state.stats.totalSizeBytes,
          filesCount: state.stats.totalFiles,
        }
    ),

    /* Tổng số asset hiện có (không tính thùng rác) — chip "Tất cả tệp tin". */
    totalAssets: state => {
      const keep = state.items.length

      return state.filters.trashed ? keep : state.total
    },

    /* Asset đang chọn xem chi tiết ở cột phải. */
    selectedAsset: state => (
      state.selectedId === null
        ? null
        : (state.items.find(i => i.id === state.selectedId) || null)
    ),

    /* Vị trí của asset đang xem trong danh sách trang hiện tại. */
    selectedIndex: state => (
      state.selectedId === null
        ? -1
        : state.items.findIndex(i => i.id === state.selectedId)
    ),

    /* Có thể chuyển sang tệp trước / sau ở panel chi tiết hay không. */
    canSelectPrev() {
      return this.items.length > 1 && this.selectedIndex >= 0
    },

    canSelectNext() {
      return this.items.length > 1 && this.selectedIndex >= 0
    },

    /* Tập Set các ID đang tick checkbox để tra cứu O(1). */
    selectedIdSet: state => new Set(state.selectedIds),

    /* Số lượng tệp đang được tick checkbox. */
    selectedCount: state => state.selectedIds.length,

    /* Danh sách asset đang được tick trên trang hiện tại. */
    selectedAssets() {
      const set = this.selectedIdSet

      return this.items.filter(i => set.has(i.id))
    },

    /* Tổng dung lượng (bytes) của các asset đang tick trên trang hiện tại. */
    selectedAssetsSizeBytes() {
      return this.selectedAssets.reduce((sum, a) => sum + (Number(a.size) || 0), 0)
    },

    /* Đã chọn toàn bộ / một phần các tệp trên trang hiện tại. */
    allPageSelected() {
      const set = this.selectedIdSet

      return this.items.length > 0 && this.items.every(i => set.has(i.id))
    },

    somePageSelected() {
      const set = this.selectedIdSet

      return this.items.some(i => set.has(i.id)) && !this.allPageSelected
    },

    /* Cây thư mục cho cột trái trang media — dựng từ API folders [{name,count}]
     * (hỗ trợ nhiều cấp phân tách bởi '/', tự tạo node cha ảo nếu thiếu prefix). */
    folderTree: state => {
      const flat = state.folders || []
      const map = new Map()
      const roots = []

      const ensureNode = (fullPath, count = 0, synthetic = true, meta = null) => {
        if (map.has(fullPath)) {
          const existing = map.get(fullPath)
          if (!synthetic) {
            existing.count = Number(count) || 0
            existing.synthetic = false
            if (meta) {
              existing.folderId = meta.id ?? existing.folderId ?? null
              existing.googleDriveFolderId = meta.google_drive_folder_id ?? null
              existing.googleDriveFolderName = meta.google_drive_folder_name ?? null
              existing.isCustomDriveFolder = Boolean(meta.is_custom_drive_folder)
            }
          }

          return existing
        }

        const node = {
          id: fullPath,
          folderId: meta?.id ?? null,
          name: fullPath.split('/').pop(),
          count: Number(count) || 0,
          synthetic,
          expanded: false,
          googleDriveFolderId: meta?.google_drive_folder_id ?? null,
          googleDriveFolderName: meta?.google_drive_folder_name ?? null,
          isCustomDriveFolder: Boolean(meta?.is_custom_drive_folder),
        }

        map.set(fullPath, node)

        return node
      }

      // Pass 1: nạp mọi node thực từ API (hỗ trợ cả path nhiều dấu '/').
      for (const f of flat) {
        const normalized = String(f?.name || '')
          .split('/')
          .map(s => s.trim())
          .filter(Boolean)
          .join('/')

        if (!normalized)
          continue

        ensureNode(normalized, f.count, false, f)
      }

      // Pass 2: bổ sung các cấp cha ảo còn thiếu nếu API/state chưa trả về prefix cha.
      for (const path of [...map.keys()]) {
        const segments = path.split('/')
        for (let i = 1; i < segments.length; i++) {
          ensureNode(segments.slice(0, i).join('/'), 0, true)
        }
      }

      // Pass 3: nối quan hệ cha-con theo từng cấp.
      for (const [path, node] of map.entries()) {
        const slash = path.lastIndexOf('/')
        if (slash > 0) {
          const parent = map.get(path.slice(0, slash))
          if (parent) {
            ;(parent.children ||= []).push(node)
            continue
          }
        }
        roots.push(node)
      }

      // Pass 4: sắp xếp và tính tổng count cho node cha ảo thuần FE (node thực giữ count từ server).
      const finalizeCounts = nodes => nodes.reduce((sum, node) => {
        if (node.children?.length) {
          node.children.sort((a, b) => a.id.localeCompare(b.id))

          const childSum = finalizeCounts(node.children)
          if (node.synthetic)
            node.count = childSum
        }

        return sum + (Number(node.count) || 0)
      }, 0)

      roots.sort((a, b) => a.id.localeCompare(b.id))
      finalizeCounts(roots)

      return roots
    },

    /* Tổng dung lượng các item truyền vào (bytes) — giữ tương thích ngược. */
    selectedSizeBytes: () => (items = []) =>
      items.reduce((sum, a) => sum + (Number(a.size) || 0), 0),

    /* Slot metadata theo tên (helper cho MediaSlotField). */
    slotInfo: state => slot =>
      state.slots.find(s => s.slot === slot) || null,
  },

  actions: {
    /**
     * CHỨC NĂNG: Đồng bộ `selectedId` khớp với danh sách `items` trang hiện tại.
     * INPUT: không. OUTPUT: void.
     */
    syncSelectedAssetWithItems() {
      if (!this.items.length) {
        this.selectedId = null

        return
      }

      const exists = this.selectedId !== null && this.items.some(i => i.id === this.selectedId)
      if (!exists)
        this.selectedId = this.items[0].id
    },

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo sạch trạng thái workspace cho trang Quản lý Media,
     * cô lập hoàn toàn khỏi bộ lọc mà `MediaPickerDialog` có thể đã dùng trước đó.
     * =====================================================================
     * INPUT: { itemsPerPage?: number }.
     * OUTPUT: Promise<void>.
     * SIDE EFFECT: reset filters/pagination/selection và nạp song song assets, folders, slots, stats.
     * =====================================================================
     */
    async initWorkspace({ itemsPerPage = 18 } = {}) {
      this.filters = DEFAULT_FILTERS()
      this.pagination = {
        page: 1,
        itemsPerPage,
        sortBy: 'id',
        orderBy: 'desc',
      }
      this.selectedIds = []
      this.selectedId = null
      this.isDetailOpen = true
      this.closeAiGenerateDialog()

      await Promise.all([
        this.refresh(),
        this.loadFolders(),
        this.loadSlots(),
        this.loadStats(),
        this.loadDriveQuota().catch(() => {}),
      ])
    },

    /* Nạp danh sách asset theo filters + pagination hiện tại. */
    async refresh() {
      this.loading = true
      try {
        const params = {
          ...Object.fromEntries(
            Object.entries(this.filters).filter(([, v]) => v !== '' && v !== null),
          ),
          ...this.pagination,
        }

        const res = await mediaApi.assets(params)

        // $api unwrap data -> data.items + itemsLength ở cùng cấp.
        this.items = res.items || []
        this.total = res.itemsLength || 0
        this.syncSelectedAssetWithItems()
      } finally {
        this.loading = false
      }
    },

    /* Đổi 1 filter (reset page=1) rồi refresh. */
    setFilter(key, value) {
      this.filters[key] = value
      this.pagination.page = 1

      return this.refresh()
    },

    /* Xóa toàn bộ filter. */
    clearFilters() {
      this.filters = DEFAULT_FILTERS()
      this.pagination.page = 1
      this.selectedIds = []

      return this.refresh()
    },

    /* Chọn bộ lọc nhanh cột trái — 'trash' đi qua trashed riêng, còn lại qua quick. */
    setQuickFilter(id) {
      this.selectedIds = []
      this.filters.quick = (id === 'all' || id === 'trash') ? '' : id
      this.filters.trashed = id === 'trash' ? '1' : ''
      this.pagination.page = 1

      return this.refresh()
    },

    /**
     * CHỨC NĂNG: Chọn hoặc bỏ lọc theo thư mục ở cột trái (click lần 2 = bỏ lọc).
     * INPUT: folderId (string). OUTPUT: Promise<void>.
     */
    toggleFolderFilter(folderId) {
      const normalized = folderId || ''
      const nextFolder = !normalized || this.filters.folder === normalized ? '' : normalized

      this.selectedIds = []
      this.filters.folder = nextFolder
      this.pagination.page = 1

      return this.refresh()
    },

    /**
     * CHỨC NĂNG: Đổi kiểu sắp xếp trên toolbar ('newest'|'oldest'|'name').
     * INPUT: sortKey (string). OUTPUT: Promise<void>.
     */
    setSort(sortKey) {
      const [sortBy, orderBy] = SORT_MAP[sortKey] || SORT_MAP.newest

      this.pagination.sortBy = sortBy
      this.pagination.orderBy = orderBy
      this.pagination.page = 1

      return this.refresh()
    },

    /* Đổi trang. */
    setPage(page) {
      this.pagination.page = page

      return this.refresh()
    },

    /* Đổi itemsPerPage. */
    setPerPage(n) {
      this.pagination.itemsPerPage = n
      this.pagination.page = 1

      return this.refresh()
    },

    /**
     * CHỨC NĂNG: Chuyển chế độ hiển thị cột giữa ('grid'|'list').
     * INPUT: mode (string). OUTPUT: void.
     */
    setViewMode(mode) {
      this.viewMode = mode === 'list' ? 'list' : 'grid'
    },

    /**
     * CHỨC NĂNG: Đóng hoặc mở cột chi tiết bên phải.
     * INPUT: open (boolean). OUTPUT: void.
     */
    setDetailOpen(open) {
      this.isDetailOpen = Boolean(open)
    },

    /**
     * CHỨC NĂNG: Chọn 1 asset để xem ở cột chi tiết bên phải.
     * INPUT: assetOrId (Object|number|null), opts ({ openDetail?: boolean }). OUTPUT: void.
     */
    selectAsset(assetOrId, { openDetail = true } = {}) {
      this.selectedId = typeof assetOrId === 'object' ? (assetOrId?.id ?? null) : (assetOrId ?? null)
      if (openDetail && this.selectedId !== null)
        this.isDetailOpen = true
    },

    /**
     * CHỨC NĂNG: Chuyển chọn sang tệp trước (-1) hoặc tệp sau (+1) trên trang hiện tại.
     * INPUT: offset (number). OUTPUT: void.
     */
    stepSelectedAsset(offset) {
      const len = this.items.length
      if (len <= 1)
        return

      const cur = this.selectedIndex >= 0 ? this.selectedIndex : 0

      this.selectedId = this.items[(cur + offset + len) % len].id
    },

    /**
     * CHỨC NĂNG: Bật/tắt chọn checkbox 1 asset trong danh sách đa chọn.
     * INPUT: id (number). OUTPUT: void.
     */
    toggleSelectId(id) {
      if (this.selectedIds.includes(id))
        this.selectedIds = this.selectedIds.filter(item => item !== id)
      else
        this.selectedIds = [...this.selectedIds, id]
    },

    /**
     * CHỨC NĂNG: Gỡ 1 ID khỏi danh sách checkbox đa chọn (sau khi xóa/khôi phục lẻ).
     * INPUT: id (number). OUTPUT: void.
     */
    clearSelectionId(id) {
      if (!this.selectedIds.includes(id))
        return

      this.selectedIds = this.selectedIds.filter(item => item !== id)
    },

    /**
     * CHỨC NĂNG: Chọn hoặc bỏ chọn toàn bộ asset trên trang hiện tại.
     * INPUT: không. OUTPUT: void.
     */
    toggleSelectAllOnPage() {
      const next = new Set(this.selectedIds)
      if (this.allPageSelected) {
        for (const item of this.items)
          next.delete(item.id)
      } else {
        for (const item of this.items)
          next.add(item.id)
      }
      this.selectedIds = [...next]
    },

    /**
     * CHỨC NĂNG: Bỏ chọn toàn bộ checkbox đa chọn.
     * INPUT: không. OUTPUT: void.
     */
    clearSelection() {
      this.selectedIds = []
    },

    /**
     * CHỨC NĂNG: Mở dialog Tạo ảnh bằng AI (có thể truyền sẵn prompt/style/aspectRatio).
     * INPUT: prefill ({ prompt?, style?, aspectRatio? }). OUTPUT: void.
     */
    openAiGenerateDialog(prefill = {}) {
      this.aiGenerateDialog = {
        open: true,
        initialPrompt: prefill?.prompt || '',
        initialStyle: prefill?.style || '',
        initialAspectRatio: prefill?.aspectRatio || '',
      }
    },

    /**
     * CHỨC NĂNG: Đóng dialog Tạo ảnh bằng AI và dọn dữ liệu prefill.
     * INPUT: không. OUTPUT: void.
     */
    closeAiGenerateDialog() {
      this.aiGenerateDialog = {
        open: false,
        initialPrompt: '',
        initialStyle: '',
        initialAspectRatio: '',
      }
    },

    /* Đưa asset mới upload (hoặc vừa dedupe) lên đầu danh sách cột giữa. */
    prependUploaded(uploadedAssets) {
      const list = Array.isArray(uploadedAssets) ? uploadedAssets : [uploadedAssets]
      const limit = Number(this.pagination.itemsPerPage) || 0

      // Duyệt ngược để phần tử đầu mảng upload đứng ở vị trí 0.
      for (const asset of [...list].reverse()) {
        if (!asset?.id)
          continue

        const idx = this.items.findIndex(i => i.id === asset.id)
        if (idx >= 0) {
          this.items.splice(idx, 1)
        } else {
          this.total++
        }

        this.items.unshift(asset)
      }

      if (limit > 0 && this.items.length > limit)
        this.items.length = limit
    },

    /**
     * =====================================================================
     * CHỨC NĂNG: Đảm bảo bộ lọc & trang hiện tại cho phép asset vừa tải lên
     * hiển thị ở đầu cột giữa, đồng thời chọn xem chi tiết ngay lập tức.
     * =====================================================================
     * INPUT: uploaded (Array<MediaAsset>).
     * OUTPUT: Promise<void>.
     * SIDE EFFECT: reset các filter không tương thích nếu cần, prepend items,
     *              dọn `uploadingFiles` và mở panel chi tiết.
     * =====================================================================
     */
    async syncViewAfterUpload(uploaded) {
      if (!uploaded?.length) {
        this.uploadingFiles = []

        return
      }

      const hasOnlyAiAssets = uploaded.every(a => Boolean(a?.ai_generation))
      const quick = this.activeQuickFilter

      const incompatQuick = quick === 'trash'
        || quick === 'shared'
        || (quick === 'ai' && !hasOnlyAiAssets)

      const incompatKind = Boolean(this.filters.kind && uploaded.some(a => a.kind !== this.filters.kind))
      const incompatFolder = Boolean(this.filters.folder && uploaded.every(a => a.folder !== this.filters.folder))

      const needsReset = incompatQuick
        || Boolean(this.filters.search)
        || incompatKind
        || this.sortKey !== 'newest'
        || this.pagination.page !== 1
        || incompatFolder

      if (needsReset) {
        if (incompatQuick) {
          this.filters.quick = ''
          this.filters.trashed = ''
        }
        if (this.filters.search)
          this.filters.search = ''
        if (incompatKind)
          this.filters.kind = ''
        if (this.sortKey !== 'newest') {
          this.pagination.sortBy = 'id'
          this.pagination.orderBy = 'desc'
        }
        if (incompatFolder)
          this.filters.folder = ''
        this.pagination.page = 1
        await this.refresh()
      }

      // Hoán đổi đồng thời card loading -> card asset thật trong 1 tick render.
      this.prependUploaded(uploaded)
      this.uploadingFiles = []
      this.selectAsset(uploaded[0], { openDetail: true })
    },

    /* Upload 1 file; mặc định đưa ngay vào đầu danh sách items (có thể trì hoãn qua prepend=false). */
    async upload(file, options = {}, { prepend = true } = {}) {
      const asset = await mediaApi.upload(file, options)

      if (prepend)
        this.prependUploaded(asset)

      return asset
    },

    /* Upload nhiều file -> mặc định đưa vào đầu danh sách items (có thể trì hoãn qua prepend=false). */
    async uploadMany(files, options = {}, { prepend = true } = {}) {
      const assets = await mediaApi.uploadMany(files, options)

      if (prepend)
        this.prependUploaded(assets)

      return assets
    },

    /* Xóa asset khỏi items sau DELETE. */
    remove(id) {
      const idx = this.items.findIndex(i => i.id === id)

      if (idx >= 0) {
        this.items.splice(idx, 1)
        this.total = Math.max(0, this.total - 1)
      }
      this.syncSelectedAssetWithItems()
    },

    /* Nạp danh sách folder distinct kèm số asset — API trả [{name,count}]. */
    async loadFolders() {
      this.folders = await mediaApi.folders()
    },

    /* Nạp thống kê tổng số tệp & dung lượng toàn thư viện (active + trash). */
    async loadStats() {
      const data = await mediaApi.stats()

      this.stats = {
        totalFiles: Number(data?.total_files) || 0,
        totalSizeBytes: Number(data?.total_size_bytes) || 0,
        trashedFiles: Number(data?.trashed_files) || 0,
        trashedSizeBytes: Number(data?.trashed_size_bytes) || 0,
      }
    },

    /* Nạp dung lượng ổ đĩa Google Drive (đã dùng / tổng / còn lại / %) có cache backend. */
    async loadDriveQuota(forceRefresh = false) {
      this.driveQuota.loading = true
      try {
        const data = await mediaApi.googleDriveQuota(forceRefresh ? { refresh: 1 } : {})

        this.driveQuota = {
          enabled: Boolean(data?.enabled),
          connected: Boolean(data?.connected),
          loading: false,
          usageBytes: Number(data?.usage_bytes) || 0,
          limitBytes: Number(data?.limit_bytes) || 0,
          remainingBytes: data?.remaining_bytes !== null && data?.remaining_bytes !== undefined
            ? Number(data.remaining_bytes)
            : null,
          percentUsed: Number(data?.percent_used) || 0,
          accountEmail: data?.account_email || '',
          message: data?.message || '',
        }

        return this.driveQuota
      } catch {
        this.driveQuota.loading = false

        return this.driveQuota
      }
    },

    /* Tạo thư mục mới (tự tạo trên Google Drive nếu không nhập Folder ID riêng). */
    async createFolder(payload) {
      this.folderSaving = true
      try {
        const res = await mediaApi.createFolder(payload)
        if (Array.isArray(res?.folders))
          this.folders = res.folders
        else
          await this.loadFolders()

        return res
      } finally {
        this.folderSaving = false
      }
    },

    /* Gắn / đổi / gỡ Google Drive Folder ID riêng cho một thư mục. */
    async updateFolder(payload) {
      this.folderSaving = true
      try {
        const res = await mediaApi.updateFolder(payload)
        if (Array.isArray(res?.folders))
          this.folders = res.folders
        else
          await this.loadFolders()

        return res
      } finally {
        this.folderSaving = false
      }
    },

    /* Xóa thư mục theo chế độ an toàn và làm mới cây thư mục + lưới tài sản. */
    async deleteFolder(payload) {
      this.folderSaving = true
      try {
        const res = await mediaApi.deleteFolder(payload)
        if (Array.isArray(res?.folders))
          this.folders = res.folders
        else
          await this.loadFolders()

        if (res?.stats) {
          this.stats = {
            totalFiles: Number(res.stats.total_files) || 0,
            totalSizeBytes: Number(res.stats.total_size_bytes) || 0,
            trashedFiles: Number(res.stats.trashed_files) || 0,
            trashedSizeBytes: Number(res.stats.trashed_size_bytes) || 0,
          }
        }

        const deletedPath = String(payload?.path || '')
        if (this.filters.folder === deletedPath || this.filters.folder.startsWith(`${deletedPath}/`))
          this.filters.folder = ''

        await this.refresh()

        return res
      } finally {
        this.folderSaving = false
      }
    },

    /* Đồng bộ ngay các tệp của một thư mục lên Google Drive và cập nhật lại quota. */
    async syncFolderToDrive(path, force = false) {
      this.folderSyncingPath = path
      try {
        const res = await mediaApi.syncFolderDrive({ path, force })

        await this.loadDriveQuota(true).catch(() => {})

        return res
      } finally {
        this.folderSyncingPath = ''
      }
    },

    /**
     * CHỨC NĂNG: Đồng bộ phân trang (lùi trang nếu trang hiện tại rỗng) + làm mới folders/stats sau khi xóa/khôi phục.
     * INPUT: không. OUTPUT: Promise<void>.
     */
    async syncPaginationAfterRemoval() {
      if (!this.items.length && this.pagination.page > 1)
        this.pagination.page -= 1

      await Promise.all([this.refresh(), this.loadFolders(), this.loadStats()])
    },

    /**
     * CHỨC NĂNG: Đồng bộ cây thư mục & thống kê sau khi cột phải cập nhật metadata asset.
     * INPUT: updatedAsset (Object|null). OUTPUT: Promise<void>.
     */
    async handleDetailAssetUpdated(updatedAsset) {
      if (updatedAsset?.id)
        this.selectedId = updatedAsset.id

      await Promise.all([this.loadFolders(), this.loadStats()])
    },

    /**
     * CHỨC NĂNG: Dọn selection và nạp lại danh sách sau khi cột phải xóa/khôi phục asset.
     * INPUT: assetId (number|null). OUTPUT: Promise<void>.
     */
    async handleDetailAssetRemoved(assetId) {
      if (assetId)
        this.clearSelectionId(assetId)

      await this.syncPaginationAfterRemoval()
    },

    /* Chuyển hàng loạt asset sang thư mục đích rồi làm mới lưới/thư mục. */
    async bulkMoveFolder(ids, folder) {
      const res = await mediaApi.bulkMoveFolder(ids, folder)

      await Promise.all([this.refresh(), this.loadFolders()])

      return res
    },

    /**
     * CHỨC NĂNG: Chuyển toàn bộ các asset đang tick sang thư mục mới và dọn selection.
     * INPUT: folder (string). OUTPUT: Promise<Object|null>.
     */
    async bulkMoveFolderSelected(folder) {
      if (!this.selectedIds.length)
        return null

      const res = await this.bulkMoveFolder([...this.selectedIds], folder)

      this.clearSelection()
      await this.loadStats()

      return res
    },

    /**
     * CHỨC NĂNG: Thực thi xóa mềm / khôi phục / xóa vĩnh viễn hàng loạt cho `selectedIds`.
     * INPUT: mode ('delete'|'restore'|'forceDelete'). OUTPUT: Promise<number> số tệp đã xử lý.
     */
    async runBulkSelectedAction(mode) {
      const isTrash = this.isTrashMode
      const requireTrash = mode !== 'delete'

      if (!this.selectedIds.length || isTrash !== requireTrash)
        return 0

      const ids = [...this.selectedIds]

      const mutate = mode === 'delete'
        ? id => this.deleteAsset(id)
        : (mode === 'restore' ? id => this.restoreAsset(id) : id => this.forceDeleteAsset(id))

      await Promise.all(ids.map(mutate))
      this.clearSelection()
      await this.syncPaginationAfterRemoval()
      this.selectedId = this.items[0]?.id ?? null

      return ids.length
    },

    /* Xóa mềm asset trên server rồi gỡ khỏi items. */
    async deleteAsset(id) {
      await mediaApi.deleteAsset(id)
      if (this.filters.trashed) {
        await this.refresh()
      } else {
        this.remove(id)
      }
    },

    /* Khôi phục asset từ thùng rác (gỡ khỏi danh sách thùng rác nếu đang xem trash). */
    async restoreAsset(id) {
      const asset = await mediaApi.restoreAsset(id)
      if (this.filters.trashed) {
        this.remove(id)
      }

      return asset
    },

    /* Xóa vĩnh viễn asset (DB + file vật lý) rồi gỡ khỏi danh sách. */
    async forceDeleteAsset(id) {
      const res = await mediaApi.forceDeleteAsset(id)

      this.remove(id)

      return res
    },

    /* Cập nhật metadata asset (title/alt_text/folder/visibility) rồi sửa in-place. */
    async updateAsset(id, payload) {
      const asset = await mediaApi.updateAsset(id, payload)
      const idx = this.items.findIndex(i => i.id === asset.id)
      if (idx >= 0) {
        this.items.splice(idx, 1, asset)
      }

      return asset
    },

    /* Nạp metadata slot registry. */
    async loadSlots() {
      this.slots = await mediaApi.slots()
    },

    /* Gán media vào model. */
    async attach(payload) {
      return await mediaApi.attach(payload)
    },

    /* Gỡ media khỏi model. */
    async detach(payload) {
      return await mediaApi.detach(payload)
    },
  },
})
