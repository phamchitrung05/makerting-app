<!--
  =====================================================================
  CHỨC NĂNG FILE: Khung Sandbox Test & Train AI Agent
  (`AiAgentSandboxPanel.vue`).
  =====================================================================

  Cho phép chọn bất kỳ AI Agent nào (hoặc ghim sẵn `lockedAgent` từ trang
  Edit), chat thử nghiệm trực tiếp (`mode = 'sync'`), xem chi tiết
  `tool_traces`, `structured_data`, token usage và bấm lưu nhanh câu hỏi/
  câu trả lời sửa thành `qa` / `guideline` / `rule` vào Kho Tri thức chung.
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { getKnowledgeDomainMeta } from '../data/aiKnowledgeStaticData'
import { useAiAgentsStore } from '../stores/aiAgents'
import { useAiKnowledgeStore } from '../stores/aiKnowledge'
import AiExecutionPromptDialog from './dialogs/AiExecutionPromptDialog.vue'
import AiKnowledgeEditorDialog from './dialogs/AiKnowledgeEditorDialog.vue'

const props = defineProps({
  lockedAgent: {
    type: Object,
    default: null,
  },
})

const agentStore = useAiAgentsStore()
const knowledgeStore = useAiKnowledgeStore()
const snackbar = useSnackbar()

const selectedAgentId = ref(null)
const promptInput = ref('')
const conversationId = ref(null)
const messages = ref([])
const expandedTraces = ref({})

const knowledgeDialogOpen = ref(false)
const prefillKnowledge = ref(null)
const promptInspectorOpen = shallowRef(false)
const inspectingExecutionId = shallowRef(null)

function openPromptInspector(executionId) {
  if (!executionId)
    return

  inspectingExecutionId.value = String(executionId)
  promptInspectorOpen.value = true
}

const activeAgent = computed(() => {
  if (props.lockedAgent?.id)
    return props.lockedAgent

  return agentStore.agentOptions.find(a => a.id === selectedAgentId.value) ?? null
})

const agentSelectItems = computed(() =>
  agentStore.agentOptions.map(a => ({
    value: a.id,
    title: `${a.name} (${a.code})`,
  })),
)

const activeDomains = computed(() => {
  const list = props.lockedAgent?.allowed_knowledge_domains_json
  if (Array.isArray(list) && list.length)
    return list

  return ['chung_toan_shop']
})

watch(
  () => agentStore.agentOptions,
  options => {
    if (!props.lockedAgent && !selectedAgentId.value && options.length)
      selectedAgentId.value = options[0].id
  },
  { immediate: true },
)

watch(
  () => props.lockedAgent?.id,
  newId => {
    if (newId)
      selectedAgentId.value = newId
  },
  { immediate: true },
)

function resetSession() {
  conversationId.value = null
  messages.value = []
  expandedTraces.value = {}
}

function toggleTrace(msgKey) {
  expandedTraces.value = {
    ...expandedTraces.value,
    [msgKey]: !expandedTraces.value[msgKey],
  }
}

/**
 * CHỨC NĂNG: Gửi prompt chạy thử đồng bộ qua `AgentStudioRunner`.
 */
async function sendPrompt() {
  const targetId = props.lockedAgent?.id || selectedAgentId.value
  const text = promptInput.value.trim()
  if (!targetId || !text || agentStore.running)
    return

  const userMsg = {
    key: `u_${Date.now()}`,
    role: 'user',
    text,
  }

  messages.value.push(userMsg)
  promptInput.value = ''

  try {
    /* eslint-disable camelcase -- payload endpoint /agents/{id}/run */
    const res = await agentStore.runSandbox(targetId, {
      prompt: text,
      mode: 'sync',
      conversation_id: conversationId.value,
      variables: {
        sandbox_mode: true,
        allow_knowledge_write: false,
      },
    })
    /* eslint-enable camelcase */

    if (res?.conversation_id)
      conversationId.value = res.conversation_id

    const replyText = (res?.text || '').trim() || (
      res?.structured_data ? JSON.stringify(res.structured_data, null, 2) : '(Không có nội dung phản hồi)'
    )

    messages.value.push({
      key: `a_${Date.now()}`,
      role: 'assistant',
      promptText: text,
      text: replyText,
      structuredData: res?.structured_data ?? null,
      toolTraces: Array.isArray(res?.tool_traces) ? res.tool_traces : [],
      usage: res?.usage ?? null,
      executionId: res?.execution_id ?? null,
    })
  } catch (e) {
    const msg = e?.data?.message ?? e?.message ?? 'Không thực thi được Agent.'

    snackbar.error(msg)
    messages.value.push({
      key: `e_${Date.now()}`,
      role: 'error',
      text: msg,
    })
  }
}

/**
 * CHỨC NĂNG: Mở dialog lưu nhanh một câu trả lời trên Sandbox vào Kho Tri thức chung.
 */
function openSaveFromReply(assistantMsg, preferredType = 'qa') {
  const defaultDomain = activeDomains.value[0] || 'chung_toan_shop'
  const answerBody = assistantMsg?.structuredData?.reply_text || assistantMsg?.text || ''

  /* eslint-disable camelcase -- prefill fields matching AiKnowledgeEditorDialog */
  prefillKnowledge.value = {
    knowledge_domain: defaultDomain,
    knowledge_type: preferredType,
    source_type: 'studio_lab',
    title_or_question: assistantMsg?.promptText || '',
    original_answer: answerBody,
    content_or_answer: answerBody,
    is_approved: true,
    anonymize: true,
  }
  /* eslint-enable camelcase */
  knowledgeDialogOpen.value = true
}

function openQuickCreateKnowledge(type = 'guideline') {
  const defaultDomain = activeDomains.value[0] || 'chung_toan_shop'

  /* eslint-disable camelcase -- prefill fields matching AiKnowledgeEditorDialog */
  prefillKnowledge.value = {
    knowledge_domain: defaultDomain,
    knowledge_type: type,
    source_type: 'studio_lab',
    title_or_question: '',
    content_or_answer: '',
    is_approved: true,
    anonymize: true,
  }
  /* eslint-enable camelcase */
  knowledgeDialogOpen.value = true
}

function onSavedKnowledge(saved) {
  snackbar.success(`Đã lưu tri thức #${saved.id} (${saved.knowledge_type}) vào Kho Tri thức chung.`)
}

onMounted(() => {
  agentStore.fetchMeta()
  knowledgeStore.fetchOptions()
})
</script>

<template>
  <div>
    <!-- Thanh chọn Agent & thông tin Domain -->
    <VCard class="mb-4">
      <VCardText>
        <VRow align="center">
          <VCol
            v-if="!lockedAgent"
            cols="12"
            md="5"
          >
            <AppSelect
              v-model="selectedAgentId"
              :items="agentSelectItems"
              item-title="title"
              item-value="value"
              label="Chọn AI Agent để Test & Train"
              @update:model-value="resetSession"
            />
          </VCol>

          <VCol
            cols="12"
            :md="lockedAgent ? 8 : 4"
          >
            <div class="text-caption text-medium-emphasis mb-1">
              Phạm vi Domain của Agent {{ activeAgent?.name ? `(${activeAgent.name})` : '' }}:
            </div>
            <div class="d-flex flex-wrap gap-1">
              <VChip
                v-for="dom in activeDomains"
                :key="dom"
                size="small"
                variant="tonal"
                :color="getKnowledgeDomainMeta(dom).color"
              >
                {{ getKnowledgeDomainMeta(dom).label }}
              </VChip>
            </div>
          </VCol>

          <VCol
            cols="12"
            :md="lockedAgent ? 4 : 3"
            class="d-flex justify-end gap-2 flex-wrap"
          >
            <VBtn
              variant="tonal"
              color="primary"
              size="small"
              prepend-icon="tabler-book-upload"
              @click="openQuickCreateKnowledge('rule')"
            >
              Thêm nhanh Rule / Q&A
            </VBtn>
            <VBtn
              variant="tonal"
              color="secondary"
              size="small"
              prepend-icon="tabler-refresh"
              @click="resetSession"
            >
              Phiên mới
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Khung chat thử nghiệm -->
    <VCard>
      <VCardText
        class="d-flex flex-column gap-4"
        style="min-block-size: 380px; max-block-size: 560px; overflow-y: auto;"
      >
        <div
          v-if="!messages.length"
          class="text-center py-12 text-medium-emphasis"
        >
          <VIcon
            icon="tabler-flask"
            size="40"
            class="mb-2"
          />
          <div class="text-body-1 font-weight-medium">
            Sandbox Test &amp; Train đã sẵn sàng
          </div>
          <div class="text-body-2">
            Nhập câu hỏi tình huống để kiểm tra cách Agent gọi Tools, đọc Kho Tri thức và sửa thành bài học chuẩn chỉ với 1 bấm.
          </div>
        </div>

        <template
          v-for="msg in messages"
          :key="msg.key"
        >
          <!-- Tin nhắn người test -->
          <div
            v-if="msg.role === 'user'"
            class="d-flex justify-end"
          >
            <VSheet
              color="primary"
              rounded="lg"
              class="pa-3 text-white"
              max-width="78%"
            >
              <div class="text-body-2 whitespace-pre-wrap">
                {{ msg.text }}
              </div>
            </VSheet>
          </div>

          <!-- Phản hồi lỗi -->
          <VAlert
            v-else-if="msg.role === 'error'"
            type="error"
            variant="tonal"
            density="compact"
          >
            {{ msg.text }}
          </VAlert>

          <!-- Tin nhắn AI trả lời + Tool Trace + Nút Lưu vào Kho Tri thức -->
          <div
            v-else
            class="d-flex justify-start"
          >
            <VSheet
              border
              rounded="lg"
              class="pa-4 flex-grow-1"
              max-width="88%"
            >
              <div class="text-body-2 whitespace-pre-wrap mb-3">
                {{ msg.structuredData?.reply_text || msg.text }}
              </div>

              <!-- Structured JSON preview nếu có thêm trường phụ -->
              <pre
                v-if="msg.structuredData"
                class="text-caption bg-var-theme-background pa-2 rounded mb-3 overflow-auto"
                style="max-block-size: 160px;"
              >{{ JSON.stringify(msg.structuredData, null, 2) }}</pre>

              <div class="d-flex flex-wrap align-center justify-space-between gap-2 pt-2 border-t">
                <div class="d-flex flex-wrap align-center gap-2">
                  <VChip
                    v-if="msg.usage"
                    size="x-small"
                    variant="tonal"
                    color="secondary"
                  >
                    {{ msg.usage.total_tokens ?? 0 }} tokens
                  </VChip>

                  <VBtn
                    v-if="msg.toolTraces?.length"
                    size="x-small"
                    variant="tonal"
                    color="info"
                    prepend-icon="tabler-tool"
                    @click="toggleTrace(msg.key)"
                  >
                    Tool Trace ({{ msg.toolTraces.length }})
                  </VBtn>

                  <VBtn
                    v-if="msg.executionId"
                    size="x-small"
                    variant="tonal"
                    color="primary"
                    prepend-icon="tabler-file-code-2"
                    @click="openPromptInspector(msg.executionId)"
                  >
                    Soi Prompt
                  </VBtn>
                </div>

                <div class="d-flex flex-wrap gap-1">
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    color="success"
                    prepend-icon="tabler-bookmark-plus"
                    @click="openSaveFromReply(msg, 'qa')"
                  >
                    Lưu thành Q&amp;A
                  </VBtn>
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    color="warning"
                    prepend-icon="tabler-shield-plus"
                    @click="openSaveFromReply(msg, 'rule')"
                  >
                    Lưu thành Rule
                  </VBtn>
                </div>
              </div>

              <!-- Chi tiết tool_trace_json -->
              <div
                v-if="expandedTraces[msg.key] && msg.toolTraces?.length"
                class="mt-3 d-flex flex-column gap-2"
              >
                <div
                  v-for="(trace, idx) in msg.toolTraces"
                  :key="idx"
                  class="pa-2 rounded border text-caption"
                >
                  <div class="d-flex justify-space-between font-weight-semibold mb-1">
                    <span>{{ trace.tool_key || trace.tool || 'tool' }}</span>
                    <VChip
                      size="x-small"
                      :color="trace.status === 'ok' ? 'success' : 'error'"
                      variant="tonal"
                    >
                      {{ trace.status || 'unknown' }}
                    </VChip>
                  </div>
                  <pre
                    class="overflow-auto mb-0"
                    style="max-block-size: 140px;"
                  >{{ JSON.stringify(trace, null, 2) }}</pre>
                </div>
              </div>
            </VSheet>
          </div>
        </template>
      </VCardText>

      <VDivider />

      <VCardText>
        <div class="d-flex gap-3 align-end">
          <AppTextarea
            v-model="promptInput"
            placeholder="Nhập câu hỏi tình huống test Agent (Ctrl + Enter để gửi)..."
            rows="2"
            auto-grow
            class="flex-grow-1"
            @keydown.ctrl.enter.prevent="sendPrompt"
          />
          <VBtn
            color="primary"
            prepend-icon="tabler-player-play"
            :loading="agentStore.running"
            :disabled="!promptInput.trim() || (!lockedAgent && !selectedAgentId)"
            @click="sendPrompt"
          >
            Chạy thử
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <AiKnowledgeEditorDialog
      v-model="knowledgeDialogOpen"
      :editing-item="prefillKnowledge"
      @saved="onSavedKnowledge"
    />

    <AiExecutionPromptDialog
      v-model="promptInspectorOpen"
      :execution-id="inspectingExecutionId"
    />
  </div>
</template>

<style scoped>
.whitespace-pre-wrap {
  white-space: pre-wrap;
}
</style>
