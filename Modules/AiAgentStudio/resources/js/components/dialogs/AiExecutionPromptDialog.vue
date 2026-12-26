<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại Soi Trọn Vẹn Prompt & Kết quả Thực thi
  (`AiExecutionPromptDialog.vue`).
  =====================================================================

  Hiển thị đầy đủ `compiled_prompt_json` (System Instructions ghép từ
  System Prompt + WritingStyle + Knowledge Rules + Query Entities + Runtime
  Context, và User Prompt ghép từ 6 lớp Memory + 7 PHP Rules + lịch sử chat)
  cùng Tool Traces và Output để chẩn đoán hành vi AI chính xác 100%.
  =====================================================================
-->
<script setup>
import { computed, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { aiAgentApi } from '../../services/aiAgentApi'

const props = defineProps({
  executionId: {
    type: String,
    default: null,
  },
})

const isOpen = defineModel({ type: Boolean, default: false })
const snackbar = useSnackbar()

const loading = shallowRef(false)
const activeTab = shallowRef('user_prompt')
const detail = ref(null)

let requestSeq = 0

const compiled = computed(() => detail.value?.compiled_prompt_json ?? null)

const systemInstructions = computed(() => compiled.value?.system_instructions || '')
const userPrompt = computed(() => compiled.value?.user_prompt || detail.value?.input_summary || '')
const activeSkills = computed(() => (Array.isArray(compiled.value?.active_skills) ? compiled.value.active_skills : []))
const enabledTools = computed(() => (Array.isArray(compiled.value?.enabled_tools) ? compiled.value.enabled_tools : []))
const toolTraces = computed(() => (Array.isArray(detail.value?.tool_trace_json) ? detail.value.tool_trace_json : []))

const formattedOutput = computed(() => {
  if (detail.value?.output_data_json)
    return JSON.stringify(detail.value.output_data_json, null, 2)

  return detail.value?.output_text || '(Không có đầu ra)'
})

const statusMeta = computed(() => {
  const status = detail.value?.status
  if (status === 'completed')
    return { label: 'Hoàn tất', color: 'success' }
  if (status === 'failed')
    return { label: 'Lỗi', color: 'error' }
  if (status === 'running')
    return { label: 'Đang chạy', color: 'info' }

  return { label: status || 'Chờ', color: 'secondary' }
})

async function fetchDetail() {
  if (!isOpen.value || !props.executionId)
    return

  const seq = ++requestSeq

  loading.value = true
  try {
    const res = await aiAgentApi.executionDetail(props.executionId)
    if (seq !== requestSeq)
      return

    detail.value = res?.data ?? res ?? null
  } catch (e) {
    if (seq !== requestSeq)
      return

    detail.value = null
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được chi tiết lượt chạy.')
  } finally {
    if (seq === requestSeq)
      loading.value = false
  }
}

async function copyText(text, label) {
  if (!text)
    return

  try {
    await navigator.clipboard.writeText(text)
    snackbar.success(`Đã sao chép ${label}.`)
  } catch {
    snackbar.error('Trình duyệt không cho phép sao chép tự động.')
  }
}

watch(
  () => [isOpen.value, props.executionId],
  ([open, id]) => {
    if (open && id) {
      activeTab.value = 'user_prompt'
      fetchDetail()
    }
  },
  { immediate: true },
)
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1040"
    scrollable
  >
    <VCard>
      <VCardItem>
        <VCardTitle class="d-flex align-center gap-2 flex-wrap">
          <VIcon
            icon="tabler-file-code-2"
            color="primary"
            size="22"
          />
          <span>Soi Prompt Thực tế Gửi LLM</span>
          <VChip
            v-if="detail"
            size="x-small"
            variant="tonal"
            :color="statusMeta.color"
          >
            {{ statusMeta.label }}
          </VChip>
        </VCardTitle>
        <VCardSubtitle v-if="executionId">
          Execution ID: <code>{{ executionId }}</code>
        </VCardSubtitle>
        <template #append>
          <VBtn
            icon="tabler-x"
            variant="text"
            color="secondary"
            size="small"
            @click="isOpen = false"
          />
        </template>
      </VCardItem>

      <VDivider />

      <VCardText style="max-block-size: 74vh;">
        <div
          v-if="loading"
          class="d-flex justify-center align-center py-12"
        >
          <VProgressCircular
            indeterminate
            color="primary"
          />
        </div>

        <div
          v-else-if="!detail"
          class="text-center py-10 text-medium-emphasis"
        >
          Không có dữ liệu lượt thực thi.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-4"
        >
          <!-- Metadata tóm tắt -->
          <div class="d-flex flex-wrap gap-2">
            <VChip
              v-if="compiled?.model_id || detail.usage?.model"
              size="small"
              color="primary"
              variant="tonal"
              prepend-icon="tabler-cpu"
            >
              {{ compiled?.provider_key || detail.usage?.provider || 'provider' }} / {{ compiled?.model_id || detail.usage?.model }}
            </VChip>
            <VChip
              v-if="compiled?.operation"
              size="small"
              color="info"
              variant="tonal"
            >
              op: {{ compiled.operation }}
            </VChip>
            <VChip
              v-if="compiled?.temperature !== undefined"
              size="small"
              color="secondary"
              variant="tonal"
            >
              temp: {{ compiled.temperature }} · max_steps: {{ compiled.max_steps }}
            </VChip>
            <VChip
              v-if="detail.usage"
              size="small"
              color="success"
              variant="tonal"
            >
              {{ detail.usage.input_units }} in / {{ detail.usage.output_units }} out tokens
            </VChip>
          </div>

          <!-- Skills & Tools thực tế được nạp -->
          <div
            v-if="activeSkills.length || enabledTools.length"
            class="d-flex flex-column gap-2 pa-3 rounded border"
          >
            <div
              v-if="activeSkills.length"
              class="d-flex flex-wrap align-center gap-1"
            >
              <span class="text-caption font-weight-semibold me-1">Skills nạp ({{ activeSkills.length }}):</span>
              <VChip
                v-for="sk in activeSkills"
                :key="sk.code"
                size="x-small"
                color="primary"
                variant="outlined"
              >
                {{ sk.code }} ({{ sk.chars_length }} ký tự)
              </VChip>
            </div>
            <div
              v-if="enabledTools.length"
              class="d-flex flex-wrap align-center gap-1"
            >
              <span class="text-caption font-weight-semibold me-1">Tools mở ({{ enabledTools.length }}):</span>
              <VChip
                v-for="tl in enabledTools"
                :key="tl"
                size="x-small"
                color="secondary"
                variant="tonal"
              >
                {{ tl }}
              </VChip>
            </div>
          </div>

          <VAlert
            v-if="!compiled"
            type="warning"
            variant="tonal"
            density="compact"
          >
            Lượt chạy này được tạo trước khi bật tính năng lưu <code>compiled_prompt_json</code>, nên chỉ hiển thị bản tóm tắt <code>input_summary</code> (1.000 ký tự đầu).
          </VAlert>

          <VAlert
            v-if="detail.error_message"
            type="error"
            variant="tonal"
            density="compact"
          >
            <strong>{{ detail.error_code || 'error' }}:</strong> {{ detail.error_message }}
          </VAlert>

          <VTabs v-model="activeTab">
            <VTab value="user_prompt">
              User Prompt ({{ userPrompt.length.toLocaleString() }} ký tự)
            </VTab>
            <VTab value="system_instructions">
              System Instructions ({{ systemInstructions.length.toLocaleString() }} ký tự)
            </VTab>
            <VTab value="output_traces">
              Đầu ra &amp; Tool Traces ({{ toolTraces.length }})
            </VTab>
          </VTabs>

          <VWindow v-model="activeTab">
            <VWindowItem value="user_prompt">
              <div class="d-flex justify-end mb-2">
                <VBtn
                  size="x-small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-copy"
                  @click="copyText(userPrompt, 'User Prompt')"
                >
                  Sao chép User Prompt
                </VBtn>
              </div>
              <pre class="prompt-code-box pa-3 rounded border text-body-2">{{ userPrompt || '(Trống)' }}</pre>
            </VWindowItem>

            <VWindowItem value="system_instructions">
              <div class="d-flex justify-end mb-2">
                <VBtn
                  size="x-small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-copy"
                  :disabled="!systemInstructions"
                  @click="copyText(systemInstructions, 'System Instructions')"
                >
                  Sao chép System Instructions
                </VBtn>
              </div>
              <pre class="prompt-code-box pa-3 rounded border text-body-2">{{ systemInstructions || '(Chưa có bản chụp System Instructions cho lượt chạy cũ này)' }}</pre>
            </VWindowItem>

            <VWindowItem value="output_traces">
              <div class="d-flex flex-column gap-3">
                <div>
                  <div class="text-caption font-weight-semibold mb-1">
                    Kết quả AI trả về:
                  </div>
                  <pre class="prompt-code-box pa-3 rounded border text-body-2">{{ formattedOutput }}</pre>
                </div>

                <div v-if="toolTraces.length">
                  <div class="text-caption font-weight-semibold mb-1">
                    Vết gọi Tool ({{ toolTraces.length }}):
                  </div>
                  <div class="d-flex flex-column gap-2">
                    <div
                      v-for="(trace, idx) in toolTraces"
                      :key="idx"
                      class="pa-2 rounded border text-caption"
                    >
                      <div class="d-flex justify-space-between font-weight-semibold mb-1">
                        <span>#{{ idx + 1 }} · {{ trace.tool_key || trace.tool || 'tool' }}</span>
                        <VChip
                          size="x-small"
                          :color="trace.status === 'ok' ? 'success' : 'error'"
                          variant="tonal"
                        >
                          {{ trace.status || 'unknown' }}
                        </VChip>
                      </div>
                      <pre class="prompt-trace-box mb-0">{{ JSON.stringify(trace, null, 2) }}</pre>
                    </div>
                  </div>
                </div>
              </div>
            </VWindowItem>
          </VWindow>
        </div>
      </VCardText>
    </VCard>
  </VDialog>
</template>

<style scoped>
.prompt-code-box {
  overflow: auto;
  max-block-size: 46vh;
  white-space: pre-wrap;
  word-break: break-word;
}

.prompt-trace-box {
  overflow: auto;
  max-block-size: 180px;
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
