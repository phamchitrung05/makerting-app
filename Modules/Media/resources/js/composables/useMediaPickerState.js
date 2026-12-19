/**
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý trạng thái & luồng chọn cho MediaPickerDialog.
 * =====================================================================
 * Đóng gói state mở/đóng, chọn đơn/đa tệp, lọc thư mục/tìm kiếm/loại,
 * cache asset đã chọn qua nhiều trang, điều khiển sidebar chi tiết và
 * đồng bộ kết quả sau khi tải lên / tạo ảnh AI.
 *
 * INPUT: `{ props, emit, onSyncScrollbars }`
 * OUTPUT: refs, computed, handlers (open, close, toggle, confirm, ...).
 * =====================================================================
 */
import { computed, ref, watch } from 'vue'
import { useMediaAssetStore } from '../stores/mediaAsset'

export function useMediaPickerState({ props, emit, onSyncScrollbars }) {
  const store = useMediaAssetStore()

  const dialog = ref(false)
  const activeTab = ref('library')
  const search = ref('')
  const kindFilter = ref('')
  const folderFilter = ref('')
  const selected = ref(new Set())
  const selectedAssetCache = ref(new Map())
  const inspectedAsset = ref(null)
  const expandedFolders = ref({})
  const isRightSidebarOpen = ref(true)
  const isAiDialogOpen = ref(false)
  const aiInitialPrompt = ref('')
  const aiInitialStyle = ref('')
  const aiInitialAspectRatio = ref('')

  let openSeq = 0
  let userModifiedSelection = false

  function readInitialIds() {
    const raw = Array.isArray(props.modelValue)
      ? props.modelValue
      : (props.modelValue ? [props.modelValue] : [])

    return raw
      .map(id => Number(id))
      .filter(id => Number.isInteger(id) && id > 0)
  }

  const effectiveMax = computed(() => {
    if (props.maxItems !== null)
      return props.maxItems

    return props.multiple ? 0 : 1
  })

  const slotInfo = computed(() => (props.slotProp ? store.slotInfo(props.slotProp) : null))

  const allowedKinds = computed(() => {
    if (props.allowedKinds.length)
      return props.allowedKinds
    if (slotInfo.value?.allowedKinds?.length)
      return slotInfo.value.allowedKinds

    return []
  })

  const allowsAiGeneration = computed(() => (
    !allowedKinds.value.length || allowedKinds.value.includes('image')
  ))

  const folderTree = computed(() => store.folderTree || [])

  const headerSubtitle = computed(() => {
    if (slotInfo.value) {
      const maxHint = effectiveMax.value > 0 ? ` — tối đa ${effectiveMax.value} tệp` : ''

      return `Slot "${props.slotProp}" (${slotInfo.value.label})${maxHint}`
    }

    return 'Chọn tài nguyên từ thư viện Media, tải tệp mới lên hoặc tạo ảnh bằng AI.'
  })

  const filteredItems = computed(() => {
    let items = store.items
    if (allowedKinds.value.length)
      items = items.filter(i => allowedKinds.value.includes(i.kind))
    if (kindFilter.value)
      items = items.filter(i => i.kind === kindFilter.value)

    return items
  })

  const selectionSummaryText = computed(() => {
    if (selected.value.size === 0)
      return 'Chưa chọn tệp nào'

    if (effectiveMax.value > 0)
      return `Đã chọn ${selected.value.size}/${effectiveMax.value} tệp`

    return `Đã chọn ${selected.value.size} tệp`
  })

  const inspectedIndex = computed(() => {
    if (!inspectedAsset.value)
      return -1

    return filteredItems.value.findIndex(item => item.id === inspectedAsset.value.id)
  })

  const canInspectPrev = computed(() => filteredItems.value.length > 1 && inspectedIndex.value >= 0)
  const canInspectNext = computed(() => filteredItems.value.length > 1 && inspectedIndex.value >= 0)

  const page = computed({
    get: () => store.pagination.page,
    set: val => store.setPage(val),
  })

  watch(dialog, async isOpen => {
    if (!isOpen)
      return

    const seq = ++openSeq

    userModifiedSelection = false

    if (!allowsAiGeneration.value && activeTab.value === 'ai')
      activeTab.value = 'library'

    // Khởi tạo selected ngay trước khi await API để không ghi đè cú click đầu tiên của người dùng
    // nếu lưới đã có sẵn items từ Pinia store trong lúc refresh() đang chạy nền.
    const initialIds = readInitialIds()

    selected.value = new Set(initialIds)
    selectedAssetCache.value = new Map()
    for (const item of store.items) {
      if (selected.value.has(item.id))
        selectedAssetCache.value.set(item.id, item)
    }

    const initialFirstId = initialIds[0]
    if (initialFirstId)
      inspectedAsset.value = selectedAssetCache.value.get(initialFirstId) || store.items.find(i => i.id === initialFirstId) || null
    else
      inspectedAsset.value = store.items[0] || null

    isRightSidebarOpen.value = true

    store.filters.quick = ''
    store.filters.trashed = ''
    store.filters.folder = ''
    store.filters.search = ''
    store.filters.kind = allowedKinds.value.length === 1 ? allowedKinds.value[0] : ''
    store.pagination.page = 1

    await Promise.all([
      store.refresh(),
      store.loadFolders(),
      store.loadSlots(),
      store.loadStats(),
    ])

    if (!dialog.value || seq !== openSeq)
      return

    for (const item of store.items) {
      if (selected.value.has(item.id))
        selectedAssetCache.value.set(item.id, item)
    }

    if (!userModifiedSelection) {
      const firstSelectedId = initialIds[0]
      if (firstSelectedId)
        inspectedAsset.value = selectedAssetCache.value.get(firstSelectedId) || store.items.find(i => i.id === firstSelectedId) || null
      else
        inspectedAsset.value = store.items[0] || null
    }

    onSyncScrollbars?.()
  })

  watch([search, kindFilter, folderFilter], () => {
    if (!dialog.value)
      return

    store.filters.search = search.value
    store.filters.kind = kindFilter.value || (allowedKinds.value.length === 1 ? allowedKinds.value[0] : '')
    store.filters.folder = folderFilter.value
    store.pagination.page = 1
    store.refresh().then(() => onSyncScrollbars?.())
  })

  watch([() => store.items, inspectedAsset], () => {
    onSyncScrollbars?.()
  })

  function open() {
    dialog.value = true
  }

  function close() {
    dialog.value = false
  }

  function resetAfterLeave() {
    if (dialog.value)
      return

    activeTab.value = 'library'
    search.value = ''
    kindFilter.value = ''
    folderFilter.value = ''
    selected.value = new Set()
    selectedAssetCache.value = new Map()
    inspectedAsset.value = null
    isRightSidebarOpen.value = true
    aiInitialPrompt.value = ''
    aiInitialStyle.value = ''
    aiInitialAspectRatio.value = ''
  }

  function selectFolder(node) {
    const nextFolder = node?.id || ''

    folderFilter.value = folderFilter.value === nextFolder && nextFolder !== '' ? '' : nextFolder
  }

  function toggleFolderExpand(node) {
    if (!node?.id)
      return

    expandedFolders.value = {
      ...expandedFolders.value,
      [node.id]: !expandedFolders.value[node.id],
    }
    onSyncScrollbars?.()
  }

  function toggle(asset) {
    userModifiedSelection = true

    const id = asset.id
    const nextSet = new Set(selected.value)

    if (nextSet.has(id)) {
      nextSet.delete(id)
      selectedAssetCache.value.delete(id)
    }
    else {
      if (!props.multiple || effectiveMax.value === 1) {
        nextSet.clear()
        selectedAssetCache.value.clear()
      }
      if (effectiveMax.value > 0 && nextSet.size >= effectiveMax.value)
        return

      nextSet.add(id)
      selectedAssetCache.value.set(id, asset)
    }

    selected.value = nextSet
    inspectedAsset.value = asset
    isRightSidebarOpen.value = true
  }

  function stepInspectedAsset(offset) {
    const len = filteredItems.value.length
    if (len <= 1)
      return

    const cur = inspectedIndex.value >= 0 ? inspectedIndex.value : 0

    inspectedAsset.value = filteredItems.value[(cur + offset + len) % len]
  }

  async function onAssetUpdated(updatedAsset) {
    if (updatedAsset?.id) {
      inspectedAsset.value = updatedAsset
      if (selectedAssetCache.value.has(updatedAsset.id))
        selectedAssetCache.value.set(updatedAsset.id, updatedAsset)
    }

    await Promise.all([store.loadFolders(), store.loadStats()])
  }

  async function onAssetDeleted(deletedId) {
    userModifiedSelection = true
    if (deletedId) {
      const nextSet = new Set(selected.value)

      nextSet.delete(deletedId)
      selected.value = nextSet
      selectedAssetCache.value.delete(deletedId)
    }

    await Promise.all([store.refresh(), store.loadFolders(), store.loadStats()])

    if (!filteredItems.value.length && store.pagination.page > 1) {
      store.pagination.page -= 1
      await store.refresh()
    }

    inspectedAsset.value = filteredItems.value[0] || null
    onSyncScrollbars?.()
  }

  function openBlankAiDialog() {
    aiInitialPrompt.value = ''
    aiInitialStyle.value = ''
    aiInitialAspectRatio.value = ''
    isAiDialogOpen.value = true
  }

  function onGenerateFromPrompt(payload) {
    aiInitialPrompt.value = payload?.prompt || ''
    aiInitialStyle.value = payload?.style || ''
    aiInitialAspectRatio.value = payload?.aspectRatio || ''
    isAiDialogOpen.value = true
  }

  function confirm() {
    if (!dialog.value || selected.value.size === 0)
      return

    const ids = [...selected.value]
    const storeById = new Map(store.items.map(i => [i.id, i]))

    const assets = ids
      .map(id => storeById.get(id) || selectedAssetCache.value.get(id))
      .filter(Boolean)

    // Đóng dialog và dọn selection ngay để chống double-click phát sự kiện `select` 2 lần.
    close()
    selected.value = new Set()
    selectedAssetCache.value = new Map()

    emit('update:modelValue', props.multiple ? ids : (ids[0] ?? null))
    emit('select', assets)
  }

  function applyPickedAssets(assets) {
    const valid = (assets || []).filter(a => a?.id)
    if (!valid.length)
      return

    userModifiedSelection = true

    if (!props.multiple || effectiveMax.value === 1) {
      selected.value = new Set([valid[0].id])
      selectedAssetCache.value = new Map([[valid[0].id, valid[0]]])
    }
    else {
      const nextSet = new Set(selected.value)
      for (const asset of valid) {
        if (effectiveMax.value === 0 || nextSet.size < effectiveMax.value) {
          nextSet.add(asset.id)
          selectedAssetCache.value.set(asset.id, asset)
        }
      }
      selected.value = nextSet
    }

    inspectedAsset.value = valid[0]
    activeTab.value = 'library'
    onSyncScrollbars?.()
  }

  async function onUploaded(assets) {
    emit('upload', assets)
    applyPickedAssets(assets)
    await Promise.all([store.loadFolders(), store.loadStats()])
  }

  async function onAiGenerated(asset) {
    if (!asset?.id)
      return

    store.prependUploaded(asset)
    applyPickedAssets([asset])
    isAiDialogOpen.value = false
    await Promise.all([store.loadFolders(), store.loadStats()])
  }

  return {
    store,
    dialog,
    activeTab,
    search,
    kindFilter,
    folderFilter,
    selected,
    inspectedAsset,
    expandedFolders,
    isRightSidebarOpen,
    isAiDialogOpen,
    aiInitialPrompt,
    aiInitialStyle,
    aiInitialAspectRatio,
    allowedKinds,
    allowsAiGeneration,
    folderTree,
    headerSubtitle,
    filteredItems,
    selectionSummaryText,
    canInspectPrev,
    canInspectNext,
    page,
    open,
    close,
    resetAfterLeave,
    selectFolder,
    toggleFolderExpand,
    toggle,
    stepInspectedAsset,
    onAssetUpdated,
    onAssetDeleted,
    openBlankAiDialog,
    onGenerateFromPrompt,
    confirm,
    onUploaded,
    onAiGenerated,
  }
}
