<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái danh sách hội thoại của trang Inbox Chat (kết nối API thật).
  =====================================================================

  Hiển thị tiêu đề cột + ô chọn tài khoản kênh (`AppSelect` kết nối trực tiếp Pinia Store),
  ô tìm kiếm `AppTextField` kèm nút tải lại & cấu hình kênh, 4 bộ lọc nhanh bằng `VChip`,
  danh sách hội thoại cuộn mượt qua `PerfectScrollbar` và thanh phân trang
  ghim cố định ở đáy cột. Tuân thủ Vuexy theme tokens để tự động hỗ trợ Dark Mode.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - channelSelectItems / selectedChannelMeta: danh sách tùy chọn kênh kết nối từ `useOmniInboxStore`.
  - onChannelChange(channelId): cập nhật `store.setSelectedChannelId()` để lọc hội thoại theo kênh.
  - totalPages / paginatedConversations / rangeLabel: phân trang động theo số hội thoại/trang (5, 10, 15, 20, 50 — lưu `localStorage`).
  - onPageSizeChange(size): đổi số ô chat mỗi trang, lưu lựa chọn và đưa về trang 1.
  - goToPage(page): chuyển trang và đưa thanh cuộn danh sách lên đầu.
  - onSelect(conv): phát sự kiện `select` để đổi hội thoại đang xem.
  - updateSearch(val): phát sự kiện `update:search` khi người dùng nhập tìm kiếm.
  - setFilter(key): phát sự kiện `update:activeFilter` khi bấm chip lọc nhanh.
  - watcher [props.conversations.length, props.search, props.activeFilter, store.selectedChannelId, pageSize]: đưa về trang 1 và cập nhật scrollbar.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `conversations`, `totalRawCount`, `selectedId`, `search`, `activeFilter`, `filterItems`, state `useOmniInboxStore`.
  - OUTPUT: emit `update:search`, `update:activeFilter`, `select`, `refresh`, `connectChannel`; cập nhật `store.selectedChannelId`.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import { PLATFORM_BRANDS } from '../../data/omniChatStaticData'
import { useOmniInboxStore } from '../../stores/omniInbox'

const props = defineProps({
  conversations: {
    type: Array,
    default: () => [],
  },
  totalRawCount: {
    type: Number,
    default: 0,
  },
  selectedId: {
    type: Number,
    default: null,
  },
  search: {
    type: String,
    default: '',
  },
  activeFilter: {
    type: String,
    default: 'all',
  },
  filterItems: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:search', 'update:activeFilter', 'select', 'refresh', 'connectChannel'])

const PAGE_SIZE_STORAGE_KEY = 'omni_inbox_thread_page_size'
const PAGE_SIZE_OPTIONS = [5, 10, 15, 20, 50]
const DEFAULT_PAGE_SIZE = 5

function loadSavedPageSize() {
  try {
    const saved = Number(window.localStorage.getItem(PAGE_SIZE_STORAGE_KEY))
    if (PAGE_SIZE_OPTIONS.includes(saved))
      return saved
  } catch {
    // Bỏ qua nếu trình duyệt chặn localStorage.
  }

  return DEFAULT_PAGE_SIZE
}

const store = useOmniInboxStore()
const listScrollRef = ref(null)
const currentPage = shallowRef(1)
const pageSize = shallowRef(loadSavedPageSize())

const channelSelectItems = computed(() => {
  const allOption = {
    value: null,
    title: 'Tất cả kênh',
    subtitle: `${store.channels.length} kênh kết nối`,
    platform: 'all',
    platformIcon: 'tabler-apps',
    platformColor: 'primary',
    platformText: '',
    brandBg: '',
  }

  const mapped = store.channels.map(channel => {
    const brand = PLATFORM_BRANDS[channel.platform] || {}

    return {
      value: channel.id,
      title: channel.name || channel.code || `Kênh #${channel.id}`,
      subtitle: channel.platform_label || brand.platformName || channel.platform,
      platform: channel.platform,
      platformIcon: brand.platformIcon || channel.platform_icon || 'tabler-message',
      platformColor: brand.platformColor || channel.platform_color || 'primary',
      platformText: brand.platformText || '',
      brandBg: brand.brandBg || '',
      status: channel.status,
    }
  })

  return [allOption, ...mapped]
})

const selectedChannelMeta = computed(() => (
  channelSelectItems.value.find(item => item.value === store.selectedChannelId) || channelSelectItems.value[0]
))

/**
 * =====================================================================
 * CHỨC NĂNG: Cập nhật kênh lọc hiện tại vào Pinia Store (Single Source of Truth).
 * =====================================================================
 *
 * INPUT:
 * - channelId (number|null): ID kênh kết nối hoặc `null` để xem tất cả kênh.
 *
 * OUTPUT:
 * - void: gọi `store.setSelectedChannelId(channelId)`.
 * =====================================================================
 */
function onChannelChange(channelId) {
  store.setSelectedChannelId(channelId)
}

const totalPages = computed(() => Math.max(1, Math.ceil(props.conversations.length / pageSize.value)))

const paginatedConversations = computed(() => {
  const safePage = Math.min(currentPage.value, totalPages.value)
  const start = (safePage - 1) * pageSize.value

  return props.conversations.slice(start, start + pageSize.value)
})

const rangeLabel = computed(() => {
  const total = props.conversations.length
  if (total === 0)
    return '0 / 0'

  const safePage = Math.min(currentPage.value, totalPages.value)
  const start = (safePage - 1) * pageSize.value + 1
  const end = Math.min(safePage * pageSize.value, total)

  return `${start}–${end} / ${total}`
})

/**
 * CHỨC NĂNG: Đổi số ô chat hiển thị mỗi trang, lưu vào localStorage và cuộn danh sách về đầu.
 */
async function onPageSizeChange(value) {
  const nextSize = Number(value)
  if (!PAGE_SIZE_OPTIONS.includes(nextSize) || nextSize === pageSize.value)
    return

  pageSize.value = nextSize
  currentPage.value = 1

  try {
    window.localStorage.setItem(PAGE_SIZE_STORAGE_KEY, String(nextSize))
  } catch {
    // Bỏ qua nếu trình duyệt chặn localStorage.
  }

  await nextTick()

  const el = listScrollRef.value?.$el || listScrollRef.value
  if (el)
    el.scrollTop = 0
  listScrollRef.value?.ps?.update()
}

watch(
  () => [props.conversations.length, props.search, props.activeFilter, store.selectedChannelId, pageSize.value],
  async () => {
    currentPage.value = 1
    await nextTick()
    listScrollRef.value?.ps?.update()
  },
)

/**
 * =====================================================================
 * CHỨC NĂNG: Chuyển trang danh sách hội thoại và cập nhật vị trí thanh cuộn.
 * =====================================================================
 *
 * INPUT:
 * - page (number): số trang cần chuyển (giới hạn trong 1..totalPages).
 *
 * OUTPUT:
 * - Promise<void>: cập nhật `currentPage` và cuộn danh sách lên đầu.
 * =====================================================================
 */
async function goToPage(page) {
  const nextPage = Math.max(1, Math.min(totalPages.value, page))
  if (nextPage === currentPage.value)
    return

  currentPage.value = nextPage
  await nextTick()

  const el = listScrollRef.value?.$el || listScrollRef.value
  if (el)
    el.scrollTop = 0
  listScrollRef.value?.ps?.update()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cập nhật từ khóa tìm kiếm hội thoại lên component cha.
 * =====================================================================
 *
 * INPUT:
 * - value (string|null): chuỗi tìm kiếm từ AppTextField.
 *
 * OUTPUT:
 * - void: emit sự kiện `update:search`.
 * =====================================================================
 */
function updateSearch(value) {
  emit('update:search', value || '')
}

/**
 * =====================================================================
 * CHỨC NĂNG: Chọn tab lọc nhanh danh sách hội thoại.
 * =====================================================================
 *
 * INPUT:
 * - key (string): mã bộ lọc ('all' | 'unread' | 'priority' | 'assigned' | 'special').
 *
 * OUTPUT:
 * - void: emit sự kiện `update:activeFilter`.
 * =====================================================================
 */
function setFilter(key) {
  emit('update:activeFilter', key)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Phát sự kiện chọn một hội thoại để xem chi tiết ở cột giữa/phải.
 * =====================================================================
 *
 * INPUT:
 * - conv (Object): đối tượng hội thoại được click.
 *
 * OUTPUT:
 * - void: emit sự kiện `select` kèm đối tượng hội thoại.
 * =====================================================================
 */
function onSelect(conv) {
  emit('select', conv)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra dòng khách hàng có đang được chọn (khớp ID đại diện hoặc bất kỳ kênh con đã gộp).
 * =====================================================================
 *
 * INPUT:
 * - conv (Object): đối tượng hội thoại/nhóm ở cột trái.
 *
 * OUTPUT:
 * - boolean: `true` nếu hội thoại đang mở thuộc dòng này.
 * =====================================================================
 */
function isConversationActive(conv) {
  if (!props.selectedId || !conv)
    return false
  if (props.selectedId === conv.id)
    return true

  return Array.isArray(conv.mergedChannels)
    && conv.mergedChannels.some(ch => ch.conversationId === props.selectedId)
}
</script>

<template>
  <VCol
    cols="12"
    md="3"
    class="omni-chat-col border-e d-flex flex-column"
  >
    <!-- Header cố định cột trái -->
    <div class="pa-3 flex-shrink-0">
      <div class="d-flex justify-space-between align-center gap-2 mb-2">
        <div class="d-flex align-center gap-2 flex-shrink-0">
          <VAvatar
            color="primary"
            variant="tonal"
            size="30"
            rounded
          >
            <VIcon
              icon="tabler-messages"
              size="17"
            />
          </VAvatar>
          <span class="text-subtitle-1 font-weight-medium text-high-emphasis text-no-wrap">
            Hội thoại
          </span>
        </div>

        <div class="omni-channel-select flex-grow-1 min-w-0">
          <AppSelect
            :model-value="store.selectedChannelId"
            :items="channelSelectItems"
            :loading="store.channelsLoading"
            item-title="title"
            item-value="value"
            density="compact"
            hide-details
            placeholder="Tất cả kênh"
            aria-label="Chọn tài khoản kênh"
            :menu-props="{ minWidth: 260, maxWidth: 320 }"
            @update:model-value="onChannelChange"
          >
            <template #selection="{ item }">
              <div
                class="d-flex align-center gap-1 min-w-0 w-100"
                :title="item.raw?.title || selectedChannelMeta?.title"
              >
                <span
                  v-if="item.raw?.platformText"
                  class="omni-channel-mini-badge flex-shrink-0"
                  :style="{ backgroundColor: item.raw.brandBg }"
                >
                  {{ item.raw.platformText }}
                </span>
                <VIcon
                  v-else
                  :icon="item.raw?.platformIcon || 'tabler-apps'"
                  :color="item.raw?.platformColor || 'primary'"
                  size="15"
                  class="flex-shrink-0"
                />
                <span class="text-body-2 font-weight-medium text-truncate">
                  {{ item.raw?.title || 'Tất cả kênh' }}
                </span>
              </div>
            </template>

            <template #item="{ props: itemProps, item }">
              <VListItem
                v-bind="itemProps"
                :title="undefined"
                density="compact"
              >
                <template #prepend>
                  <VAvatar
                    size="24"
                    rounded
                    :color="item.raw?.platformText ? undefined : (item.raw?.platformColor || 'primary')"
                    :variant="item.raw?.platformText ? 'flat' : 'tonal'"
                    :style="item.raw?.platformText ? { backgroundColor: item.raw.brandBg, color: '#fff' } : undefined"
                  >
                    <span
                      v-if="item.raw?.platformText"
                      class="text-caption font-weight-bold"
                    >
                      {{ item.raw.platformText }}
                    </span>
                    <VIcon
                      v-else
                      :icon="item.raw?.platformIcon || 'tabler-apps'"
                      size="14"
                    />
                  </VAvatar>
                </template>

                <VListItemTitle class="text-body-2 font-weight-medium text-truncate">
                  {{ item.raw?.title }}
                </VListItemTitle>
                <VListItemSubtitle class="text-caption text-truncate">
                  {{ item.raw?.subtitle }}
                </VListItemSubtitle>
              </VListItem>
            </template>
          </AppSelect>
        </div>
      </div>

      <!-- Ô tìm kiếm chuẩn AppTextField + nút làm mới & cấu hình kênh -->
      <div class="d-flex align-center gap-1 mb-2">
        <AppTextField
          :model-value="props.search"
          placeholder="Tìm trong hội thoại..."
          prepend-inner-icon="tabler-search"
          clearable
          class="flex-grow-1"
          @update:model-value="updateSearch"
        />
        <IconBtn
          size="small"
          aria-label="Tải lại hội thoại"
          @click="emit('refresh')"
        >
          <VIcon
            icon="tabler-refresh"
            size="18"
          />
          <VTooltip
            activator="parent"
            location="top"
          >
            Tải lại hội thoại
          </VTooltip>
        </IconBtn>
        <IconBtn
          size="small"
          aria-label="Cấu hình kênh kết nối"
          @click="emit('connectChannel')"
        >
          <VIcon
            icon="tabler-plug-connected"
            size="18"
          />
          <VTooltip
            activator="parent"
            location="top"
          >
            Cấu hình kênh kết nối
          </VTooltip>
        </IconBtn>
      </div>

      <!-- Bộ lọc nhanh -->
      <div class="d-flex align-center flex-wrap gap-1">
        <VChip
          v-for="item in props.filterItems"
          :key="item.key"
          size="small"
          label
          :color="props.activeFilter === item.key ? item.color : 'secondary'"
          :variant="props.activeFilter === item.key ? 'flat' : 'tonal'"
          class="cursor-pointer"
          @click="setFilter(item.key)"
        >
          <span>{{ item.label }}</span>
          <span class="ms-1 text-caption opacity-80">
            {{ item.count }}
          </span>
        </VChip>
      </div>
    </div>

    <VDivider />

    <!-- Vùng cuộn danh sách hội thoại -->
    <PerfectScrollbar
      ref="listScrollRef"
      :options="{ wheelPropagation: false, suppressScrollX: true }"
      class="omni-chat-scroll"
    >
      <div
        v-for="conv in paginatedConversations"
        :key="conv.mergedGroupKey || conv.id"
        class="omni-conv-item px-4 py-3 border-b d-flex align-center justify-space-between gap-2 cursor-pointer"
        :class="{ 'omni-conv-item--active': isConversationActive(conv) }"
        @click="onSelect(conv)"
      >
        <div class="d-flex align-center text-truncate flex-grow-1 min-w-0">
          <!-- Avatar khách hàng -->
          <VAvatar
            size="46"
            color="primary"
            variant="tonal"
            class="me-3 border flex-shrink-0"
          >
            <VImg
              v-if="conv.avatar"
              :src="conv.avatar"
              :alt="conv.name"
              cover
            />
            <VIcon
              v-else
              :icon="conv.isGroup ? 'tabler-users-group' : 'tabler-user'"
              size="22"
            />
          </VAvatar>

          <!-- Tên khách hàng, nền tảng & tin cuối -->
          <div class="text-truncate flex-grow-1 min-w-0">
            <div class="d-flex align-center gap-1 mb-1">
              <span class="text-subtitle-1 font-weight-medium text-high-emphasis text-truncate">
                {{ conv.name }}
              </span>

              <VChip
                v-if="conv.isExecutiveRoom"
                size="x-small"
                color="warning"
                variant="flat"
                label
                prepend-icon="tabler-shield-lock"
                class="flex-shrink-0"
              >
                Center Agent
              </VChip>

              <VChip
                v-else-if="conv.isTraining"
                size="x-small"
                color="primary"
                variant="flat"
                label
                prepend-icon="tabler-school"
                class="flex-shrink-0"
              >
                Phòng Train AI
              </VChip>

              <VChip
                v-else-if="conv.isGroup"
                size="x-small"
                color="info"
                variant="tonal"
                label
                prepend-icon="tabler-users-group"
                class="flex-shrink-0"
              >
                Nhóm
              </VChip>

              <VChip
                v-if="conv.tagLabel"
                size="x-small"
                :color="conv.tagColor"
                variant="tonal"
                label
                class="flex-shrink-0"
              >
                <VIcon
                  v-if="conv.tagIcon"
                  :icon="conv.tagIcon"
                  size="12"
                  class="me-1"
                />
                {{ conv.tagLabel }}
              </VChip>
            </div>

            <div class="d-flex align-center gap-1 mb-1">
              <div class="d-flex align-center gap-1 flex-shrink-0">
                <div
                  v-for="ch in conv.mergedChannels"
                  :key="ch.conversationId"
                  class="omni-platform-logo-wrap position-relative"
                >
                  <VAvatar
                    size="20"
                    rounded
                    :style="{ backgroundColor: ch.brandTint, color: ch.brandText }"
                  >
                    <span
                      v-if="ch.platformText"
                      class="text-caption font-weight-bold"
                    >
                      {{ ch.platformText }}
                    </span>
                    <VIcon
                      v-else
                      :icon="ch.platformIcon"
                      size="13"
                    />
                  </VAvatar>
                  <span
                    v-if="conv.mergedChannels.length > 1 && ch.unread > 0"
                    class="omni-platform-unread-dot bg-error"
                  />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    {{ ch.platformName }} • {{ ch.channelName }}{{ ch.unread > 0 ? ` (${ch.unread} chưa đọc)` : '' }}
                  </VTooltip>
                </div>
              </div>

              <span
                v-if="conv.mergedChannels.length > 1"
                class="text-caption text-medium-emphasis text-truncate"
              >
                {{ conv.mergedChannels.length }} kênh đã gộp
              </span>
              <span
                v-else
                class="text-caption font-weight-medium text-truncate"
                :style="{ color: conv.brandText }"
              >
                {{ conv.platformName }}
              </span>
            </div>

            <div
              class="text-caption text-truncate"
              :class="conv.unread > 0 ? 'text-high-emphasis font-weight-medium' : 'text-medium-emphasis'"
            >
              {{ conv.lastMessage }}
            </div>
          </div>
        </div>

        <!-- Thời gian & số tin chưa đọc -->
        <div class="d-flex flex-column align-end flex-shrink-0">
          <span
            class="text-caption mb-1"
            :class="isConversationActive(conv) ? 'text-primary font-weight-medium' : 'text-disabled'"
          >
            {{ conv.time }}
          </span>

          <VAvatar
            v-if="conv.unread > 0"
            color="primary"
            size="20"
          >
            <span class="text-caption font-weight-medium text-white">
              {{ conv.unread }}
            </span>
          </VAvatar>
          <span
            v-else
            class="omni-online-dot bg-success"
          />
        </div>
      </div>

      <div
        v-if="props.conversations.length === 0"
        class="pa-6 text-center text-body-2 text-medium-emphasis d-flex flex-column align-center gap-3"
      >
        <VIcon
          icon="tabler-messages-off"
          size="36"
          color="secondary"
        />
        <div>
          {{
            props.totalRawCount === 0
              ? (store.selectedChannelId ? 'Kênh này hiện chưa có cuộc hội thoại nào.' : 'Chưa có cuộc hội thoại nào từ Fanpage / Zalo OA.')
              : 'Không có hội thoại nào khớp bộ lọc.'
          }}
        </div>
        <VBtn
          v-if="props.totalRawCount === 0 && store.selectedChannelId"
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-apps"
          @click="onChannelChange(null)"
        >
          Xem tất cả kênh
        </VBtn>
        <VBtn
          v-else-if="props.totalRawCount === 0"
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-plug-connected"
          @click="emit('connectChannel')"
        >
          Kiểm tra Kênh kết nối
        </VBtn>
      </div>
    </PerfectScrollbar>

    <VDivider />

    <!-- Phân trang ghim đáy cột trái -->
    <div class="px-3 py-2 d-flex justify-space-between align-center flex-wrap gap-2 flex-shrink-0">
      <div class="d-flex align-center gap-2">
        <span class="text-caption text-medium-emphasis text-no-wrap">
          Hiển thị {{ rangeLabel }}
        </span>
        <VSelect
          :model-value="pageSize"
          :items="PAGE_SIZE_OPTIONS"
          density="compact"
          variant="outlined"
          hide-details
          aria-label="Số ô chat mỗi trang"
          class="omni-page-size-select"
          @update:model-value="onPageSizeChange"
        />
      </div>

      <div class="d-flex align-center gap-1">
        <IconBtn
          size="x-small"
          :disabled="currentPage <= 1"
          aria-label="Trang trước"
          @click="goToPage(currentPage - 1)"
        >
          <VIcon
            icon="tabler-chevron-left"
            size="16"
          />
        </IconBtn>
        <VBtn
          v-for="pageNum in totalPages"
          :key="pageNum"
          size="x-small"
          :variant="currentPage === pageNum ? 'flat' : 'text'"
          :color="currentPage === pageNum ? 'primary' : 'secondary'"
          min-width="24"
          @click="goToPage(pageNum)"
        >
          {{ pageNum }}
        </VBtn>
        <IconBtn
          size="x-small"
          :disabled="currentPage >= totalPages"
          aria-label="Trang sau"
          @click="goToPage(currentPage + 1)"
        >
          <VIcon
            icon="tabler-chevron-right"
            size="16"
          />
        </IconBtn>
      </div>
    </div>
  </VCol>
</template>

<style scoped>
.omni-conv-item {
  transition: background-color 0.15s ease;
}

.omni-conv-item:hover {
  background-color: rgba(var(--v-theme-primary), 0.04);
}

.omni-conv-item--active {
  background-color: rgba(var(--v-theme-primary), 0.08);
  box-shadow: inset 3px 0 0 rgb(var(--v-theme-primary));
}

.omni-online-dot {
  display: inline-block;
  border-radius: 50%;
  block-size: 8px;
  inline-size: 8px;
}

.min-w-0 {
  min-inline-size: 0;
}

.omni-channel-select {
  max-inline-size: 185px;
}

.omni-channel-mini-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  color: #fff;
  font-size: 10px;
  font-weight: 700;
  block-size: 16px;
  inline-size: 16px;
  line-height: 1;
}

.omni-platform-logo-wrap {
  display: inline-flex;
  align-items: center;
}

.omni-platform-unread-dot {
  position: absolute;
  inset-block-start: -2px;
  inset-inline-end: -2px;
  border: 1.5px solid rgb(var(--v-theme-surface));
  border-radius: 50%;
  block-size: 7px;
  inline-size: 7px;
}

.omni-page-size-select {
  inline-size: 74px;
}

.omni-page-size-select :deep(.v-field__input) {
  min-block-size: 26px;
  padding-block: 2px;
  padding-inline: 8px 2px;
  font-size: 0.75rem;
}

.omni-page-size-select :deep(.v-field__append-inner) {
  padding-block-start: 0;
  padding-inline-start: 0;
}
</style>
