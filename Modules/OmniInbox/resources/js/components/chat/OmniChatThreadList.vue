<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái danh sách hội thoại của trang Inbox Chat (kết nối API thật).
  =====================================================================

  Hiển thị tiêu đề cột + nút tải lại, ô tìm kiếm `AppTextField`, 4 bộ lọc nhanh bằng `VChip`,
  danh sách hội thoại cuộn mượt qua `PerfectScrollbar` và thanh phân trang
  ghim cố định ở đáy cột. Tuân thủ Vuexy theme tokens để tự động hỗ trợ Dark Mode.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - totalPages / paginatedConversations / rangeLabel: phân trang 5 hội thoại mỗi trang.
  - goToPage(page): chuyển trang và đưa thanh cuộn danh sách lên đầu.
  - onSelect(conv): phát sự kiện `select` để đổi hội thoại đang xem.
  - updateSearch(val): phát sự kiện `update:search` khi người dùng nhập tìm kiếm.
  - setFilter(key): phát sự kiện `update:activeFilter` khi bấm chip lọc nhanh.
  - watcher [props.conversations.length, props.search, props.activeFilter]: đưa về trang 1 và cập nhật scrollbar.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `conversations`, `totalRawCount`, `selectedId`, `search`, `activeFilter`, `filterItems`.
  - OUTPUT: emit `update:search`, `update:activeFilter`, `select`, `refresh`, `connectChannel`.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'

const PAGE_SIZE = 5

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

const listScrollRef = ref(null)
const currentPage = ref(1)

const totalPages = computed(() => Math.max(1, Math.ceil(props.conversations.length / PAGE_SIZE)))

const paginatedConversations = computed(() => {
  const safePage = Math.min(currentPage.value, totalPages.value)
  const start = (safePage - 1) * PAGE_SIZE

  return props.conversations.slice(start, start + PAGE_SIZE)
})

const rangeLabel = computed(() => {
  const total = props.conversations.length
  if (total === 0)
    return '0 / 0'

  const safePage = Math.min(currentPage.value, totalPages.value)
  const start = (safePage - 1) * PAGE_SIZE + 1
  const end = Math.min(safePage * PAGE_SIZE, total)

  return `${start}–${end} / ${total}`
})

watch(
  () => [props.conversations.length, props.search, props.activeFilter],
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
 * - key (string): mã bộ lọc ('all' | 'unread' | 'priority' | 'assigned').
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
</script>

<template>
  <VCol
    cols="12"
    md="3"
    class="omni-chat-col border-e d-flex flex-column"
  >
    <!-- Header cố định cột trái -->
    <div class="pa-3 flex-shrink-0">
      <div class="d-flex justify-space-between align-center mb-2">
        <div class="d-flex align-center gap-2">
          <VAvatar
            color="primary"
            variant="tonal"
            size="32"
            rounded
          >
            <VIcon
              icon="tabler-messages"
              size="18"
            />
          </VAvatar>
          <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
            Hội thoại
          </span>
        </div>

        <div class="d-flex align-center">
          <IconBtn
            size="small"
            aria-label="Tải lại hội thoại"
            @click="emit('refresh')"
          >
            <VIcon
              icon="tabler-refresh"
              size="18"
            />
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
          </IconBtn>
        </div>
      </div>

      <!-- Ô tìm kiếm chuẩn AppTextField -->
      <AppTextField
        :model-value="props.search"
        placeholder="Tìm trong hội thoại..."
        prepend-inner-icon="tabler-search"
        clearable
        class="mb-2"
        @update:model-value="updateSearch"
      />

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
        :key="conv.id"
        class="omni-conv-item px-4 py-3 border-b d-flex align-center justify-space-between gap-2 cursor-pointer"
        :class="{ 'omni-conv-item--active': props.selectedId === conv.id }"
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
              icon="tabler-user"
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
              <VAvatar
                size="20"
                rounded
                class="flex-shrink-0"
                :style="{ backgroundColor: conv.brandTint, color: conv.brandText }"
              >
                <span
                  v-if="conv.platformText"
                  class="text-caption font-weight-bold"
                >
                  {{ conv.platformText }}
                </span>
                <VIcon
                  v-else
                  :icon="conv.platformIcon"
                  size="13"
                />
              </VAvatar>
              <span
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
            :class="props.selectedId === conv.id ? 'text-primary font-weight-medium' : 'text-disabled'"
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
              ? 'Chưa có cuộc hội thoại nào từ Fanpage / Zalo OA.'
              : 'Không có hội thoại nào khớp bộ lọc.'
          }}
        </div>
        <VBtn
          v-if="props.totalRawCount === 0"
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
      <span class="text-caption text-medium-emphasis">
        Hiển thị {{ rangeLabel }} hội thoại
      </span>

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
</style>
