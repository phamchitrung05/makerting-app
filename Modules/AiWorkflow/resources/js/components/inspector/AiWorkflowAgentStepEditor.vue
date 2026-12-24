<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình chi tiết cho Node `agent_step` hỗ trợ
  mô hình trung lập (`agent_source: 'channel' | 'fixed'`), chế độ chuyên
  gia hậu trường (`collaboration_mode: 'background_return'`) và huy hiệu
  `Readiness` kiểm tra phụ thuộc Skill (`AiWorkflowAgentStepEditor.vue`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { evaluateAgentStepSkillReadiness, slugifyWorkflowCode } from '../../utils/aiWorkflowMeta'

const props = defineProps({
  data: { type: Object, required: true },
  agents: { type: Array, default: () => [] },
  skills: { type: Array, default: () => [] },
  tools: { type: Array, default: () => [] },
  variableHints: { type: Array, default: () => [] },
})

const emit = defineEmits(['patch'])

defineOptions({ name: 'AiWorkflowAgentStepEditor' })

const agentSource = computed(() => {
  const raw = props.data?.agent_source
  if (raw === 'channel' || raw === 'fixed')
    return raw

  return props.data?.agent_code ? 'fixed' : 'channel'
})

const collaborationMode = computed(() => (
  props.data?.collaboration_mode === 'background_return' ? 'background_return' : 'reply_customer'
))

const isBackgroundMode = computed(() => collaborationMode.value === 'background_return')

const effectiveAgentCode = computed(() => (
  agentSource.value === 'channel'
    ? (props.data?.fallback_agent_code || 'omni_inbox.sales_consultant')
    : (props.data?.agent_code || '')
))

const selectedAgent = computed(() => {
  return props.agents.find(a => a.code === effectiveAgentCode.value) || null
})

const selectedSkillCodes = computed(() => (Array.isArray(props.data?.skill_codes) ? props.data.skill_codes : []))
const selectedToolKeys = computed(() => (Array.isArray(props.data?.tool_keys) ? props.data.tool_keys : []))

const selectedSkillsWithReadiness = computed(() => {
  return selectedSkillCodes.value.map(code => {
    const skill = props.skills.find(s => s.code === code) || { code, name: code }
    const readiness = evaluateAgentStepSkillReadiness(skill, selectedAgent.value, selectedToolKeys.value)

    return {
      code,
      name: skill.name || code,
      readiness,
    }
  })
})

const sourceOptions = [
  { title: 'Agent của kênh hiện tại (Trung lập)', value: 'channel' },
  { title: 'Gọi đích danh Agent chuyên gia', value: 'fixed' },
]

const collaborationOptions = [
  { title: 'Nhắn trả lời trực tiếp cho khách', value: 'reply_customer' },
  { title: 'Chuyên gia hậu trường (trả kết quả về cho Agent kênh)', value: 'background_return' },
]

function updateField(key, value) {
  emit('patch', { [key]: value })
}

function onChangeAgentSource(nextSource) {
  const patch = { agent_source: nextSource }
  if (nextSource === 'channel' && !props.data?.fallback_agent_code)
    patch.fallback_agent_code = props.data?.agent_code || 'omni_inbox.sales_consultant'

  emit('patch', patch)
}

function onChangeCollaborationMode(nextMode) {
  const patch = { collaboration_mode: nextMode }
  if (nextMode === 'background_return') {
    patch.send_reply = false
    patch.wait_for_reply = false
  } else {
    patch.send_reply = true
  }

  emit('patch', patch)
}

function onSelectAgent(agentCode) {
  const found = props.agents.find(a => a.code === agentCode)
  const fieldKey = agentSource.value === 'channel' ? 'fallback_agent_code' : 'agent_code'
  const patch = { [fieldKey]: agentCode || '' }

  if (found && selectedSkillCodes.value.length === 0 && Array.isArray(found.skills))
    patch.skill_codes = [...found.skills]

  if (found && selectedToolKeys.value.length === 0 && Array.isArray(found.tools))
    patch.tool_keys = [...found.tools]

  emit('patch', patch)
}

function insertTokenIntoPrompt(token) {
  const current = String(props.data?.prompt_template || '')
  const sep = current && !current.endsWith(' ') ? ' ' : ''

  updateField('prompt_template', `${current}${sep}${token}`)
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <AppSelect
      :model-value="agentSource"
      label="Nguồn AI Agent phụ trách chặng"
      :items="sourceOptions"
      item-title="title"
      item-value="value"
      density="compact"
      hint="Chọn Trung lập để 1 sơ đồ tự chạy đúng giọng & lịch sử của Hoa, Hùng... theo từng kênh Zalo."
      persistent-hint
      @update:model-value="onChangeAgentSource"
    />

    <AppSelect
      v-if="agentSource === 'fixed'"
      :model-value="props.data?.agent_code || ''"
      label="Chọn AI Agent chuyên gia *"
      placeholder="Chọn AI Agent (vd Agent Thiết kế, Writer...)"
      :items="props.agents"
      item-title="name"
      item-value="code"
      density="compact"
      @update:model-value="onSelectAgent"
    />

    <AppSelect
      v-else
      :model-value="props.data?.fallback_agent_code || ''"
      label="AI Agent dự phòng (khi chạy Sandbox / Cron)"
      placeholder="Chọn Agent dự phòng..."
      :items="props.agents"
      item-title="name"
      item-value="code"
      clearable
      density="compact"
      hint="Khi gắn vào kênh Zalo/FB, hệ thống luôn ưu tiên dùng đúng Agent của kênh đó."
      persistent-hint
      @update:model-value="onSelectAgent"
    />

    <AppSelect
      :model-value="collaborationMode"
      label="Cách phối hợp trả kết quả"
      :items="collaborationOptions"
      item-title="title"
      item-value="value"
      density="compact"
      @update:model-value="onChangeCollaborationMode"
    />

    <VAlert
      v-if="isBackgroundMode"
      type="info"
      variant="tonal"
      density="compact"
    >
      Chế độ <strong>Hậu trường</strong>: chuyên gia chạy ngầm, <strong>không nhắn thẳng cho khách</strong>. Kết quả lưu vào <code>state.{{ props.data?.output_key || 'last_agent' }}.text</code> để Agent kênh gửi lại bằng đúng giọng của mình.
    </VAlert>

    <AppTextField
      :model-value="props.data?.output_key || 'last_agent'"
      label="Biến lưu kết quả chặng (output_key)"
      placeholder="vd: design_proposal, draft_quote..."
      density="compact"
      @update:model-value="val => updateField('output_key', slugifyWorkflowCode(val) || 'last_agent')"
    />

    <AppAutocomplete
      :model-value="selectedSkillCodes"
      label="Bộ Skill thu gọn riêng cho chặng"
      placeholder="Để trống = giữ trọn bộ Skill của Agent"
      :items="props.skills"
      item-title="name"
      item-value="code"
      multiple
      chips
      closable-chips
      density="compact"
      @update:model-value="val => updateField('skill_codes', val)"
    />

    <!-- Huy hiệu Readiness cho từng Skill đã chọn -->
    <div
      v-if="selectedSkillsWithReadiness.length > 0"
      class="pa-3 border rounded-lg d-flex flex-column gap-2"
    >
      <div class="text-caption font-weight-semibold text-high-emphasis">
        Kiểm tra mức độ sẵn sàng (Skill Readiness)
      </div>

      <div
        v-for="item in selectedSkillsWithReadiness"
        :key="item.code"
        class="d-flex flex-column gap-1"
      >
        <div class="d-flex align-center justify-space-between gap-2">
          <span class="text-caption text-high-emphasis text-truncate">{{ item.name }}</span>
          <VChip
            size="x-small"
            :color="item.readiness.color"
            variant="tonal"
          >
            {{ item.readiness.label }}
          </VChip>
        </div>

        <div
          v-if="item.readiness.missing.length > 0"
          class="text-caption text-warning"
        >
          {{ item.readiness.missing.join(' • ') }}
        </div>
      </div>
    </div>

    <AppAutocomplete
      :model-value="selectedToolKeys"
      label="Bộ Tool cho phép gọi ở chặng này"
      placeholder="Để trống = dùng trọn bộ Tool của Agent"
      :items="props.tools"
      item-title="label"
      item-value="key"
      multiple
      chips
      closable-chips
      density="compact"
      @update:model-value="val => updateField('tool_keys', val)"
    />

    <div>
      <AppTextarea
        :model-value="props.data?.prompt_template || ''"
        label="Nhiệm vụ / Prompt mẫu của chặng *"
        placeholder="Mô tả rõ nhiệm vụ cần AI xử lý kèm biến ngữ cảnh..."
        rows="4"
        auto-grow
        density="compact"
        @update:model-value="val => updateField('prompt_template', val)"
      />

      <div
        v-if="props.variableHints.length"
        class="d-flex flex-wrap align-center gap-1 mt-2"
      >
        <span class="text-caption text-medium-emphasis">Chèn biến:</span>
        <VChip
          v-for="token in props.variableHints"
          :key="token"
          size="x-small"
          color="primary"
          variant="tonal"
          class="cursor-pointer"
          @click="insertTokenIntoPrompt(token)"
        >
          {{ token }}
        </VChip>
      </div>
    </div>

    <VSwitch
      v-if="!isBackgroundMode"
      :model-value="Boolean(props.data?.wait_for_reply)"
      label="Dừng chờ khách phản hồi tại chặng này"
      color="warning"
      density="compact"
      hide-details
      @update:model-value="val => updateField('wait_for_reply', Boolean(val))"
    />

    <AppTextField
      v-if="!isBackgroundMode && props.data?.wait_for_reply"
      :model-value="Math.max(1, Math.round(Number(props.data?.timeout_seconds ?? 7200) / 60))"
      type="number"
      min="1"
      label="Hẹn giờ chờ phản hồi (phút)"
      density="compact"
      @update:model-value="val => updateField('timeout_seconds', Math.max(60, Number(val || 120) * 60))"
    />
  </div>
</template>
