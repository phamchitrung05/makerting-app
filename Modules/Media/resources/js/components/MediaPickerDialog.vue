<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn media dùng chung theo chuẩn AppDialogLayout
  và bố cục 3 cột (Thư mục | Lưới Media | Chi tiết ảnh).
  =====================================================================
  - Dùng khung 3 vùng AppDialogLayout (header cố định -> body panels -> footer cố định).
  - Tab "Thư viện" chia 3 cột:
  1. Cột trái: cây thư mục (MediaFolderTreeItem) + bộ lọc tất cả + thống kê dung lượng.
  2. Cột giữa: thanh tìm kiếm/lọc + lưới media (PerfectScrollbar) + phân trang.
  3. Cột phải: xem trước lớn + thông tin chi tiết của tệp đang chọn (PerfectScrollbar).
  - Tab "Tải lên" (MediaUploadZone) và "Tạo bằng AI" (AiGenerateImageDialog).

  PROPS:
  modelValue     : number|number[]|null (media_asset_id đã chọn).
  multiple       : cho phép chọn nhiều (mặc định false).
  slotProp       : tên slot đích (để lấy allowedKinds/maxItems).
  allowedKinds   : mảng kind lọc (image|video|audio|document|archive).
  maxItems       : giới hạn chọn (0 = không giới hạn; mặc định 1 khi !multiple).
  channelGroupId : lọc theo nhóm kênh.
  title          : tiêu đề dialog.
  EMITS:
  update:modelValue(id|ids) — id/ids media đã chọn.
  select(assets[])          — asset object(s) đầy đủ vừa chọn.
  upload(assets[])          — asset(s) vừa upload thành công.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useMediaAssetStore } from '../stores/mediaAsset'
import { fmtDate, fmtSize, kindMeta, thumbOf } from '../utils/mediaFormat'
import MediaDetailSidebar from '../views/MediaDetailSidebar.vue'
import AiGenerateImageDialog from './AiGenerateImageDialog.vue'
import GoogleDriveLogo from './GoogleDriveLogo.vue'
import MediaFolderTreeItem from './MediaFolderTreeItem.vue'
import MediaUploadZone from './MediaUploadZone.vue'

const props = defineProps({
  modelValue: { type: [Number, Array], default: null },
  multiple: { type: Boolean, default: false },
  slotProp: { type: String, default: '' },
  allowedKinds: { type: Array, default: () => [] },
  maxItems: { type: Number, default: null },
  channelGroupId: { type: [Number, String], default: null },
  title: { type: String, default: 'Chọn media' },
})

const emit = defineEmits(['update:modelValue', 'select', 'upload'])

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
const libraryScrollRef = ref(null)
const folderScrollRef = ref(null)

const kindOptions = [
  { title: 'Tất cả loại', value: '' },
  { title: 'Hình ảnh', value: 'image' },
  { title: 'Video', value: 'video' },
  { title: 'Âm thanh', value: 'audio' },
  { title: 'Tài liệu', value: 'document' },
  { title: 'File nén', value: 'archive' },
]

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

function syncScrollbars() {
  nextTick(() => {
    libraryScrollRef.value?.ps?.update()
    folderScrollRef.value?.ps?.update()
  })
}

watch(dialog, async isOpen => {
  if (!isOpen)
    return

  if (!allowsAiGeneration.value && activeTab.value === 'ai')
    activeTab.value = 'library'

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

  const initialIds = Array.isArray(props.modelValue)
    ? props.modelValue
    : (props.modelValue ? [props.modelValue] : [])

  selected.value = new Set(initialIds)
  for (const item of store.items) {
    if (selected.value.has(item.id))
      selectedAssetCache.value.set(item.id, item)
  }

  const firstSelectedId = initialIds[0]
  if (firstSelectedId)
    inspectedAsset.value = selectedAssetCache.value.get(firstSelectedId) || store.items.find(i => i.id === firstSelectedId) || null
  else
    inspectedAsset.value = store.items[0] || null

  isRightSidebarOpen.value = true
  syncScrollbars()
})

watch([search, kindFilter, folderFilter], () => {
  if (!dialog.value)
    return

  store.filters.search = search.value
  store.filters.kind = kindFilter.value || (allowedKinds.value.length === 1 ? allowedKinds.value[0] : '')
  store.filters.folder = folderFilter.value
  store.pagination.page = 1
  store.refresh().then(syncScrollbars)
})

watch(() => store.items, () => {
  syncScrollbars()
})

watch(inspectedAsset, () => {
  syncScrollbars()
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
  syncScrollbars()
}

function toggle(asset) {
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
  syncScrollbars()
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

function isSelected(asset) {
  return selected.value.has(asset.id)
}

function confirm() {
  const ids = [...selected.value]
  const storeById = new Map(store.items.map(i => [i.id, i]))

  const assets = ids
    .map(id => storeById.get(id) || selectedAssetCache.value.get(id))
    .filter(Boolean)

  emit('update:modelValue', props.multiple ? ids : (ids[0] ?? null))
  emit('select', assets)
  close()
}

function applyPickedAssets(assets) {
  const valid = (assets || []).filter(a => a?.id)
  if (!valid.length)
    return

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
  syncScrollbars()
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

defineExpose({ open, close })
</script>

<template>
  <VDialog
    v-model="dialog"
    width="88vw"
    max-width="88vw"
    height="92dvh"
    max-height="92dvh"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :body-scroll="false"
      height="100%"
      close-label="Đóng hộp thoại chọn media"
      @close="close"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              size="40"
              rounded="lg"
            >
              <VIcon
                icon="tabler-photo"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle>{{ title }}</VCardTitle>
          <VCardSubtitle>{{ headerSubtitle }}</VCardSubtitle>
        </VCardItem>
      </template>

      <div class="media-picker-body">
        <VTabs
          v-model="activeTab"
          class="px-5 flex-shrink-0"
        >
          <VTab value="library">
            <VIcon
              icon="tabler-photo"
              class="me-2"
            />
            Thư viện
          </VTab>
          <VTab value="upload">
            <VIcon
              icon="tabler-upload"
              class="me-2"
            />
            Tải lên
          </VTab>
          <VTab
            v-if="allowsAiGeneration"
            value="ai"
          >
            <VIcon
              icon="tabler-wand"
              class="me-2"
            />
            Tạo bằng AI
          </VTab>
        </VTabs>

        <VDivider class="flex-shrink-0" />

        <VWindow
          v-model="activeTab"
          class="disable-tab-transition media-picker-window"
        >
          <!-- TAB 1: THƯ VIỆN (3 CỘT: THƯ MỤC | LƯỚI | CHI TIẾT) -->
          <VWindowItem
            value="library"
            class="media-picker-window__item"
          >
            <VRow
              no-gutters
              class="media-picker-cols"
            >
              <!-- CỘT TRÁI: PANEL THƯ MỤC -->
              <VCol
                cols="12"
                md="3"
                lg="2"
                class="border-e d-flex flex-column media-picker-col"
              >
                <PerfectScrollbar
                  ref="folderScrollRef"
                  :options="{ wheelPropagation: false, suppressScrollX: true }"
                  class="media-picker-scroll pa-4"
                >
                  <div
                    class="nav-item rounded pa-2 d-flex align-center justify-space-between gap-2 cursor-pointer mb-3"
                    :class="{ 'nav-item--active': !folderFilter }"
                    @click="selectFolder({ id: '' })"
                  >
                    <div class="d-flex align-center flex-grow-1 media-truncate-wrap">
                      <VIcon
                        icon="tabler-layout-grid"
                        size="18"
                        :color="!folderFilter ? 'white' : undefined"
                        class="me-2 flex-shrink-0"
                      />
                      <span
                        class="text-body-2 font-weight-medium text-truncate"
                        :class="!folderFilter ? 'text-white' : 'text-high-emphasis'"
                      >
                        Tất cả tệp tin
                      </span>
                    </div>
                    <VChip
                      size="x-small"
                      :variant="!folderFilter ? 'flat' : 'tonal'"
                      :color="!folderFilter ? undefined : 'secondary'"
                      :class="!folderFilter ? 'nav-count--active flex-shrink-0' : 'flex-shrink-0'"
                      label
                    >
                      {{ store.stats.totalFiles || store.total }}
                    </VChip>
                  </div>

                  <VDivider class="mb-3" />

                  <div class="d-flex justify-space-between align-center mb-2">
                    <span class="text-caption font-weight-medium text-medium-emphasis text-uppercase">
                      Thư mục
                    </span>
                    <VBtn
                      v-if="folderFilter"
                      variant="text"
                      size="x-small"
                      color="secondary"
                      @click="selectFolder({ id: '' })"
                    >
                      Bỏ lọc
                    </VBtn>
                  </div>

                  <div class="d-flex flex-column gap-2 media-folder-tree">
                    <MediaFolderTreeItem
                      v-for="folder in folderTree"
                      :key="folder.id"
                      :node="folder"
                      :active-folder="folderFilter"
                      :expanded-folders="expandedFolders"
                      @select="selectFolder"
                      @toggle="toggleFolderExpand"
                    />
                    <p
                      v-if="!folderTree.length"
                      class="text-caption text-medium-emphasis px-2 py-1 mb-0"
                    >
                      Chưa có thư mục nào
                    </p>
                  </div>
                </PerfectScrollbar>

                <VDivider class="flex-shrink-0" />

                <div class="pa-4 flex-shrink-0">
                  <div class="text-body-2 font-weight-medium text-high-emphasis mb-1">
                    Dung lượng thư viện
                  </div>
                  <div class="d-flex justify-space-between align-center text-caption text-medium-emphasis">
                    <span>{{ fmtSize(store.stats.totalSizeBytes) }}</span>
                    <span class="font-weight-medium text-high-emphasis">{{ store.stats.totalFiles }} tệp</span>
                  </div>
                </div>
              </VCol>

              <!-- CỘT GIỮA: THANH TÌM KIẾM + LƯỚI MEDIA + PHÂN TRANG -->
              <VCol
                cols="12"
                :md="isRightSidebarOpen ? 7 : 9"
                :lg="isRightSidebarOpen ? 8 : 10"
                class="d-flex flex-column media-picker-col"
              >
                <div class="px-5 py-4 flex-shrink-0">
                  <VRow align="end">
                    <VCol
                      cols="12"
                      :md="allowedKinds.length === 1 ? 10 : 7"
                    >
                      <AppTextField
                        v-model="search"
                        label="Tìm kiếm"
                        placeholder="Tìm theo tên tệp, alt text..."
                        prepend-inner-icon="tabler-search"
                        clearable
                      />
                    </VCol>
                    <VCol
                      v-if="allowedKinds.length !== 1"
                      cols="12"
                      sm="9"
                      md="4"
                    >
                      <AppSelect
                        v-model="kindFilter"
                        label="Loại media"
                        :items="kindOptions"
                      />
                    </VCol>
                    <VCol
                      cols="12"
                      :sm="allowedKinds.length === 1 ? 12 : 3"
                      :md="allowedKinds.length === 1 ? 2 : 1"
                      class="d-flex justify-end gap-2"
                    >
                      <VBtn
                        variant="tonal"
                        color="secondary"
                        icon="tabler-refresh"
                        aria-label="Làm mới danh sách"
                        :loading="store.loading"
                        @click="store.refresh()"
                      />
                      <VBtn
                        v-if="!isRightSidebarOpen"
                        variant="tonal"
                        color="primary"
                        icon="tabler-layout-sidebar-right-expand"
                        aria-label="Mở panel chi tiết"
                        @click="isRightSidebarOpen = true"
                      />
                    </VCol>
                  </VRow>
                </div>

                <VDivider class="flex-shrink-0" />

                <PerfectScrollbar
                  ref="libraryScrollRef"
                  :options="{ wheelPropagation: false, suppressScrollX: true }"
                  class="media-picker-scroll pa-5"
                >
                  <div
                    v-if="store.loading && !filteredItems.length"
                    class="d-flex flex-column align-center justify-center py-12"
                  >
                    <VProgressCircular
                      indeterminate
                      color="primary"
                    />
                    <div class="text-body-2 text-medium-emphasis mt-3">
                      Đang tải danh sách media...
                    </div>
                  </div>

                  <div
                    v-else-if="!filteredItems.length"
                    class="d-flex flex-column align-center justify-center py-12 text-center"
                  >
                    <VAvatar
                      color="secondary"
                      variant="tonal"
                      size="48"
                      class="mb-3"
                    >
                      <VIcon
                        icon="tabler-photo-off"
                        size="24"
                      />
                    </VAvatar>
                    <div class="text-subtitle-1 font-weight-medium mb-1">
                      Chưa có media nào phù hợp
                    </div>
                    <div class="text-body-2 text-medium-emphasis">
                      Hãy thử đổi thư mục, từ khóa hoặc chuyển sang tab Tải lên / Tạo bằng AI.
                    </div>
                  </div>

                  <div
                    v-else
                    class="media-grid"
                  >
                    <div
                      v-for="asset in filteredItems"
                      :key="asset.id"
                      class="media-card rounded cursor-pointer"
                      :class="{ 'media-card--selected': isSelected(asset), 'media-card--inspected': inspectedAsset?.id === asset.id && !isSelected(asset) }"
                      @click="toggle(asset)"
                    >
                      <div class="media-card__thumb">
                        <VImg
                          v-if="asset.kind === 'image' && thumbOf(asset)"
                          :src="thumbOf(asset)"
                          aspect-ratio="1"
                          cover
                        />
                        <div
                          v-else
                          class="media-card__icon"
                          :class="kindMeta(asset.kind).bgClass"
                        >
                          <VIcon
                            :icon="kindMeta(asset.kind).icon"
                            size="30"
                            :color="kindMeta(asset.kind).bgClass ? 'white' : 'secondary'"
                          />
                          <span class="text-caption">
                            {{ asset.visibility === 'private' && asset.kind === 'image' ? 'Riêng tư' : kindMeta(asset.kind).label }}
                          </span>
                        </div>

                        <div
                          v-if="isSelected(asset)"
                          class="media-card__check"
                        >
                          <VIcon
                            icon="tabler-circle-check-filled"
                            color="primary"
                            size="22"
                          />
                        </div>
                      </div>

                      <div class="media-card__meta pa-3">
                        <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate mb-1">
                          {{ asset.title }}
                        </div>
                        <div class="d-flex align-center justify-space-between gap-2 text-caption text-medium-emphasis">
                          <span class="text-truncate">
                            {{ asset.width && asset.height ? `${asset.width}×${asset.height}` : fmtSize(asset.size) }}
                            <template v-if="fmtDate(asset.created_at)">
                              • {{ fmtDate(asset.created_at) }}
                            </template>
                          </span>
                          <GoogleDriveLogo
                            v-if="asset.google_drive?.file_id"
                            :size="14"
                            title="Đã đồng bộ Google Drive"
                          />
                        </div>
                      </div>
                    </div>
                  </div>
                </PerfectScrollbar>

                <TablePagination
                  v-model:page="page"
                  :items-per-page="store.pagination.itemsPerPage"
                  :total-items="store.total"
                  class="flex-shrink-0"
                />
              </VCol>

              <!-- CỘT PHẢI: CHI TIẾT MEDIA 2 TAB GIỐNG PAGE MEDIA -->
              <VCol
                v-if="isRightSidebarOpen"
                cols="12"
                md="2"
                class="border-s d-flex flex-column media-picker-col"
              >
                <MediaDetailSidebar
                  :asset="inspectedAsset"
                  :can-prev="canInspectPrev"
                  :can-next="canInspectNext"
                  @prev="stepInspectedAsset(-1)"
                  @next="stepInspectedAsset(1)"
                  @updated="onAssetUpdated"
                  @deleted="onAssetDeleted"
                  @generate-from-prompt="onGenerateFromPrompt"
                  @close="isRightSidebarOpen = false"
                />
              </VCol>
            </VRow>
          </VWindowItem>

          <!-- TAB 2: TẢI LÊN -->
          <VWindowItem
            value="upload"
            class="media-picker-window__item"
          >
            <PerfectScrollbar
              :options="{ wheelPropagation: false, suppressScrollX: true }"
              class="media-picker-scroll pa-5"
            >
              <MediaUploadZone
                :allowed-kinds="allowedKinds"
                :multiple="multiple"
                :folder="folderFilter || 'root'"
                :channel-group-id="channelGroupId"
                @uploaded="onUploaded"
              />
            </PerfectScrollbar>
          </VWindowItem>

          <!-- TAB 3: TẠO BẰNG AI -->
          <VWindowItem
            v-if="allowsAiGeneration"
            value="ai"
            class="media-picker-window__item"
          >
            <PerfectScrollbar
              :options="{ wheelPropagation: false, suppressScrollX: true }"
              class="media-picker-scroll pa-6"
            >
              <div class="d-flex flex-column align-center text-center py-8">
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="56"
                  class="mb-4"
                >
                  <VIcon
                    icon="tabler-wand"
                    size="28"
                  />
                </VAvatar>
                <div class="text-subtitle-1 font-weight-medium mb-2">
                  Tạo ảnh bằng AI
                </div>
                <p
                  class="text-body-2 text-medium-emphasis mb-2"
                  style="max-inline-size: 520px;"
                >
                  Mô tả ý tưởng hoặc đính kèm ảnh tham chiếu để AI gợi ý prompt và tạo nhiều phương án ảnh theo phong cách mong muốn.
                </p>
                <p class="text-caption text-medium-emphasis mb-6">
                  Thư mục lưu mặc định: <strong>{{ folderFilter || 'root' }}</strong> — ảnh sau khi lưu sẽ tự động được chọn vào danh sách.
                </p>
                <div class="d-flex justify-center flex-wrap gap-3">
                  <VBtn
                    variant="flat"
                    color="primary"
                    prepend-icon="tabler-wand"
                    @click="openBlankAiDialog"
                  >
                    Mở trình tạo ảnh AI
                  </VBtn>
                  <VBtn
                    variant="tonal"
                    color="secondary"
                    @click="activeTab = 'upload'"
                  >
                    Hoặc tải ảnh lên
                  </VBtn>
                </div>
              </div>
            </PerfectScrollbar>
          </VWindowItem>
        </VWindow>
      </div>

      <template #footer>
        <VCardActions class="justify-space-between">
          <div class="text-body-2 text-medium-emphasis">
            {{ selectionSummaryText }}
          </div>
          <div class="d-flex align-center gap-3">
            <VBtn
              variant="tonal"
              color="secondary"
              @click="close"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="primary"
              :disabled="selected.size === 0"
              @click="confirm"
            >
              Xác nhận chọn{{ selected.size > 0 ? ` (${selected.size})` : '' }}
            </VBtn>
          </div>
        </VCardActions>
      </template>
    </AppDialogLayout>

    <AiGenerateImageDialog
      v-model="isAiDialogOpen"
      :folder="folderFilter || 'root'"
      :initial-prompt="aiInitialPrompt"
      :initial-style="aiInitialStyle"
      :initial-aspect-ratio="aiInitialAspectRatio"
      @saved="onAiGenerated"
    />
  </VDialog>
</template>

<style scoped lang="scss">
.media-picker-body {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.media-picker-window {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.media-picker-window :deep(.v-window__container) {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.media-picker-window__item {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.media-picker-cols {
  flex: 1 1 0%;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow-y: auto;

  @media (min-width: 960px) {
    flex-wrap: nowrap;
    overflow: hidden;
  }
}

.media-picker-col {
  min-block-size: 0;
  overflow: hidden;

  @media (min-width: 960px) {
    align-self: stretch;
    block-size: 100%;
    max-block-size: 100%;
  }
}

.media-picker-scroll {
  position: relative;
  flex: 1 1 0%;
  min-block-size: 0;
  overflow: hidden;
}

.media-truncate-wrap {
  min-inline-size: 0;
  overflow: hidden;
}

.nav-item,
.media-folder-tree :deep(.nav-item) {
  transition: background 0.15s ease;
}

.nav-item:hover:not(.nav-item--active):not(.nav-item--parent):not(.nav-item--sub),
.media-folder-tree :deep(.nav-item:hover:not(.nav-item--active):not(.nav-item--parent):not(.nav-item--sub)) {
  background: rgba(var(--v-theme-primary), 0.06);
}

.nav-item--active {
  background: rgb(var(--v-theme-primary));
}

.nav-item--active:hover {
  background: rgba(var(--v-theme-primary), 0.85);
}

.nav-item--parent,
.media-folder-tree :deep(.nav-item--parent) {
  background: rgba(var(--v-theme-primary), 0.08);
}

.nav-item--sub,
.media-folder-tree :deep(.nav-item--sub) {
  background: rgba(var(--v-theme-primary), 0.12);
}

.nav-count--active {
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-primary)) !important;
}

.media-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;

  @media (min-width: 600px) {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }

  @media (min-width: 960px) {
    grid-template-columns: repeat(6, minmax(0, 1fr));
  }
}

.media-card {
  border: 1.5px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  min-inline-size: 0;
  overflow: hidden;
  transition: border-color 0.15s ease, box-shadow 0.15s ease;

  &:hover {
    border-color: rgba(var(--v-theme-primary), 0.55);
  }

  &--selected {
    border-color: rgb(var(--v-theme-primary));
    box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
  }

  &--inspected {
    border-color: rgba(var(--v-theme-primary), 0.5);
  }

  &__thumb {
    position: relative;
    aspect-ratio: 1;
    background: rgba(var(--v-theme-surface-variant), 0.25);
  }

  &__icon {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    block-size: 100%;
    gap: 6px;
    color: rgba(var(--v-theme-on-surface), 0.6);
  }

  &__check {
    position: absolute;
    inset-block-start: 8px;
    inset-inline-end: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgb(var(--v-theme-surface));
    border-radius: 50%;
    box-shadow: 0 2px 6px rgba(var(--v-shadow-key-umbra-opacity), 0.2);
  }

  &__meta {
    border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    background: rgb(var(--v-theme-surface));
  }
}
</style>
