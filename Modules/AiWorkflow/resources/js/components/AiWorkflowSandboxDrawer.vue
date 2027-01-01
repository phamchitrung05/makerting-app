<!--
  =====================================================================
  CHỨC NĂNG FILE: Khung Chat Giả lập Sandbox trực tiếp trên Canvas
  (`AiWorkflowSandboxDrawer.vue`).
  =====================================================================
  Tính năng:
  - Gửi tin nhắn đóng vai khách hàng (`is_sandbox = true`, 0 ghi đơn thật).
  - Tùy chọn chạy trực tiếp bản nháp đang vẽ (`use_draft_graph`).
  - Phát lại trace sáng đèn tuần tự qua từng Node & dây nối.
  - Xem trực tiếp `slots`, `missing_slots`, `state_json` và `steps`.
  - Nút **Tua nhanh Timeout** (test nhánh `followup_wait` tức thì), **Duyệt / Từ chối**
  (khi đứng ở cổng `waiting_approval`) và **Làm mới phiên (Reset)**.
  CÁC HÀM/METHOD TRONG FILE: scrollChatBottom, appendTraceAndReplies,
  handleSend, handleSimulateTimeout, handleApprove, handleReset, handleReplayAll,
  onInputKeydown; computed trạng thái, thông số, bước chạy và lựa chọn Agent.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): workflowId → hội thoại và nhãn tiếng Việt;
  emit close, traceSteps, stopTrace, ensureSaved. Canvas gắn key theo workflowId
  để khởi tạo lại phiên, hội thoại và lỗi khi chuyển quy trình.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useAiWorkflowStore } from '../stores/aiWorkflow'
import { useAiWorkflowCanvasStore } from '../stores/aiWorkflowCanvas'
import { getWorkflowNodeMeta, getAiWorkflowStepStatusLabel } from '../utils/aiWorkflowMeta'

const props = defineProps({
  workflowId: { type: Number, required: true },
})

const emit = defineEmits(['close', 'traceSteps', 'stopTrace', 'ensureSaved'])

defineOptions({ name: 'AiWorkflowSandboxDrawer' })

const store = useAiWorkflowStore()
const canvasStore = useAiWorkflowCanvasStore()
const snackbar = useSnackbar()

const activeTab = shallowRef('chat')
const useDraftGraph = shallowRef(true)
const simulateAgentCode = shallowRef('')
const simulatePersonaName = shallowRef('')
const draftMessage = shallowRef('')
const messages = ref([])
const currentRun = ref(null)
const chatScrollRef = ref(null)

const sandboxAgentOptions = computed(() => [
  { title: '— Mặc định của sơ đồ —', value: '' },
  ...((store.catalog.agents || []).map(a => ({
    title: `${a.name} (${a.code})`,
    value: a.code,
  }))),
])

const isWaitingPause = computed(() => {
  return currentRun.value?.status === 'waiting_input'
    || currentRun.value?.status === 'waiting_approval'
})

const isWaitingApproval = computed(() => currentRun.value?.status === 'waiting_approval')

const isEnded = computed(() => {
  const status = currentRun.value?.status

  return ['completed', 'escalated', 'failed', 'cancelled'].includes(status)
})

const stateObject = computed(() => {
  return currentRun.value?.state_json && typeof currentRun.value.state_json === 'object'
    ? currentRun.value.state_json
    : {}
})

const slotsObject = computed(() => {
  return stateObject.value.slots && typeof stateObject.value.slots === 'object'
    ? stateObject.value.slots
    : {}
})

const missingSlots = computed(() => {
  return Array.isArray(currentRun.value?.missing_slots_json)
    ? currentRun.value.missing_slots_json
    : []
})

const runSteps = computed(() => {
  return Array.isArray(currentRun.value?.steps) ? currentRun.value.steps : []
})

const formattedStateJson = computed(() => JSON.stringify(stateObject.value, null, 2))

const STATUS_META = {
  running: { label: 'Đang chạy', color: 'info' },
  waiting_input: { label: 'Chờ khách trả lời', color: 'warning' },
  waiting_approval: { label: 'Chờ duyệt', color: 'primary' },
  completed: { label: 'Hoàn thành', color: 'success' },
  escalated: { label: 'Đã chuyển NV', color: 'secondary' },
  failed: { label: 'Lỗi', color: 'error' },
  cancelled: { label: 'Đã hủy', color: 'secondary' },
}

const currentStatusMeta = computed(() => {
  const key = currentRun.value?.status

  return STATUS_META[key] || { label: 'Sẵn sàng thử nghiệm', color: 'secondary' }
})

/** INPUT: vùng chat. OUTPUT: cuộn cuối sau khi Vue cập nhật giao diện. */
async function scrollChatBottom() {
  await nextTick()
  if (chatScrollRef.value)
    chatScrollRef.value.scrollTop = chatScrollRef.value.scrollHeight
}

/** INPUT: kết quả mô phỏng. OUTPUT: thêm bước, phản hồi và lỗi vào chat; emit traceSteps. */
function appendTraceAndReplies(res) {
  const newSteps = Array.isArray(res?.new_steps) ? res.new_steps : []
  if (newSteps.length > 0) {
    messages.value.push({
      id: `trace_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      role: 'trace',
      steps: newSteps,
    })
    emit('traceSteps', newSteps)
  }

  const replies = Array.isArray(res?.result?.replies) ? res.result.replies : []
  for (const reply of replies) {
    const text = String(reply?.text || '').trim()
    const attachments = Array.isArray(reply?.attachments) ? reply.attachments.filter(a => a && (a.url || a.media_asset_id)) : []
    if (!text && attachments.length === 0)
      continue

    messages.value.push({
      id: `bot_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      role: 'bot',
      text,
      attachments,
      mode: reply?.mode || 'sent',
    })
  }

  if (res?.run?.last_error) {
    messages.value.push({
      id: `err_${Date.now()}`,
      role: 'error',
      text: res.run.last_error,
    })
  }
}

/** INPUT: tin nhắn/cấu hình giả lập. OUTPUT: lưu nháp nếu cần, gọi API; thêm kết quả/lỗi vào chat. */
async function handleSend() {
  const text = draftMessage.value.trim()
  if (!text || store.simulating)
    return

  if (useDraftGraph.value && canvasStore.isDirty) {
    const ok = await new Promise(resolve => {
      emit('ensureSaved', resolve)
    })

    if (!ok)
      return
  }

  if (isEnded.value)
    currentRun.value = null

  messages.value.push({
    id: `user_${Date.now()}`,
    role: 'user',
    text,
  })
  draftMessage.value = ''
  await scrollChatBottom()

  try {
    const res = await store.simulateWorkflow(props.workflowId, {
      message: text,
      run_id: currentRun.value?.id || undefined,
      use_draft_graph: useDraftGraph.value,
      simulate_agent_code: simulateAgentCode.value || undefined,
      simulate_persona_name: simulatePersonaName.value.trim() || undefined,
    })

    currentRun.value = res?.run || null
    appendTraceAndReplies(res)
  } catch (error) {
    messages.value.push({
      id: `err_${Date.now()}`,
      role: 'error',
      text: firstErrorMessage(error),
    })
  } finally {
    await scrollChatBottom()
  }
}

/** INPUT: phiên đang chờ. OUTPUT: gọi API tua thời gian và cập nhật chat; lỗi qua snackbar. */
async function handleSimulateTimeout() {
  if (!currentRun.value?.id || !isWaitingPause.value || store.simulating)
    return

  messages.value.push({
    id: `sys_to_${Date.now()}`,
    role: 'system',
    text: 'Đã tua nhanh đồng hồ Timeout — kích hoạt nhánh nhắc khách...',
  })
  await scrollChatBottom()

  try {
    const res = await store.simulateRunTimeout(props.workflowId, currentRun.value.id)

    currentRun.value = res?.run || null
    appendTraceAndReplies(res)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    await scrollChatBottom()
  }
}

/** INPUT: quyết định. OUTPUT: gọi API duyệt phiên đang chờ, cập nhật chat; lỗi qua snackbar. */
async function handleApprove(decision) {
  if (!currentRun.value?.id || !isWaitingApproval.value || store.simulating)
    return

  messages.value.push({
    id: `sys_ap_${Date.now()}`,
    role: 'system',
    text: decision === 'approved' ? 'Chủ shop Sandbox đã bấm DUYỆT bước.' : 'Chủ shop Sandbox đã bấm TỪ CHỐI bước.',
  })
  await scrollChatBottom()

  try {
    const res = await store.approveRun(props.workflowId, currentRun.value.id, decision)

    currentRun.value = res?.run || null
    appendTraceAndReplies(res)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    await scrollChatBottom()
  }
}

/** INPUT: không có. OUTPUT: xóa phiên, hội thoại, lỗi và tin nháp; emit dừng trace. */
function handleReset() {
  currentRun.value = null
  messages.value = []
  draftMessage.value = ''
  emit('stopTrace')
}

/** INPUT: bước chạy. OUTPUT: emit traceSteps khi có bước. */
function handleReplayAll() {
  if (runSteps.value.length > 0)
    emit('traceSteps', runSteps.value)
}

/** INPUT: bàn phím. OUTPUT: gửi khi nhấn Enter, giữ Shift+Enter để xuống dòng. */
function onInputKeydown(event) {
  if (event.key === 'Enter' && !event.shiftKey) {
    event.preventDefault()
    handleSend()
  }
}
</script>

<template>
  <aside class="wf-sandbox d-flex flex-column h-100">
    <!-- Header -->
    <div class="d-flex align-center justify-space-between gap-2 px-4 py-3 border-b">
      <div class="d-flex align-center gap-2 min-w-0">
        <VAvatar
          color="primary"
          variant="tonal"
          size="32"
          rounded="lg"
        >
          <VIcon
            icon="tabler-flask"
            size="18"
          />
        </VAvatar>

        <div class="min-w-0">
          <div class="text-subtitle-2 font-weight-semibold text-high-emphasis">
            Chạy thử Sandbox
          </div>
          <div class="d-flex align-center gap-1">
            <VChip
              size="x-small"
              :color="currentStatusMeta.color"
              variant="tonal"
            >
              {{ currentStatusMeta.label }}
            </VChip>
            <span
              v-if="currentRun"
              class="text-caption text-medium-emphasis"
            >
              #{{ currentRun.id }}
            </span>
          </div>
        </div>
      </div>

      <div class="d-flex align-center gap-1">
        <VBtn
          icon="tabler-refresh"
          variant="text"
          color="secondary"
          size="small"
          title="Làm mới phiên Sandbox"
          @click="handleReset"
        />
        <VBtn
          icon="tabler-x"
          variant="text"
          color="secondary"
          size="small"
          title="Đóng Sandbox"
          @click="emit('close')"
        />
      </div>
    </div>

    <!-- Chế độ chạy bản nháp & Giả lập nhân vật kênh -->
    <div class="px-4 py-2 border-b d-flex flex-column gap-2">
      <div class="d-flex align-center justify-space-between gap-2">
        <VSwitch
          v-model="useDraftGraph"
          label="Chạy bản nháp đang vẽ"
          color="primary"
          density="compact"
          hide-details
        />
        <VChip
          size="x-small"
          color="info"
          variant="tonal"
        >
          Chạy thử Sandbox
        </VChip>
      </div>

      <VRow dense>
        <VCol cols="7">
          <AppSelect
            v-model="simulateAgentCode"
            :items="sandboxAgentOptions"
            item-title="title"
            item-value="value"
            label="Giả lập Agent kênh"
            density="compact"
            hide-details
          />
        </VCol>
        <VCol cols="5">
          <AppTextField
            v-model="simulatePersonaName"
            label="Tên xưng hô"
            placeholder="Hoa, Hùng..."
            density="compact"
            hide-details
          />
        </VCol>
      </VRow>
    </div>

    <VTabs
      v-model="activeTab"
      density="compact"
      grow
      class="border-b flex-shrink-0"
    >
      <VTab value="chat">
        Hội thoại
      </VTab>
      <VTab value="state">
        Thông số / Bộ nhớ
      </VTab>
      <VTab value="steps">
        Các bước ({{ runSteps.length }})
      </VTab>
    </VTabs>

    <!-- Tab 1: Chat & Trace -->
    <template v-if="activeTab === 'chat'">
      <div
        ref="chatScrollRef"
        class="wf-sandbox__scroll flex-grow-1 pa-3 d-flex flex-column gap-3"
      >
        <div
          v-if="messages.length === 0"
          class="text-center py-8 px-3 text-body-2 text-medium-emphasis"
        >
          <VIcon
            icon="tabler-message-circle"
            size="34"
            color="primary"
            class="mb-2"
          />
          <div class="font-weight-medium text-high-emphasis mb-1">
            Gõ tin nhắn đóng vai khách hàng
          </div>
          <div class="text-caption">
            Ví dụ: <em>"Mình cần in 500 tem tròn 5cm dán ly đá"</em>. Đèn xanh sẽ chạy qua từng Node trên Canvas theo đúng nhánh thực thi.
          </div>
        </div>

        <template
          v-for="msg in messages"
          :key="msg.id"
        >
          <div
            v-if="msg.role === 'user'"
            class="d-flex justify-end"
          >
            <div class="wf-msg wf-msg--user px-3 py-2 rounded-lg text-body-2">
              {{ msg.text }}
            </div>
          </div>

          <div
            v-else-if="msg.role === 'bot'"
            class="d-flex flex-column align-start gap-1"
          >
            <div
              v-if="msg.text"
              class="wf-msg wf-msg--bot px-3 py-2 rounded-lg text-body-2"
            >
              {{ msg.text }}
            </div>
            <div
              v-if="msg.attachments?.length"
              class="d-flex flex-wrap gap-2 mt-1"
            >
              <a
                v-for="(att, idx) in msg.attachments"
                :key="`${msg.id}_att_${idx}`"
                :href="att.url || undefined"
                target="_blank"
                rel="noopener noreferrer"
                class="d-block text-decoration-none"
              >
                <VImg
                  v-if="att.url"
                  :src="att.url"
                  :alt="att.name || 'Ảnh đính kèm'"
                  width="180"
                  max-height="220"
                  cover
                  class="rounded-lg border"
                />
                <div
                  v-if="att.name"
                  class="text-caption text-medium-emphasis mt-1 text-truncate"
                  style="max-inline-size: 180px;"
                >
                  {{ att.name }}
                </div>
              </a>
            </div>
            <span class="text-caption text-disabled px-1">
              {{ msg.mode === 'draft' ? 'Bản nháp chờ duyệt' : 'Phản hồi Sandbox' }}
            </span>
          </div>

          <div
            v-else-if="msg.role === 'trace'"
            class="d-flex flex-wrap align-center gap-1"
          >
            <VChip
              v-for="st in msg.steps"
              :key="st.id"
              size="x-small"
              :color="st.status === 'failed' ? 'error' : (st.status === 'paused' ? 'warning' : 'success')"
              variant="tonal"
            >
              {{ getWorkflowNodeMeta(st.node_type).shortLabel }}
              <span
                v-if="st.edge_handle_taken"
                class="ms-1"
              >→ {{ st.edge_handle_taken }}</span>
              <span class="ms-1 opacity-70">{{ st.duration_ms }}ms</span>
            </VChip>
          </div>

          <div
            v-else-if="msg.role === 'system'"
            class="text-center text-caption text-warning font-weight-medium py-1"
          >
            {{ msg.text }}
          </div>

          <VAlert
            v-else-if="msg.role === 'error'"
            color="error"
            variant="tonal"
            density="compact"
            class="text-caption"
          >
            {{ msg.text }}
          </VAlert>
        </template>

        <div
          v-if="store.simulating"
          class="d-flex align-center gap-2 text-caption text-medium-emphasis"
        >
          <VProgressCircular
            indeterminate
            size="16"
            width="2"
            color="primary"
          />
          <span>Đang thực thi sơ đồ...</span>
        </div>
      </div>

      <!-- Thanh hành động đặc biệt khi đang neo chờ -->
      <div
        v-if="isWaitingPause || isWaitingApproval"
        class="px-3 py-2 border-t d-flex flex-wrap align-center gap-2 wf-sandbox__pause-bar"
      >
        <VBtn
          v-if="isWaitingPause"
          size="x-small"
          color="warning"
          variant="tonal"
          prepend-icon="tabler-clock-pause"
          :loading="store.simulating"
          @click="handleSimulateTimeout"
        >
          Tua nhanh Timeout
        </VBtn>

        <template v-if="isWaitingApproval">
          <VBtn
            size="x-small"
            color="success"
            variant="flat"
            :loading="store.simulating"
            @click="handleApprove('approved')"
          >
            Duyệt
          </VBtn>
          <VBtn
            size="x-small"
            color="error"
            variant="tonal"
            :loading="store.simulating"
            @click="handleApprove('rejected')"
          >
            Từ chối
          </VBtn>
        </template>

        <VChip
          v-if="missingSlots.length"
          size="x-small"
          color="warning"
          variant="outlined"
        >
          Thiếu: {{ missingSlots.join(', ') }}
        </VChip>
      </div>

      <!-- Ô nhập tin nhắn giả lập -->
      <div class="pa-3 border-t d-flex align-end gap-2">
        <AppTextarea
          v-model="draftMessage"
          placeholder="Nhập tin nhắn khách hàng..."
          rows="2"
          auto-grow
          max-rows="4"
          density="compact"
          hide-details
          class="flex-grow-1"
          @keydown="onInputKeydown"
        />

        <VBtn
          color="primary"
          icon="tabler-send"
          :loading="store.simulating"
          :disabled="!draftMessage.trim() || store.simulating"
          @click="handleSend"
        />
      </div>
    </template>

    <!-- Tab 2: Slots & State JSON -->
    <div
      v-else-if="activeTab === 'state'"
      class="wf-sandbox__scroll flex-grow-1 pa-4 d-flex flex-column gap-4"
    >
      <div>
        <div class="text-caption font-weight-semibold text-high-emphasis mb-2">
          Node đang neo
        </div>
        <code class="text-caption">{{ currentRun?.current_node_id || '—' }}</code>
      </div>

      <div>
        <div class="text-caption font-weight-semibold text-high-emphasis mb-2">
          Slots còn thiếu ({{ missingSlots.length }})
        </div>
        <div
          v-if="missingSlots.length"
          class="d-flex flex-wrap gap-1"
        >
          <VChip
            v-for="key in missingSlots"
            :key="key"
            size="x-small"
            color="warning"
            variant="tonal"
          >
            {{ key }}
          </VChip>
        </div>
        <div
          v-else
          class="text-caption text-medium-emphasis"
        >
          Không có slot nào bị thiếu.
        </div>
      </div>

      <div>
        <div class="text-caption font-weight-semibold text-high-emphasis mb-2">
          Slots đã trích xuất
        </div>
        <div
          v-if="Object.keys(slotsObject).length"
          class="d-flex flex-column gap-1"
        >
          <div
            v-for="(val, key) in slotsObject"
            :key="key"
            class="d-flex justify-space-between text-caption pa-2 border rounded"
          >
            <code>{{ key }}</code>
            <strong class="text-high-emphasis">{{ val }}</strong>
          </div>
        </div>
        <div
          v-else
          class="text-caption text-medium-emphasis"
        >
          Chưa có dữ liệu slot.
        </div>
      </div>

      <div>
        <div class="text-caption font-weight-semibold text-high-emphasis mb-2">
          Toàn bộ `state_json`
        </div>
        <pre class="wf-json-box pa-3 rounded text-caption">{{ formattedStateJson }}</pre>
      </div>
    </div>

    <!-- Tab 3: Steps Log -->
    <div
      v-else
      class="wf-sandbox__scroll flex-grow-1 pa-4 d-flex flex-column gap-3"
    >
      <div class="d-flex align-center justify-space-between">
        <span class="text-caption font-weight-semibold text-high-emphasis">
          Nhật ký từng bước ({{ runSteps.length }})
        </span>
        <VBtn
          v-if="runSteps.length"
          size="x-small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-player-play"
          @click="handleReplayAll"
        >
          Phát lại đèn Trace
        </VBtn>
      </div>

      <div
        v-if="runSteps.length === 0"
        class="text-caption text-medium-emphasis text-center py-6"
      >
        Chưa có bước chạy nào.
      </div>

      <VCard
        v-for="step in runSteps"
        :key="step.id"
        variant="outlined"
      >
        <VCardText class="pa-3">
          <div class="d-flex align-center justify-space-between gap-2 mb-1">
            <span class="text-caption font-weight-semibold text-high-emphasis">
              #{{ step.step_no }} • {{ getWorkflowNodeMeta(step.node_type).shortLabel }}
            </span>
            <VChip
              size="x-small"
              :color="step.status === 'failed' ? 'error' : (step.status === 'paused' ? 'warning' : 'success')"
              variant="tonal"
            >
              {{ getAiWorkflowStepStatusLabel(step.status) }} • {{ step.duration_ms }}ms
            </VChip>
          </div>
          <div class="text-caption text-medium-emphasis">
            <code>{{ step.node_id }}</code>
            <span v-if="step.edge_handle_taken"> → nhánh <strong>{{ step.edge_handle_taken }}</strong></span>
          </div>
          <div
            v-if="step.error_message"
            class="text-caption text-error mt-1"
          >
            {{ step.error_message }}
          </div>
        </VCardText>
      </VCard>
    </div>
  </aside>
</template>

<style scoped>
.wf-sandbox {
  border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgb(var(--v-theme-surface));
  inline-size: 388px;
}

.wf-sandbox__scroll {
  overflow-y: auto;
}

.wf-sandbox__pause-bar {
  background-color: rgba(var(--v-theme-warning), 0.08);
}

.wf-msg {
  max-inline-size: 88%;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}

.wf-msg--user {
  background-color: rgb(var(--v-theme-primary));
  color: rgb(var(--v-theme-on-primary));
}

.wf-msg--bot {
  background-color: rgba(var(--v-theme-on-surface), 0.07);
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.wf-json-box {
  overflow-x: auto;
  background-color: rgba(var(--v-theme-on-surface), 0.05);
  font-family: monospace;
  font-size: 11px;
  line-height: 1.45;
  margin-block: 0;
  white-space: pre-wrap;
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
