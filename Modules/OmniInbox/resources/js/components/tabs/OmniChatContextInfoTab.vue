<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Thông tin" bên trong cột ngữ cảnh `OmniChatContextSidebar.vue`.
  =====================================================================

  Gồm 3 khối phân tách bằng `<VDivider />` bên trong `PerfectScrollbar`:
  1. Thông tin CRM khách hàng, chỉnh sửa nhanh, Tags, Cảm xúc & Trạng thái.
  2. Khối 4 tab: AI Assistant, Công việc, Ghi chú nội bộ, Lịch sử.
  3. Chỉ số hội thoại.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - toggleContactEdit() / submitContactEdit(): Bật & lưu form CRM nhanh.
  - submitNewTag() / submitTask() / updateCustomerStatus() / toggleTask().
  - resetTransientForms() / updateScroll(): Expose cho sidebar cha.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `conversation`, `customerTags`, `customerStatus`, `aiSummary`,
  `aiNextActions`, `internalTasks`, `interactionHistory`, `metrics`.
  - OUTPUT: Emit `update:customerStatus`, `addTag`, `saveContact`,
  `addTask`, `toggleTask`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import OmniChatRollingSummaryCard from '../chat/OmniChatRollingSummaryCard.vue'

const props = defineProps({
  conversation: {
    type: Object,
    required: true,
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
  aiInsightsMeta: {
    type: Object,
    default: null,
  },
  rollingSummary: {
    type: Object,
    default: null,
  },
  workChecklist: {
    type: Object,
    default: () => ({
      stages: [],
      extra_tasks: [],
      completed_stages_count: 0,
      total_stages_count: 3,
    }),
  },
  internalNotes: {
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
  markingSeen: {
    type: Boolean,
    default: false,
  },
  aiInsightsRefreshing: {
    type: Boolean,
    default: false,
  },
  rollingSummaryRefreshing: {
    type: Boolean,
    default: false,
  },
  workChecklistSaving: {
    type: Boolean,
    default: false,
  },
  noteSaving: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'update:customerStatus',
  'updateTraining',
  'addTag',
  'saveContact',
  'markSeen',
  'refreshAiInsights',
  'refreshRollingSummary',
  'toggleWorkStage',
  'addTask',
  'toggleTask',
  'deleteTask',
  'addNote',
  'deleteNote',
])

const TRAINING_COMMAND_HINTS = [
  { cmd: '@tag AI / Reply tin AI', desc: 'Hỏi thử cách tư vấn hoặc góp ý sửa trực tiếp bằng ngôn ngữ tự nhiên' },
  { cmd: '/ok · /huy', desc: 'Duyệt & lưu bản nháp vừa dạy / Hủy bản nháp chờ duyệt' },
  { cmd: '/qa [@domain] <nội dung>', desc: 'Dạy nhanh cặp Hỏi–Đáp (đọc 10 tin trên)' },
  { cmd: '/guide [@domain] <quy chuẩn>', desc: 'Dạy quy chuẩn kỹ thuật' },
  { cmd: '/rule [@domain] <quy tắc>', desc: 'Dạy nguyên tắc hành vi bắt buộc' },
  { cmd: '/sua #<id> <mới>', desc: 'Sửa mục tri thức theo ID' },
  { cmd: '/xoa #<id>', desc: 'Tạm tắt mục tri thức theo ID' },
  { cmd: '/list [domain|từ khóa]', desc: 'Liệt kê tri thức gần đây' },
  { cmd: '/test [@tuvan|@thietke] <câu>', desc: 'Test Agent sau mốc /reset' },
  { cmd: '/reset · /help', desc: 'Xóa ngữ cảnh test / Xem hướng dẫn' },
]

/**
 * CHỨC NĂNG: Bật/tắt chế độ Phòng Train AI cho hội thoại hiện tại.
 * INPUT: val (boolean). OUTPUT: void (emit `updateTraining`).
 */
function toggleTrainingRoom(val) {
  emit('updateTraining', { isTraining: Boolean(val) })
}

/**
 * CHỨC NĂNG: Bật/tắt chế độ Phòng Điều hành Trung tâm (Center Agent) cho hội thoại hiện tại.
 * INPUT: val (boolean). OUTPUT: void (emit `updateTraining`).
 */
function toggleExecutiveRoom(val) {
  emit('updateTraining', { isExecutiveRoom: Boolean(val) })
}

/**
 * CHỨC NĂNG: Bật/tắt tùy chọn chỉ trả lời khi @tag Bot / Reply AI trong Group Điều hành.
 * INPUT: val (boolean). OUTPUT: void (emit `updateTraining`).
 */
function toggleExecutiveRequireMention(val) {
  emit('updateTraining', { executiveRequireMention: Boolean(val) })
}

/**
 * CHỨC NĂNG: Bật/tắt cờ tự động duyệt bài học từ Chủ shop trong Phòng Train.
 * INPUT: val (boolean). OUTPUT: void (emit `updateTraining`).
 */
function toggleAutoApproveTraining(val) {
  emit('updateTraining', { autoApproveOwnerTraining: Boolean(val) })
}

const customerStatusItems = [
  'Khách hàng tiềm năng',
  'Đang đàm phán',
  'Đã chốt đơn',
  'Ngừng quan tâm',
]

const STAGE_BADGE_META = {
  collect_customer_info: { label: '1. Lấy thông tin', color: 'info' },
  consult_and_close: { label: '2. Chốt đơn', color: 'primary' },
  after_sales_care: { label: '3. Về sau', color: 'success' },
}

const CATEGORY_BADGE_META = {
  sales: { label: 'Tư vấn', color: 'primary' },
  crm: { label: 'CRM', color: 'info' },
  ops: { label: 'Vận hành', color: 'warning' },
}

const sidebarScrollRef = ref(null)
const rightNoteTab = ref('ai')
const newTaskTitle = ref('')
const newInternalNote = ref('')
const editingContact = ref(false)
const addingTag = ref(false)
const newTagText = ref('')

const workStages = computed(() => (Array.isArray(props.workChecklist?.stages) ? props.workChecklist.stages : []))
const extraTasks = computed(() => (Array.isArray(props.workChecklist?.extra_tasks) ? props.workChecklist.extra_tasks : []))
const completedStagesCount = computed(() => Number(props.workChecklist?.completed_stages_count || 0))
const totalStagesCount = computed(() => Number(props.workChecklist?.total_stages_count || workStages.value.length || 3))

const stageProgressPercent = computed(() => (
  totalStagesCount.value > 0
    ? Math.round((completedStagesCount.value / totalStagesCount.value) * 100)
    : 0
))

const contactDraft = reactive({
  phone: '',
  email: '',
  address: '',
  notes: '',
})

/**
 * CHỨC NĂNG: Mở/đóng form chỉnh sửa nhanh thông tin liên hệ CRM của khách.
 */
function toggleContactEdit() {
  if (!editingContact.value && props.conversation) {
    contactDraft.phone = props.conversation.rawPhone || ''
    contactDraft.email = props.conversation.rawEmail || ''
    contactDraft.address = props.conversation.rawAddress || ''
    contactDraft.notes = props.conversation.rawNotes || ''
  }
  editingContact.value = !editingContact.value
}

/**
 * CHỨC NĂNG: Gửi thông tin liên hệ đã chỉnh sửa lên cha để lưu API.
 */
function submitContactEdit() {
  emit('saveContact', {
    phone: contactDraft.phone.trim() || null,
    email: contactDraft.email.trim() || null,
    address: contactDraft.address.trim() || null,
    notes: contactDraft.notes.trim() || null,
  })
  editingContact.value = false
}

/**
 * CHỨC NĂNG: Thêm thẻ phân loại mới vào hội thoại.
 */
function submitNewTag() {
  const val = newTagText.value.trim()
  if (!val)
    return

  emit('addTag', val)
  newTagText.value = ''
  addingTag.value = false
}

/**
 * CHỨC NĂNG: Cập nhật trạng thái khách hàng lên component cha.
 */
function updateCustomerStatus(value) {
  emit('update:customerStatus', value)
}

/**
 * CHỨC NĂNG: Thêm công việc phát sinh mới cho hội thoại.
 */
function submitTask() {
  const title = newTaskTitle.value.trim()
  if (!title)
    return

  emit('addTask', title)
  newTaskTitle.value = ''
}

/**
 * CHỨC NĂNG: Đảo trạng thái hoàn thành công việc phát sinh.
 */
function toggleTask(taskId) {
  emit('toggleTask', taskId)
}

/**
 * CHỨC NĂNG: Lưu ghi chú nội bộ mới cho hội thoại.
 */
function submitInternalNote() {
  const content = newInternalNote.value.trim()
  if (!content)
    return

  emit('addNote', content)
  newInternalNote.value = ''
}

/**
 * CHỨC NĂNG: Trả về nhãn & màu hiển thị cho mã chặng bộ sườn (`stage_key`).
 */
function stageBadgeFor(stageKey) {
  return STAGE_BADGE_META[stageKey] || null
}

/**
 * CHỨC NĂNG: Trả về nhãn & màu hiển thị cho nhóm hành động (`category`).
 */
function categoryBadgeFor(category) {
  return CATEGORY_BADGE_META[category] || null
}

/**
 * CHỨC NĂNG: Đóng các form tạm khi chuyển hội thoại khác.
 */
function resetTransientForms() {
  editingContact.value = false
  addingTag.value = false
  newTagText.value = ''
  newTaskTitle.value = ''
  newInternalNote.value = ''
}

/**
 * CHỨC NĂNG: Cập nhật lại kích thước thanh cuộn `PerfectScrollbar`.
 */
async function updateScroll() {
  await nextTick()
  sidebarScrollRef.value?.ps?.update()
}

watch(rightNoteTab, () => {
  updateScroll()
})

watch(() => props.conversation?.isTraining, () => {
  updateScroll()
})

defineExpose({
  resetTransientForms,
  updateScroll,
})
</script>

<template>
  <PerfectScrollbar
    ref="sidebarScrollRef"
    :options="{ wheelPropagation: false, suppressScrollX: true }"
    class="omni-chat-scroll-full"
  >
    <!-- Khối 1: Thông tin khách hàng & Phòng Train AI -->
    <div class="pa-5">
      <template v-if="!conversation.isTraining && !conversation.isExecutiveRoom">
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
                v-if="conversation.avatar"
                :src="conversation.avatar"
                :alt="conversation.name"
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
                {{ conversation.name }}
              </div>
              <div class="d-flex align-center gap-2 text-caption text-medium-emphasis">
                <VAvatar
                  size="20"
                  rounded
                  :style="{ background: conversation.brandBg }"
                >
                  <span
                    v-if="conversation.platformText"
                    class="text-caption font-weight-bold text-white"
                  >
                    {{ conversation.platformText }}
                  </span>
                  <VIcon
                    v-else
                    :icon="conversation.platformIcon || 'tabler-message-circle'"
                    color="white"
                    size="13"
                  />
                </VAvatar>
                <span>
                  {{ conversation.platformName }}
                  <strong class="text-high-emphasis">{{ conversation.channelHandle }}</strong>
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
            {{ conversation.leadBadge || 'Khách hàng tiềm năng' }}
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
            <span class="text-high-emphasis">{{ conversation.phone }}</span>
          </div>
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-mail"
              size="16"
            />
            <span class="text-high-emphasis">{{ conversation.email }}</span>
          </div>
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-map-pin"
              size="16"
            />
            <span class="text-high-emphasis">{{ conversation.address }}</span>
          </div>
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-calendar"
              size="16"
            />
            <span>Khách hàng từ: <strong class="text-high-emphasis">{{ conversation.customerSince }}</strong></span>
          </div>
        </div>

        <!-- Tags khách hàng -->
        <div class="d-flex align-center flex-wrap gap-2 pt-3 mb-4 border-t">
          <span class="text-caption font-weight-medium text-high-emphasis me-1">
            Thẻ (Tags)
          </span>
          <VChip
            v-for="tag in customerTags"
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
              <span>{{ conversation.sentiment || 'Tích cực' }}</span>
            </div>
          </VCol>

          <VCol cols="7">
            <AppSelect
              :model-value="customerStatus"
              :items="customerStatusItems"
              label="Trạng thái khách hàng"
              prepend-inner-icon="tabler-user-star"
              @update:model-value="updateCustomerStatus"
            />
          </VCol>
        </VRow>
      </template>

      <!-- Khối cấu hình Phòng Train AI qua Group Zalo -->
      <div
        class="pa-3 rounded-lg border bg-var-theme-surface"
        :class="{ 'mt-4': !conversation.isTraining && !conversation.isExecutiveRoom }"
      >
        <div class="d-flex align-center justify-space-between gap-2">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-school"
              :color="conversation.isTraining ? 'primary' : 'secondary'"
              size="18"
            />
            <span class="text-body-2 font-weight-semibold text-high-emphasis">
              Phòng Train AI
            </span>
          </div>
          <VSwitch
            :model-value="Boolean(conversation.isTraining)"
            color="primary"
            density="compact"
            inset
            hide-details
            @update:model-value="toggleTrainingRoom"
          />
        </div>

        <div class="text-caption text-medium-emphasis mt-1">
          Khi bật: cô lập khỏi bộ đếm chưa đọc/cảnh báo, không ghi CRM, Bot im lặng khi chat thường và chỉ phản hồi khi <code>@tag</code>, Reply tin AI hoặc gõ lệnh <code>/</code> (như <code>/ok</code>).
        </div>

        <template v-if="conversation.isTraining">
          <VDivider class="my-2" />

          <div class="d-flex align-center justify-space-between gap-2 mb-2">
            <span class="text-caption font-weight-medium text-high-emphasis">
              Tự động duyệt bài học từ Chủ shop
            </span>
            <VSwitch
              :model-value="conversation.autoApproveOwnerTraining !== false"
              color="success"
              density="compact"
              inset
              hide-details
              @update:model-value="toggleAutoApproveTraining"
            />
          </div>

          <div class="text-caption font-weight-semibold text-medium-emphasis mb-1">
            Bảng lệnh nhanh (chỉ UID Chủ shop):
          </div>
          <div class="d-flex flex-column gap-1">
            <div
              v-for="item in TRAINING_COMMAND_HINTS"
              :key="item.cmd"
              class="text-caption d-flex flex-column"
            >
              <code class="text-primary font-weight-medium">{{ item.cmd }}</code>
              <span class="text-medium-emphasis">{{ item.desc }}</span>
            </div>
          </div>
        </template>
      </div>
      <!-- Khối cấu hình Phòng Điều hành Trung tâm (Center Agent cho Chủ shop) -->
      <div class="pa-3 rounded-lg border bg-var-theme-surface mt-3">
        <div class="d-flex align-center justify-space-between gap-2">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-shield-lock"
              :color="conversation.isExecutiveRoom ? 'warning' : 'secondary'"
              size="18"
            />
            <span class="text-body-2 font-weight-semibold text-high-emphasis">
              Phòng Điều hành (Center Agent)
            </span>
          </div>
          <VSwitch
            :model-value="Boolean(conversation.isExecutiveRoom)"
            color="warning"
            density="compact"
            inset
            hide-details
            @update:model-value="toggleExecutiveRoom"
          />
        </div>

        <div class="text-caption text-medium-emphasis mt-1">
          Khi bật: chỉ UID trong <code>owner_zalo_uids</code> mới gọi được Center Agent để hỏi doanh thu, công nợ, đơn trễ, xem các ô chat hoặc dặn luật vào <code>noi_bo_quan_ly</code> (gõ <code>/reset</code> để làm mới mạch).
        </div>

        <template v-if="conversation.isExecutiveRoom">
          <VDivider class="my-2" />

          <div
            v-if="conversation.isGroup"
            class="d-flex align-center justify-space-between gap-2"
          >
            <span class="text-caption font-weight-medium text-high-emphasis">
              Chỉ trả lời khi @tag Bot / Reply AI
            </span>
            <VSwitch
              :model-value="Boolean(conversation.executiveRequireMention)"
              color="warning"
              density="compact"
              inset
              hide-details
              @update:model-value="toggleExecutiveRequireMention"
            />
          </div>

          <OmniChatRollingSummaryCard
            v-if="!conversation.isTraining"
            :rolling-summary="rollingSummary"
            :refreshing="rollingSummaryRefreshing"
            class="mt-3"
            @refresh="emit('refreshRollingSummary')"
          />
        </template>
      </div>
    </div>

    <template v-if="!conversation.isTraining && !conversation.isExecutiveRoom">
      <VDivider />

      <!-- Khối 2: 4 Tab (AI Assistant / Công việc / Ghi chú nội bộ / Lịch sử) -->
      <div class="pa-5">
        <VTabs
          v-model="rightNoteTab"
          color="primary"
          density="compact"
          show-arrows
          class="omni-info-subtabs mb-4"
        >
          <VTab value="ai">
            <VIcon
              icon="tabler-sparkles"
              size="16"
              class="me-1"
            />
            AI Assistant
          </VTab>
          <VTab value="tasks">
            <VIcon
              icon="tabler-checklist"
              size="16"
              class="me-1"
            />
            Công việc
          </VTab>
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
        </VTabs>

        <VWindow
          v-model="rightNoteTab"
          :touch="false"
          class="disable-tab-transition"
        >
          <VWindowItem value="ai">
            <div class="d-flex justify-space-between align-center gap-2 mb-3">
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

              <VBtn
                size="x-small"
                color="primary"
                variant="tonal"
                prepend-icon="tabler-refresh"
                :loading="aiInsightsRefreshing"
                @click="emit('refreshAiInsights')"
              >
                Phân tích lại
              </VBtn>
            </div>

            <div
              v-if="conversation.unseenSinceCheckpointCount > 0 || conversation.staffLastSeenTimeLabel || aiInsightsMeta?.windowRange"
              class="d-flex flex-wrap align-center justify-space-between gap-2 pa-2 rounded border omni-soft-panel mb-4"
            >
              <div class="d-flex flex-wrap align-center gap-1">
                <VChip
                  v-if="conversation.unseenSinceCheckpointCount > 0"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  label
                  prepend-icon="tabler-bookmark"
                >
                  Chưa xem • {{ conversation.unseenSinceCheckpointCount }} tin mới
                </VChip>
                <VChip
                  v-else-if="conversation.staffLastSeenTimeLabel"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  label
                  prepend-icon="tabler-checks"
                >
                  Đã xem • {{ conversation.staffLastSeenTimeLabel }}
                </VChip>

                <VChip
                  v-if="aiInsightsMeta?.windowRange"
                  size="x-small"
                  color="secondary"
                  variant="tonal"
                  label
                  prepend-icon="tabler-clock"
                >
                  Đợt {{ aiInsightsMeta.windowRange }}
                </VChip>
              </div>

              <VBtn
                v-if="conversation.unseenSinceCheckpointCount > 0"
                size="x-small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-check"
                :loading="markingSeen"
                @click="emit('markSeen')"
              >
                Đánh dấu đã xem
              </VBtn>
            </div>

            <div class="mb-4">
              <div class="d-flex align-center justify-space-between gap-2 text-body-2 font-weight-medium text-high-emphasis mb-1">
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-file-text"
                    size="16"
                    color="primary"
                  />
                  <span>Tóm tắt hội thoại</span>
                </div>
                <span
                  v-if="aiInsightsMeta?.updatedAtLabel"
                  class="text-caption text-disabled font-weight-regular"
                >
                  Cập nhật {{ aiInsightsMeta.updatedAtLabel }}
                </span>
              </div>
              <div class="text-body-2 text-medium-emphasis">
                {{ aiSummary }}
              </div>
            </div>

            <OmniChatRollingSummaryCard
              :rolling-summary="rollingSummary"
              :refreshing="rollingSummaryRefreshing"
              class="mb-4"
              @refresh="emit('refreshRollingSummary')"
            />

            <div>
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
                  v-for="(action, idx) in aiNextActions"
                  :key="idx"
                  class="pa-2 rounded border omni-soft-panel d-flex align-start gap-2"
                >
                  <VIcon
                    :icon="action?.priority === 'high' ? 'tabler-alert-circle' : 'tabler-circle-check'"
                    size="16"
                    :color="action?.priority === 'high' ? 'warning' : 'success'"
                    class="mt-1 flex-shrink-0"
                  />
                  <div class="min-w-0 flex-grow-1">
                    <div class="text-body-2 text-high-emphasis">
                      {{ typeof action === 'string' ? action : action.title }}
                    </div>
                    <div
                      v-if="typeof action === 'object' && !action.isFallback"
                      class="d-flex flex-wrap align-center gap-1 mt-1"
                    >
                      <VChip
                        v-if="stageBadgeFor(action.stage_key)"
                        size="x-small"
                        :color="stageBadgeFor(action.stage_key).color"
                        variant="tonal"
                        label
                      >
                        {{ stageBadgeFor(action.stage_key).label }}
                      </VChip>
                      <VChip
                        v-if="categoryBadgeFor(action.category)"
                        size="x-small"
                        :color="categoryBadgeFor(action.category).color"
                        variant="outlined"
                        label
                      >
                        {{ categoryBadgeFor(action.category).label }}
                      </VChip>
                      <VChip
                        v-if="action.priority === 'high'"
                        size="x-small"
                        color="error"
                        variant="tonal"
                        label
                      >
                        Ưu tiên cao
                      </VChip>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </VWindowItem>

          <VWindowItem value="tasks">
            <div class="d-flex justify-space-between align-center mb-2">
              <span class="text-body-2 font-weight-medium text-high-emphasis">
                Bộ sườn 3 chặng hội thoại
              </span>
              <VChip
                size="x-small"
                :color="completedStagesCount === totalStagesCount ? 'success' : 'primary'"
                variant="tonal"
                label
              >
                {{ completedStagesCount }}/{{ totalStagesCount }} chặng
              </VChip>
            </div>

            <VProgressLinear
              :model-value="stageProgressPercent"
              :color="completedStagesCount === totalStagesCount ? 'success' : 'primary'"
              height="6"
              rounded
              class="mb-3"
            />

            <div class="d-flex flex-column gap-2 mb-4">
              <div
                v-for="stage in workStages"
                :key="stage.key"
                class="pa-2 rounded border d-flex align-start gap-2 cursor-pointer omni-soft-panel"
                :class="{ 'opacity-75': workChecklistSaving }"
                @click="emit('toggleWorkStage', stage)"
              >
                <VIcon
                  :icon="stage.done ? 'tabler-square-check-filled' : 'tabler-square'"
                  :color="stage.done ? 'success' : 'secondary'"
                  size="19"
                  class="mt-1 flex-shrink-0"
                />
                <div class="min-w-0 flex-grow-1">
                  <div class="d-flex flex-wrap align-center justify-space-between gap-1">
                    <span
                      class="text-body-2 font-weight-medium"
                      :class="stage.done ? 'text-decoration-line-through text-disabled' : 'text-high-emphasis'"
                    >
                      {{ stage.order }}. {{ stage.title }}
                    </span>

                    <VChip
                      v-if="stage.source === 'staff'"
                      size="x-small"
                      color="primary"
                      variant="tonal"
                      label
                      prepend-icon="tabler-lock"
                    >
                      Nhân viên chốt
                    </VChip>
                    <VChip
                      v-else-if="stage.source === 'ai' && stage.done"
                      size="x-small"
                      color="success"
                      variant="tonal"
                      label
                      prepend-icon="tabler-sparkles"
                    >
                      AI nhận diện
                    </VChip>
                  </div>
                  <div class="text-caption text-medium-emphasis mt-1">
                    {{ stage.description }}
                  </div>
                </div>
              </div>
            </div>

            <VDivider class="mb-3" />

            <div class="text-body-2 font-weight-medium text-high-emphasis mb-2">
              Công việc phát sinh
            </div>

            <VForm @submit.prevent="submitTask">
              <AppTextField
                v-model="newTaskTitle"
                placeholder="Thêm công việc phát sinh rồi nhấn Enter..."
                :disabled="workChecklistSaving"
                class="mb-3"
              />
            </VForm>

            <div
              v-if="extraTasks.length"
              class="d-flex flex-column gap-2"
            >
              <div
                v-for="task in extraTasks"
                :key="task.id"
                class="d-flex align-center justify-space-between gap-2 text-body-2"
              >
                <div
                  class="d-flex align-center gap-2 text-truncate min-w-0 cursor-pointer flex-grow-1"
                  @click="toggleTask(task.id)"
                >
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

                <div class="d-flex align-center gap-1 flex-shrink-0">
                  <span class="text-caption text-disabled">
                    {{ task.time }}
                  </span>
                  <IconBtn
                    size="x-small"
                    color="secondary"
                    aria-label="Xóa công việc"
                    @click.stop="emit('deleteTask', task.id)"
                  >
                    <VIcon
                      icon="tabler-trash"
                      size="14"
                    />
                  </IconBtn>
                </div>
              </div>
            </div>
            <div
              v-else
              class="text-caption text-disabled"
            >
              Chưa có công việc phát sinh nào cho hội thoại này.
            </div>
          </VWindowItem>

          <VWindowItem value="notes">
            <VForm
              class="mb-3"
              @submit.prevent="submitInternalNote"
            >
              <AppTextarea
                v-model="newInternalNote"
                rows="2"
                auto-grow
                placeholder="Nhập ghi chú nội bộ (chỉ team nhìn thấy)..."
                class="mb-2"
              />
              <div class="d-flex justify-end">
                <VBtn
                  size="small"
                  color="primary"
                  type="submit"
                  prepend-icon="tabler-note"
                  :loading="noteSaving"
                  :disabled="!newInternalNote.trim()"
                >
                  Lưu ghi chú
                </VBtn>
              </div>
            </VForm>

            <div
              v-if="internalNotes.length"
              class="d-flex flex-column gap-2"
            >
              <div
                v-for="note in internalNotes"
                :key="note.id"
                class="pa-3 rounded border omni-soft-panel"
              >
                <div class="d-flex justify-space-between align-center gap-2 mb-1">
                  <span class="text-caption font-weight-medium text-high-emphasis">
                    {{ note.user_name }}
                  </span>
                  <div class="d-flex align-center gap-1">
                    <span class="text-caption text-disabled">
                      {{ note.timeLabel }}
                    </span>
                    <IconBtn
                      size="x-small"
                      color="secondary"
                      aria-label="Xóa ghi chú"
                      @click="emit('deleteNote', note.id)"
                    >
                      <VIcon
                        icon="tabler-trash"
                        size="14"
                      />
                    </IconBtn>
                  </div>
                </div>
                <div class="text-body-2 text-medium-emphasis whitespace-pre-wrap">
                  {{ note.content }}
                </div>
              </div>
            </div>
            <div
              v-else
              class="text-body-2 text-medium-emphasis"
            >
              Chưa có ghi chú nội bộ cho khách hàng {{ conversation.name }}.
            </div>
          </VWindowItem>

          <VWindowItem value="history">
            <div class="d-flex flex-column gap-2 text-body-2 text-medium-emphasis">
              <div
                v-for="item in interactionHistory"
                :key="item.id"
              >
                • <strong class="text-high-emphasis">{{ item.time }}:</strong> {{ item.text }}
              </div>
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
            v-for="metric in metrics"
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
    </template>
  </PerfectScrollbar>
</template>

<style scoped>
.omni-soft-panel {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.omni-sentiment-box {
  background-color: rgba(var(--v-theme-success), 0.08);
  border-color: rgba(var(--v-theme-success), 0.28) !important;
}

.omni-info-subtabs :deep(.v-tab) {
  min-inline-size: auto;
  padding-inline: 10px;
  font-size: 0.8125rem;
}

.whitespace-pre-wrap {
  white-space: pre-wrap;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
