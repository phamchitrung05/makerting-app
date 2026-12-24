<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Thông tin" bên trong cột ngữ cảnh `OmniChatContextSidebar.vue`.
  =====================================================================

  Gồm 3 khối phân tách bằng `<VDivider />` bên trong `PerfectScrollbar`:
  1. Thông tin CRM khách hàng, chỉnh sửa nhanh, Tags, Cảm xúc, Trạng thái & `OmniChatTrainingRoomCard`.
  2. Khối 4 tab: `OmniChatAiInsightsPanel`, `OmniChatWorkChecklistPanel`, `OmniChatInternalNotesPanel`, Lịch sử.
  3. Chỉ số hội thoại.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `conversation`, `customerTags`, `customerStatus`, `aiSummary`, `aiNextActions`, `aiInsightsMeta`, `workChecklist`, `internalNotes`, `interactionHistory`, `metrics`.
  - OUTPUT: Emit `update:customerStatus`, `updateTraining`, `addTag`, `saveContact`, `markSeen`, `refreshAiInsights`, `toggleWorkStage`, `addTask`, `toggleTask`, `deleteTask`, `addNote`, `deleteNote`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { nextTick, reactive, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import OmniChatAiInsightsPanel from '../chat/OmniChatAiInsightsPanel.vue'
import OmniChatInternalNotesPanel from '../chat/OmniChatInternalNotesPanel.vue'
import OmniChatWorkChecklistPanel from '../chat/OmniChatWorkChecklistPanel.vue'
import OmniChatWorkflowProgressCard from '../chat/OmniChatWorkflowProgressCard.vue'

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
  customerSyncing: {
    type: Boolean,
    default: false,
  },
  aiInsightsRefreshing: {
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
  'openRoomSettings',
  'addTag',
  'saveContact',
  'syncCustomer',
  'markSeen',
  'refreshAiInsights',
  'toggleWorkStage',
  'addTask',
  'toggleTask',
  'deleteTask',
  'addNote',
  'deleteNote',
])

const customerStatusItems = [
  'Khách hàng tiềm năng',
  'Đang đàm phán',
  'Đã chốt đơn',
  'Ngừng quan tâm',
]

const sidebarScrollRef = ref(null)
const checklistPanelRef = ref(null)
const notesPanelRef = ref(null)
const rightNoteTab = ref('ai')
const editingContact = ref(false)
const addingTag = ref(false)
const newTagText = ref('')

const contactDraft = reactive({
  brand_name: '',
  phone: '',
  address: '',
  notes: '',
})

/**
 * CHỨC NĂNG: Mở/đóng form chỉnh sửa nhanh thông tin liên hệ CRM của khách.
 */
function toggleContactEdit() {
  if (!editingContact.value && props.conversation) {
    contactDraft.brand_name = props.conversation.crmCustomer?.brand_name || ''
    contactDraft.phone = props.conversation.rawPhone || ''
    contactDraft.address = props.conversation.rawAddress || ''
    contactDraft.notes = props.conversation.rawNotes || ''
  }
  editingContact.value = !editingContact.value
}

/**
 * CHỨC NĂNG: Gửi thông tin liên hệ đã chỉnh sửa lên cha để lưu API.
 */
function submitContactEdit() {
  const payload = {
    phone: contactDraft.phone.trim() || null,
    address: contactDraft.address.trim() || null,
    notes: contactDraft.notes.trim() || null,
  }

  if (props.conversation?.crmCustomer)
    payload.brand_name = contactDraft.brand_name.trim() || null

  emit('saveContact', payload)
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
 * CHỨC NĂNG: Đóng các form tạm khi chuyển hội thoại khác.
 */
function resetTransientForms() {
  editingContact.value = false
  addingTag.value = false
  newTagText.value = ''
  checklistPanelRef.value?.resetForm?.()
  notesPanelRef.value?.resetForm?.()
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
    <!-- Khối 1: Thông tin khách hàng (hoặc thẻ tóm tắt chế độ phòng đang bật) -->
    <div class="pa-5">
      <template v-if="!conversation.isTraining && !conversation.isExecutiveRoom">
        <OmniChatWorkflowProgressCard
          v-if="conversation.workflowProgress"
          :progress="conversation.workflowProgress"
          class="mb-4"
        />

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

          <div class="d-flex align-center gap-1">
            <VTooltip
              v-if="!conversation.isTraining && !conversation.isExecutiveRoom"
              location="top"
              text="Đồng bộ khách hàng CRM"
            >
              <template #activator="{ props: tooltipProps }">
                <VBtn
                  v-bind="tooltipProps"
                  variant="text"
                  :color="conversation.customerId ? 'success' : 'primary'"
                  size="small"
                  :loading="customerSyncing"
                  :prepend-icon="conversation.customerId ? 'tabler-user-check' : 'tabler-refresh'"
                  @click="emit('syncCustomer')"
                >
                  Đồng bộ
                </VBtn>
              </template>
            </VTooltip>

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
              <div
                v-if="conversation.crmCustomer && !conversation.isTraining && !conversation.isExecutiveRoom"
                class="mt-1"
              >
                <VChip
                  size="x-small"
                  color="success"
                  variant="tonal"
                  label
                  prepend-icon="tabler-database"
                  class="cursor-pointer"
                  @click="emit('syncCustomer')"
                >
                  CRM #{{ conversation.crmCustomer.id }}
                  <template v-if="conversation.crmCustomer.orders_count !== null">
                    • {{ conversation.crmCustomer.orders_count }} đơn
                  </template>
                </VChip>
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
            v-model="contactDraft.brand_name"
            label="Thương hiệu / Tên quán"
            :placeholder="conversation.crmCustomer ? 'VD: Ship Coffee' : 'Đồng bộ CRM để sửa thương hiệu'"
            :disabled="!conversation.crmCustomer"
            maxlength="191"
          />
          <AppTextField
            v-model="contactDraft.phone"
            label="Số điện thoại"
            placeholder="09xx..."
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
              icon="tabler-building-store"
              size="16"
            />
            <span class="text-high-emphasis">
              {{ conversation.crmCustomer?.brand_name || 'Chưa cập nhật' }}
            </span>
          </div>
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-phone"
              size="16"
            />
            <span class="text-high-emphasis">{{ conversation.phone }}</span>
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

      <div
        v-else
        class="pa-4 rounded-lg border bg-var-theme-surface d-flex flex-column gap-3"
      >
        <div class="d-flex align-center gap-2">
          <VIcon
            :icon="conversation.isExecutiveRoom ? 'tabler-shield-lock' : 'tabler-school'"
            :color="conversation.isExecutiveRoom ? 'warning' : 'primary'"
            size="20"
          />
          <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
            {{ conversation.isExecutiveRoom ? 'Đang bật chế độ Phòng Điều hành' : 'Đang bật chế độ Phòng Train AI' }}
          </span>
        </div>

        <div class="text-body-2 text-medium-emphasis">
          {{
            conversation.isExecutiveRoom
              ? 'Hội thoại này được tách riêng để Chủ shop hỏi báo cáo điều hành Center Agent (đã ẩn CRM & công việc khách hàng).'
              : 'Hội thoại này được cô lập làm Phòng Train AI (đã ẩn CRM, tags, chỉ số & 4 tab công việc khách hàng).'
          }}
        </div>

        <div>
          <VBtn
            size="small"
            variant="tonal"
            :color="conversation.isExecutiveRoom ? 'warning' : 'primary'"
            prepend-icon="tabler-adjustments-horizontal"
            @click="emit('openRoomSettings')"
          >
            Mở Cài đặt phòng &amp; Bảng lệnh
          </VBtn>
        </div>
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
            <OmniChatAiInsightsPanel
              :conversation="conversation"
              :ai-summary="aiSummary"
              :ai-next-actions="aiNextActions"
              :ai-insights-meta="aiInsightsMeta"
              :marking-seen="markingSeen"
              :ai-insights-refreshing="aiInsightsRefreshing"
              @refresh-ai-insights="emit('refreshAiInsights')"
              @mark-seen="emit('markSeen')"
            />
          </VWindowItem>

          <VWindowItem value="tasks">
            <OmniChatWorkChecklistPanel
              ref="checklistPanelRef"
              :work-checklist="workChecklist"
              :work-checklist-saving="workChecklistSaving"
              @toggle-work-stage="emit('toggleWorkStage', $event)"
              @add-task="emit('addTask', $event)"
              @toggle-task="emit('toggleTask', $event)"
              @delete-task="emit('deleteTask', $event)"
            />
          </VWindowItem>

          <VWindowItem value="notes">
            <OmniChatInternalNotesPanel
              ref="notesPanelRef"
              :conversation-name="conversation.name"
              :internal-notes="internalNotes"
              :note-saving="noteSaving"
              @add-note="emit('addNote', $event)"
              @delete-note="emit('deleteNote', $event)"
            />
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

      <!-- Khối 3: Chỉ số hội thoại -->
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
</style>
