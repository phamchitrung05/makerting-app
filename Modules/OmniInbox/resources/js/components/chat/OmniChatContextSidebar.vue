<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột phải hiển thị thông tin CRM khách hàng, AI Assistant,
  Ghi chú nội bộ / Lịch sử / Công việc và Chỉ số hội thoại (dạng tĩnh).
  =====================================================================

  Tuân thủ Section 5 & 3.5b của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - Toàn cột cuộn qua `PerfectScrollbar`, phân tách 4 khối bằng `<VDivider />`
  (không lồng VCard shadow/border bên trong khung `VLayout`).
  - Tab ghi chú nội bộ dùng `<VWindow class="disable-tab-transition">` để tránh
  cắt bóng/cắt viền của vùng tab.
  - Mọi form control dùng `AppSelect` / `AppTextField`, icon dùng `tabler-*`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - updateCustomerStatus(val): phát sự kiện `update:customerStatus` lưu outcome CRM.
  - openContactEdit() / submitContactEdit(): bật/lưu thông tin CRM khách hàng qua API.
  - submitNewTag(): phát sự kiện `addTag` gắn thẻ mới vào hội thoại.
  - submitTask(): thêm ghi chú/công việc mới và xóa ô nhập tạm.
  - toggleTask(taskId): đảo trạng thái hoàn thành công việc tĩnh.
  - watcher [rightNoteTab, props.conversation?.id]: cập nhật `PerfectScrollbar` và đóng form sửa.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `conversation`, `customerTags`, `customerStatus`, `aiSummary`,
  `aiNextActions`, `aiSmartReplies`, `internalTasks`, `interactionHistory`, `metrics`.
  - OUTPUT: emit `update:customerStatus`, `addTag`, `saveContact`, `useSmartReply`, `addTask`, `toggleTask`.
  =====================================================================
-->
<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  conversation: {
    type: Object,
    default: null,
  },
  customerTags: {
    type: Array,
    default: () => [],
  },
  customerStatus: {
    type: String,
    default: 'Khách hàng tiềm năng',
  },
  aiSummary: {
    type: String,
    default: '',
  },
  aiNextActions: {
    type: Array,
    default: () => [],
  },
  aiSmartReplies: {
    type: Array,
    default: () => [],
  },
  internalTasks: {
    type: Array,
    default: () => [],
  },
  interactionHistory: {
    type: Array,
    default: () => [],
  },
  metrics: {
    type: Array,
    default: () => [],
  },
  mediaItems: {
    type: Array,
    default: () => [],
  },
  mediaCounts: {
    type: Object,
    default: () => ({ all: 0, ai: 0, staff: 0, customer: 0 }),
  },
  mediaLoading: {
    type: Boolean,
    default: false,
  },
  savingMediaKey: {
    type: String,
    default: '',
  },
  sending: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'update:customerStatus',
  'addTag',
  'saveContact',
  'useSmartReply',
  'addTask',
  'toggleTask',
  'refreshMedia',
  'openMediaPicker',
  'sendMedia',
  'saveInboundMedia',
])

const sidebarScrollRef = ref(null)
const mediaScrollRef = ref(null)
const rightMainTab = ref('info')
const mediaOriginFilter = ref('all')
const previewDialogOpen = ref(false)
const previewMediaItem = ref(null)

const activePreviewItem = computed(() => {
  if (!previewMediaItem.value)
    return null

  const found = (props.mediaItems || []).find(item => item.key === previewMediaItem.value.key)

  return found || previewMediaItem.value
})

const rightNoteTab = ref('notes')
const newInternalNote = ref('')
const editingContact = ref(false)
const addingTag = ref(false)
const newTagText = ref('')

const contactDraft = reactive({
  phone: '',
  email: '',
  address: '',
  notes: '',
})

const mediaFilterChips = computed(() => [
  { key: 'all', label: 'Tất cả', count: Number(props.mediaCounts?.all || 0) },
  { key: 'ai', label: 'AI thiết kế', count: Number(props.mediaCounts?.ai || 0) },
  { key: 'staff', label: 'Nhân viên', count: Number(props.mediaCounts?.staff || 0) },
  { key: 'customer', label: 'Khách gửi', count: Number(props.mediaCounts?.customer || 0) },
])

const filteredMediaItems = computed(() => {
  const list = Array.isArray(props.mediaItems) ? props.mediaItems : []
  if (mediaOriginFilter.value === 'all')
    return list

  return list.filter(item => item.origin === mediaOriginFilter.value)
})

function originBadgeColor(origin) {
  if (origin === 'ai')
    return 'primary'
  if (origin === 'customer')
    return 'success'

  return 'info'
}

function originShortLabel(origin) {
  if (origin === 'ai')
    return 'AI'
  if (origin === 'customer')
    return 'Khách'

  return 'NV'
}

function formatMediaDate(iso) {
  if (!iso)
    return ''

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return ''

  return d.toLocaleString('vi-VN', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function formatMediaSize(bytes) {
  const n = Number(bytes || 0)
  if (!n)
    return ''
  if (n < 1024)
    return `${n} B`
  if (n < 1024 * 1024)
    return `${(n / 1024).toFixed(1)} KB`

  return `${(n / (1024 * 1024)).toFixed(1)} MB`
}

function openMediaPreview(item) {
  previewMediaItem.value = item
  previewDialogOpen.value = true
}

watch(
  () => [rightMainTab.value, rightNoteTab.value, mediaOriginFilter.value, props.conversation?.id, props.mediaItems.length],
  async ([, , , newConvId], [, , , oldConvId]) => {
    if (newConvId !== oldConvId) {
      editingContact.value = false
      addingTag.value = false
      mediaOriginFilter.value = 'all'
      previewDialogOpen.value = false
    }

    await nextTick()
    sidebarScrollRef.value?.ps?.update()
    mediaScrollRef.value?.ps?.update()
  },
)

const customerStatusItems = [
  'Khách hàng tiềm năng',
  'Đang đàm phán',
  'Đã chốt đơn',
  'Ngừng quan tâm',
]

function toggleContactEdit() {
  if (!editingContact.value && props.conversation) {
    contactDraft.phone = props.conversation.rawPhone || ''
    contactDraft.email = props.conversation.rawEmail || ''
    contactDraft.address = props.conversation.rawAddress || ''
    contactDraft.notes = props.conversation.rawNotes || ''
  }
  editingContact.value = !editingContact.value
}

function submitContactEdit() {
  emit('saveContact', {
    phone: contactDraft.phone.trim() || null,
    email: contactDraft.email.trim() || null,
    address: contactDraft.address.trim() || null,
    notes: contactDraft.notes.trim() || null,
  })
  editingContact.value = false
}

function submitNewTag() {
  const val = newTagText.value.trim()
  if (!val)
    return

  emit('addTag', val)
  newTagText.value = ''
  addingTag.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cập nhật trạng thái khách hàng lên component cha.
 * =====================================================================
 *
 * INPUT:
 * - value (string): trạng thái được chọn từ `AppSelect`.
 *
 * OUTPUT:
 * - void: emit `update:customerStatus`.
 * =====================================================================
 */
function updateCustomerStatus(value) {
  emit('update:customerStatus', value)
}

/**
 * =====================================================================
 * CHỨC NĂNG: Thêm ghi chú nội bộ / công việc mới từ ô nhập.
 * =====================================================================
 *
 * INPUT:
 * - Không có (đọc `newInternalNote.value`).
 *
 * OUTPUT:
 * - void: emit `addTask` kèm tiêu đề và xóa trắng ô nhập.
 * =====================================================================
 */
function submitTask() {
  const title = newInternalNote.value.trim()
  if (!title)
    return

  emit('addTask', title)
  newInternalNote.value = ''
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đánh dấu hoàn thành hoặc bỏ hoàn thành công việc nội bộ.
 * =====================================================================
 *
 * INPUT:
 * - taskId (number): ID công việc cần đảo trạng thái.
 *
 * OUTPUT:
 * - void: emit `toggleTask`.
 * =====================================================================
 */
function toggleTask(taskId) {
  emit('toggleTask', taskId)
}
</script>

<template>
  <VCol
    cols="12"
    md="4"
    class="omni-chat-col d-flex flex-column"
  >
    <template v-if="props.conversation">
      <!-- 2 Tab cố định ở đầu cột phải: Thông tin chat | Media hội thoại -->
      <VTabs
        v-model="rightMainTab"
        color="primary"
        class="omni-right-tabs flex-shrink-0 border-b"
      >
        <VTab value="info">
          <VIcon
            icon="tabler-user"
            size="18"
            class="me-2"
          />
          Thông tin
        </VTab>
        <VTab value="media">
          <VIcon
            icon="tabler-photo"
            size="18"
            class="me-2"
          />
          Media
          <VChip
            v-if="Number(props.mediaCounts?.all || 0) > 0"
            size="x-small"
            :color="rightMainTab === 'media' ? 'primary' : 'secondary'"
            variant="tonal"
            label
            class="ms-2"
          >
            {{ props.mediaCounts.all }}
          </VChip>
        </VTab>
      </VTabs>

      <VWindow
        v-model="rightMainTab"
        :touch="false"
        class="omni-right-window"
      >
        <!-- TAB 1: TOÀN BỘ THÔNG TIN CHAT HIỆN TẠI -->
        <VWindowItem
          value="info"
          class="omni-right-window-item"
        >
          <PerfectScrollbar
            ref="sidebarScrollRef"
            :options="{ wheelPropagation: false, suppressScrollX: true }"
            class="omni-chat-scroll-full"
          >
            <!-- Khối 1: Thông tin khách hàng -->
            <div class="pa-5">
              <div class="d-flex justify-space-between align-center mb-4">
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-user"
                    color="primary"
                    size="18"
                  />
                  <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
                    Thông tin khách hàng
                  </span>
                </div>

                <VBtn
                  variant="text"
                  color="primary"
                  size="small"
                  :prepend-icon="editingContact ? 'tabler-x' : 'tabler-edit'"
                  @click="toggleContactEdit"
                >
                  {{ editingContact ? 'Đóng' : 'Chỉnh sửa' }}
                </VBtn>
              </div>

              <!-- Hồ sơ cơ bản -->
              <div class="d-flex align-start justify-space-between gap-2 mb-4">
                <div class="d-flex align-center">
                  <VAvatar
                    size="46"
                    color="primary"
                    variant="tonal"
                    class="me-3 border"
                  >
                    <VImg
                      v-if="props.conversation.avatar"
                      :src="props.conversation.avatar"
                      :alt="props.conversation.name"
                      cover
                    />
                    <VIcon
                      v-else
                      icon="tabler-user"
                      size="22"
                    />
                  </VAvatar>

                  <div>
                    <div class="text-h6 font-weight-medium text-high-emphasis">
                      {{ props.conversation.name }}
                    </div>
                    <div class="d-flex align-center gap-2 text-caption text-medium-emphasis">
                      <VAvatar
                        size="20"
                        rounded
                        :style="{ background: props.conversation.brandBg }"
                      >
                        <span
                          v-if="props.conversation.platformText"
                          class="text-caption font-weight-bold text-white"
                        >
                          {{ props.conversation.platformText }}
                        </span>
                        <VIcon
                          v-else
                          :icon="props.conversation.platformIcon || 'tabler-message-circle'"
                          color="white"
                          size="13"
                        />
                      </VAvatar>
                      <span>
                        {{ props.conversation.platformName }}
                        <strong class="text-high-emphasis">{{ props.conversation.channelHandle }}</strong>
                      </span>
                    </div>
                  </div>
                </div>

                <VChip
                  size="small"
                  color="success"
                  variant="tonal"
                  label
                  prepend-icon="tabler-crown"
                  class="flex-shrink-0"
                >
                  {{ props.conversation.leadBadge || 'Khách hàng tiềm năng' }}
                </VChip>
              </div>

              <!-- Form chỉnh sửa CRM nhanh hoặc Chi tiết liên hệ -->
              <VForm
                v-if="editingContact"
                class="d-flex flex-column gap-2 mb-4"
                @submit.prevent="submitContactEdit"
              >
                <AppTextField
                  v-model="contactDraft.phone"
                  label="Số điện thoại"
                  placeholder="09xx..."
                />
                <AppTextField
                  v-model="contactDraft.email"
                  label="Email"
                  placeholder="khachhang@..."
                />
                <AppTextField
                  v-model="contactDraft.address"
                  label="Địa chỉ"
                  placeholder="Tỉnh/Thành phố..."
                />
                <AppTextField
                  v-model="contactDraft.notes"
                  label="Ghi chú CRM"
                  placeholder="Nhu cầu, đơn hàng..."
                />
                <div class="d-flex justify-end gap-2 mt-1">
                  <VBtn
                    size="small"
                    variant="tonal"
                    color="secondary"
                    @click="editingContact = false"
                  >
                    Hủy
                  </VBtn>
                  <VBtn
                    type="submit"
                    size="small"
                    color="primary"
                  >
                    Lưu hồ sơ
                  </VBtn>
                </div>
              </VForm>

              <div
                v-else
                class="d-flex flex-column gap-2 text-body-2 text-medium-emphasis mb-4"
              >
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-phone"
                    size="16"
                  />
                  <span class="text-high-emphasis">{{ props.conversation.phone }}</span>
                </div>
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-mail"
                    size="16"
                  />
                  <span class="text-high-emphasis">{{ props.conversation.email }}</span>
                </div>
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-map-pin"
                    size="16"
                  />
                  <span class="text-high-emphasis">{{ props.conversation.address }}</span>
                </div>
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-calendar"
                    size="16"
                  />
                  <span>Khách hàng từ: <strong class="text-high-emphasis">{{ props.conversation.customerSince }}</strong></span>
                </div>
              </div>

              <!-- Tags khách hàng -->
              <div class="d-flex align-center flex-wrap gap-2 pt-3 mb-4 border-t">
                <span class="text-caption font-weight-medium text-high-emphasis me-1">
                  Thẻ (Tags)
                </span>
                <VChip
                  v-for="tag in props.customerTags"
                  :key="tag"
                  size="small"
                  color="primary"
                  variant="tonal"
                  label
                >
                  {{ tag }}
                </VChip>
                <VForm
                  v-if="addingTag"
                  class="d-flex align-center gap-1"
                  @submit.prevent="submitNewTag"
                >
                  <AppTextField
                    v-model="newTagText"
                    placeholder="Tên thẻ..."
                    density="compact"
                  />
                  <VBtn
                    type="submit"
                    size="x-small"
                    color="primary"
                  >
                    Lưu
                  </VBtn>
                </VForm>
                <VChip
                  v-else
                  size="small"
                  variant="outlined"
                  color="secondary"
                  label
                  prepend-icon="tabler-plus"
                  class="cursor-pointer"
                  @click="addingTag = true"
                >
                  Thêm
                </VChip>
              </div>

              <!-- Cảm xúc & trạng thái khách hàng -->
              <VRow dense>
                <VCol cols="5">
                  <div class="text-body-2 text-medium-emphasis mb-1">
                    Cảm xúc
                  </div>
                  <div class="pa-2 rounded border d-flex align-center justify-center gap-1 text-success text-body-2 font-weight-medium omni-sentiment-box">
                    <VIcon
                      icon="tabler-mood-happy"
                      size="18"
                    />
                    <span>{{ props.conversation.sentiment || 'Tích cực' }}</span>
                  </div>
                </VCol>

                <VCol cols="7">
                  <AppSelect
                    :model-value="props.customerStatus"
                    :items="customerStatusItems"
                    label="Trạng thái khách hàng"
                    prepend-inner-icon="tabler-user-star"
                    @update:model-value="updateCustomerStatus"
                  />
                </VCol>
              </VRow>
            </div>

            <VDivider />

            <!-- Khối 2: AI Assistant -->
            <div class="pa-5">
              <div class="d-flex justify-space-between align-center mb-4">
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-sparkles"
                    color="primary"
                    size="18"
                  />
                  <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
                    AI Assistant
                  </span>
                </div>

                <VChip
                  size="small"
                  color="primary"
                  variant="tonal"
                  label
                  prepend-icon="tabler-wand"
                >
                  Tóm tắt &amp; gợi ý
                </VChip>
              </div>

              <div class="mb-3">
                <div class="d-flex align-center gap-2 text-body-2 font-weight-medium text-high-emphasis mb-1">
                  <VIcon
                    icon="tabler-file-text"
                    size="16"
                    color="primary"
                  />
                  <span>Tóm tắt hội thoại</span>
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ props.aiSummary }}
                </div>
              </div>

              <div class="mb-4">
                <div class="d-flex align-center gap-2 text-body-2 font-weight-medium text-high-emphasis mb-2">
                  <VIcon
                    icon="tabler-bulb"
                    size="16"
                    color="primary"
                  />
                  <span>Đề xuất hành động tiếp theo</span>
                </div>
                <div class="d-flex flex-column gap-2 text-body-2 text-medium-emphasis">
                  <div
                    v-for="(action, idx) in props.aiNextActions"
                    :key="idx"
                    class="d-flex align-start gap-2"
                  >
                    <VIcon
                      icon="tabler-circle-check"
                      size="16"
                      color="success"
                      class="mt-1 flex-shrink-0"
                    />
                    <span>{{ action }}</span>
                  </div>
                </div>
              </div>

              <div class="pt-3 border-t">
                <div class="d-flex align-center gap-2 text-body-2 font-weight-medium text-high-emphasis mb-3">
                  <VIcon
                    icon="tabler-message-bolt"
                    size="16"
                    color="primary"
                  />
                  <span>Gợi ý trả lời thông minh</span>
                </div>

                <div class="d-flex flex-column gap-2">
                  <div
                    v-for="(reply, rIdx) in props.aiSmartReplies"
                    :key="rIdx"
                    class="px-3 py-2 rounded border d-flex align-center justify-space-between gap-2 omni-soft-panel"
                  >
                    <div class="d-flex align-center gap-2 text-truncate text-body-2 text-high-emphasis min-w-0">
                      <VIcon
                        icon="tabler-file-description"
                        size="16"
                        color="primary"
                        class="flex-shrink-0"
                      />
                      <span class="text-truncate">{{ reply.preview }}</span>
                    </div>

                    <VBtn
                      variant="tonal"
                      color="primary"
                      size="small"
                      class="flex-shrink-0"
                      @click="emit('useSmartReply', reply)"
                    >
                      Dùng
                    </VBtn>
                  </div>
                </div>
              </div>
            </div>

            <VDivider />

            <!-- Khối 3: Ghi chú nội bộ / Lịch sử / Công việc -->
            <div class="pa-5">
              <VTabs
                v-model="rightNoteTab"
                color="primary"
                class="mb-4"
              >
                <VTab value="notes">
                  <VIcon
                    icon="tabler-note"
                    size="16"
                    class="me-1"
                  />
                  Ghi chú nội bộ
                </VTab>
                <VTab value="history">
                  <VIcon
                    icon="tabler-history"
                    size="16"
                    class="me-1"
                  />
                  Lịch sử
                </VTab>
                <VTab value="tasks">
                  <VIcon
                    icon="tabler-checklist"
                    size="16"
                    class="me-1"
                  />
                  Công việc
                </VTab>
              </VTabs>

              <VWindow
                v-model="rightNoteTab"
                class="disable-tab-transition"
              >
                <VWindowItem value="notes">
                  <VForm @submit.prevent="submitTask">
                    <AppTextField
                      v-model="newInternalNote"
                      placeholder="Thêm ghi chú nội bộ (chỉ team nhìn thấy)..."
                      class="mb-3"
                    />
                  </VForm>

                  <div class="d-flex flex-column gap-2">
                    <div
                      v-for="task in props.internalTasks"
                      :key="task.id"
                      class="d-flex align-center justify-space-between gap-2 text-body-2 cursor-pointer"
                      @click="toggleTask(task.id)"
                    >
                      <div class="d-flex align-center gap-2 text-truncate min-w-0">
                        <VIcon
                          :icon="task.done ? 'tabler-square-check-filled' : 'tabler-square'"
                          :color="task.done ? 'primary' : 'secondary'"
                          size="18"
                          class="flex-shrink-0"
                        />
                        <span
                          class="text-truncate"
                          :class="task.done ? 'text-decoration-line-through text-disabled' : 'text-high-emphasis'"
                        >
                          {{ task.title }}
                        </span>
                      </div>

                      <span class="text-caption text-disabled flex-shrink-0">
                        {{ task.time }}
                      </span>
                    </div>
                  </div>
                </VWindowItem>

                <VWindowItem value="history">
                  <div class="d-flex flex-column gap-2 text-body-2 text-medium-emphasis">
                    <div
                      v-for="item in props.interactionHistory"
                      :key="item.id"
                    >
                      • <strong class="text-high-emphasis">{{ item.time }}:</strong> {{ item.text }}
                    </div>
                  </div>
                </VWindowItem>

                <VWindowItem value="tasks">
                  <div class="text-body-2 text-medium-emphasis">
                    Đang có <strong class="text-high-emphasis">{{ props.internalTasks.filter(t => !t.done).length }} công việc</strong> cần hoàn thành cho khách hàng {{ props.conversation.name }}.
                  </div>
                </VWindowItem>
              </VWindow>
            </div>

            <VDivider />

            <!-- Khối 4: Chỉ số hội thoại -->
            <div class="pa-5">
              <div class="d-flex justify-space-between align-center mb-3">
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-chart-bar"
                    color="primary"
                    size="18"
                  />
                  <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
                    Chỉ số hội thoại
                  </span>
                </div>

                <span class="text-caption text-primary font-weight-medium cursor-pointer">
                  Chi tiết →
                </span>
              </div>

              <VRow dense>
                <VCol
                  v-for="metric in props.metrics"
                  :key="metric.label"
                  cols="6"
                  sm="3"
                >
                  <div class="pa-2 rounded border text-center h-100 d-flex flex-column justify-center align-center omni-soft-panel">
                    <div class="text-caption text-medium-emphasis mb-1">
                      {{ metric.label }}
                    </div>

                    <VChip
                      v-if="metric.isChip"
                      size="x-small"
                      :color="metric.chipColor"
                      variant="tonal"
                      label
                    >
                      {{ metric.value }}
                    </VChip>
                    <template v-else>
                      <div class="text-body-2 font-weight-medium text-high-emphasis">
                        {{ metric.value }}
                      </div>
                      <div
                        class="text-caption font-weight-medium"
                        :class="metric.noteColor"
                      >
                        {{ metric.note }}
                      </div>
                    </template>
                  </div>
                </VCol>
              </VRow>
            </div>
          </PerfectScrollbar>
        </VWindowItem>

        <!-- TAB 2: KHO MEDIA CỦA HỘI THOẠI (AI / NHÂN VIÊN / KHÁCH GỬI) -->
        <VWindowItem
          value="media"
          class="omni-right-window-item"
        >
          <div class="px-4 py-3 border-b flex-shrink-0">
            <div class="d-flex align-center justify-space-between gap-2 mb-3">
              <VBtn
                variant="tonal"
                color="primary"
                size="small"
                prepend-icon="tabler-photo-plus"
                @click="emit('openMediaPicker')"
              >
                Chọn / Tải ảnh
              </VBtn>

              <IconBtn
                size="small"
                color="secondary"
                aria-label="Làm mới danh sách media"
                :loading="props.mediaLoading"
                @click="emit('refreshMedia')"
              >
                <VIcon
                  icon="tabler-refresh"
                  size="18"
                />
              </IconBtn>
            </div>

            <div class="d-flex align-center flex-wrap gap-2">
              <VChip
                v-for="chip in mediaFilterChips"
                :key="chip.key"
                size="small"
                :variant="mediaOriginFilter === chip.key ? 'flat' : 'tonal'"
                :color="mediaOriginFilter === chip.key ? 'primary' : 'secondary'"
                label
                class="cursor-pointer"
                @click="mediaOriginFilter = chip.key"
              >
                {{ chip.label }} ({{ chip.count }})
              </VChip>
            </div>
          </div>

          <PerfectScrollbar
            ref="mediaScrollRef"
            :options="{ wheelPropagation: false, suppressScrollX: true }"
            class="omni-chat-scroll-full pa-4"
          >
            <div
              v-if="props.mediaLoading && !filteredMediaItems.length"
              class="d-flex flex-column align-center justify-center py-10"
            >
              <VProgressCircular
                indeterminate
                color="primary"
              />
              <div class="text-body-2 text-medium-emphasis mt-3">
                Đang tải tài nguyên media...
              </div>
            </div>

            <div
              v-else-if="!filteredMediaItems.length"
              class="d-flex flex-column align-center justify-center text-center py-10 px-4"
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
              <div class="text-subtitle-2 font-weight-medium text-high-emphasis mb-1">
                Chưa có ảnh hoặc tệp media nào
              </div>
              <div class="text-body-2 text-medium-emphasis">
                Ảnh do AI thiết kế, nhân viên gửi hoặc khách hàng gửi trong hội thoại này sẽ được tự động lưu tại đây.
              </div>
            </div>

            <div
              v-else
              class="omni-media-grid"
            >
              <div
                v-for="item in filteredMediaItems"
                :key="item.key"
                class="omni-media-card rounded border overflow-hidden d-flex flex-column"
              >
                <div
                  class="omni-media-card__thumb cursor-pointer"
                  @click="openMediaPreview(item)"
                >
                  <VImg
                    v-if="item.type === 'image' && (item.thumb_url || item.url)"
                    :src="item.thumb_url || item.url"
                    aspect-ratio="1"
                    cover
                  />
                  <div
                    v-else
                    class="omni-media-card__file d-flex flex-column align-center justify-center h-100 text-medium-emphasis pa-3"
                  >
                    <VIcon
                      icon="tabler-file"
                      size="28"
                    />
                    <span class="text-caption mt-1 text-truncate w-100 text-center">
                      {{ item.name }}
                    </span>
                  </div>

                  <VChip
                    size="x-small"
                    :color="originBadgeColor(item.origin)"
                    variant="flat"
                    label
                    class="omni-media-card__badge"
                  >
                    {{ originShortLabel(item.origin) }}
                  </VChip>

                  <VChip
                    v-if="item.is_draft"
                    size="x-small"
                    color="warning"
                    variant="flat"
                    label
                    class="omni-media-card__draft"
                  >
                    Nháp
                  </VChip>
                </div>

                <div class="pa-2 d-flex flex-column gap-1 flex-grow-1 justify-space-between">
                  <div>
                    <div
                      class="text-caption font-weight-medium text-high-emphasis text-truncate"
                      :title="item.name"
                    >
                      {{ item.name }}
                    </div>
                    <div class="text-caption text-disabled text-truncate">
                      {{ formatMediaDate(item.created_at) || item.origin_label }}
                    </div>
                  </div>

                  <div class="d-flex align-center justify-end gap-1 mt-1">
                    <IconBtn
                      v-if="item.origin === 'customer' && !item.is_saved_media"
                      size="x-small"
                      color="success"
                      aria-label="Lưu về thư viện Media"
                      :loading="props.savingMediaKey === item.key"
                      @click="emit('saveInboundMedia', item)"
                    >
                      <VIcon
                        icon="tabler-bookmark-plus"
                        size="16"
                      />
                      <VTooltip
                        activator="parent"
                        location="top"
                      >
                        Lưu về Media
                      </VTooltip>
                    </IconBtn>

                    <IconBtn
                      size="x-small"
                      color="secondary"
                      aria-label="Xem chi tiết ảnh"
                      @click="openMediaPreview(item)"
                    >
                      <VIcon
                        icon="tabler-eye"
                        size="16"
                      />
                      <VTooltip
                        activator="parent"
                        location="top"
                      >
                        Xem lớn
                      </VTooltip>
                    </IconBtn>

                    <IconBtn
                      size="x-small"
                      color="primary"
                      aria-label="Gửi ảnh này cho khách"
                      :disabled="props.sending"
                      @click="emit('sendMedia', item)"
                    >
                      <VIcon
                        icon="tabler-send"
                        size="16"
                      />
                      <VTooltip
                        activator="parent"
                        location="top"
                      >
                        Gửi cho khách
                      </VTooltip>
                    </IconBtn>
                  </div>
                </div>
              </div>
            </div>
          </PerfectScrollbar>
        </VWindowItem>
      </VWindow>
    </template>
    <div
      v-else
      class="h-100 d-flex align-center justify-center pa-6 text-body-2 text-medium-emphasis text-center"
    >
      Chưa chọn cuộc hội thoại để hiển thị hồ sơ CRM.
    </div>

    <!-- Dialog xem trước & thao tác chi tiết 1 media -->
    <VDialog
      v-model="previewDialogOpen"
      max-width="760"
    >
      <AppDialogLayout
        v-if="activePreviewItem"
        :title="activePreviewItem.name || 'Xem trước media'"
        :subtitle="`${activePreviewItem.origin_label}${activePreviewItem.is_draft ? ' • Bản nháp AI' : ''}`"
        close-label="Đóng xem trước media"
        @close="previewDialogOpen = false"
      >
        <VCardText>
          <div class="omni-preview-stage rounded border overflow-hidden mb-4">
            <VImg
              v-if="activePreviewItem.type === 'image' && activePreviewItem.url"
              :src="activePreviewItem.url"
              max-height="420"
              contain
            />
            <div
              v-else
              class="d-flex flex-column align-center justify-center py-12 text-medium-emphasis"
            >
              <VIcon
                icon="tabler-file"
                size="42"
              />
              <span class="text-body-2 mt-2">{{ activePreviewItem.name }}</span>
            </div>
          </div>

          <div class="d-flex flex-wrap align-center gap-2 mb-3">
            <VChip
              size="small"
              :color="originBadgeColor(activePreviewItem.origin)"
              variant="tonal"
              label
            >
              {{ activePreviewItem.origin_label }}
            </VChip>
            <VChip
              v-if="activePreviewItem.is_saved_media"
              size="small"
              color="secondary"
              variant="tonal"
              prepend-icon="tabler-database"
              label
            >
              Đã lưu Media #{{ activePreviewItem.media_asset_id }}
            </VChip>
            <VChip
              v-if="activePreviewItem.width && activePreviewItem.height"
              size="small"
              color="secondary"
              variant="tonal"
              label
            >
              {{ activePreviewItem.width }} × {{ activePreviewItem.height }}
            </VChip>
            <VChip
              v-if="activePreviewItem.size"
              size="small"
              color="secondary"
              variant="tonal"
              label
            >
              {{ formatMediaSize(activePreviewItem.size) }}
            </VChip>
          </div>

          <div
            v-if="activePreviewItem.ai_prompt"
            class="pa-3 rounded border omni-soft-panel"
          >
            <div class="text-caption font-weight-medium text-medium-emphasis mb-1">
              Prompt AI thiết kế:
            </div>
            <div class="text-body-2 text-high-emphasis">
              {{ activePreviewItem.ai_prompt }}
            </div>
          </div>
        </VCardText>

        <template #footer>
          <VCardActions class="justify-end">
            <VBtn
              variant="tonal"
              color="secondary"
              @click="previewDialogOpen = false"
            >
              Đóng
            </VBtn>
            <VBtn
              v-if="activePreviewItem.origin === 'customer' && !activePreviewItem.is_saved_media"
              variant="tonal"
              color="success"
              prepend-icon="tabler-bookmark-plus"
              :loading="props.savingMediaKey === activePreviewItem.key"
              @click="emit('saveInboundMedia', activePreviewItem)"
            >
              Lưu về Media
            </VBtn>
            <VBtn
              variant="flat"
              color="primary"
              prepend-icon="tabler-send"
              :loading="props.sending"
              @click="emit('sendMedia', activePreviewItem); previewDialogOpen = false"
            >
              Gửi cho khách
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </VCol>
</template>

<style scoped>
.omni-right-tabs {
  flex: 0 0 auto !important;
}

.omni-right-tabs :deep(.v-tab) {
  flex: 1 1 0%;
  max-inline-size: none;
}

.omni-right-window {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  min-block-size: 0;
  overflow: hidden !important;
}

.omni-right-window :deep(.v-window__container) {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100% !important;
  min-block-size: 0;
  overflow: hidden;
}

.omni-right-window-item {
  display: flex;
  flex: 1 1 0%;
  flex-direction: column;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.omni-right-window-item :deep(.omni-chat-scroll-full) {
  position: relative;
  flex: 1 1 0%;
  block-size: auto;
  min-block-size: 0;
  overflow: hidden;
}

.omni-media-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.omni-media-card {
  background-color: rgb(var(--v-theme-surface));
  min-inline-size: 0;
}

.omni-media-card__thumb {
  position: relative;
  aspect-ratio: 1;
  background-color: rgba(var(--v-theme-on-surface), 0.04);
}

.omni-media-card__badge {
  position: absolute;
  inset-block-start: 6px;
  inset-inline-start: 6px;
}

.omni-media-card__draft {
  position: absolute;
  inset-block-start: 6px;
  inset-inline-end: 6px;
}

.omni-preview-stage {
  background-color: rgba(var(--v-theme-on-surface), 0.04);
}

.omni-soft-panel {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.omni-sentiment-box {
  background-color: rgba(var(--v-theme-success), 0.08);
  border-color: rgba(var(--v-theme-success), 0.28) !important;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
