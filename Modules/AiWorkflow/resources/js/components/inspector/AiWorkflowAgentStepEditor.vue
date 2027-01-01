<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình chi tiết cho Node `agent_step` hỗ trợ
  mô hình trung lập (`agent_source: 'channel' | 'fixed'`), chế độ chuyên
  gia hậu trường (`collaboration_mode: 'background_return'`) và huy hiệu
  `Readiness` kiểm tra phụ thuộc Skill (`AiWorkflowAgentStepEditor.vue`).
  CÁC HÀM/METHOD TRONG FILE: updateField, normalizeOutputKey, onChangeAgentSource,
  onChangeCollaborationMode, onSelectAgent, insertTokenIntoPrompt, addResponseRoute,
  updateResponseRoute, removeResponseRoute; computed nguồn Agent, chế độ, Skill và nhánh.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): cấu hình/catalog → patch;
  giữ nguyên output_key khi gõ, chỉ chuẩn hóa lúc rời ô.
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
  availableSlots: { type: Array, default: () => [] },
  availableStateKeys: { type: Array, default: () => [] },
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
const watchedSlots = computed(() => (Array.isArray(props.data?.watched_slots) ? props.data.watched_slots : []))
const invalidateStateKeys = computed(() => (Array.isArray(props.data?.invalidate_state_keys) ? props.data.invalidate_state_keys : []))
const responseRoutes = computed(() => (Array.isArray(props.data?.response_routes) ? props.data.response_routes : []))

const slotSuggestions = computed(() => {
  const keys = props.availableSlots.map(s => (typeof s === 'string' ? s : s?.key)).filter(Boolean)

  return [...new Set([...keys, ...watchedSlots.value])]
})

const stateKeySuggestions = computed(() => {
  const keys = props.availableStateKeys.filter(Boolean)

  return [...new Set([...keys, ...invalidateStateKeys.value])]
})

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

/** INPUT: khóa và giá trị. OUTPUT: emit patch, không sửa props. */
function updateField(key, value) {
  emit('patch', { [key]: value })
}

/** INPUT: output_key đang gõ. OUTPUT: chuẩn hóa mã và dùng last_agent khi rời ô trống. */
function normalizeOutputKey() {
  updateField('output_key', slugifyWorkflowCode(props.data?.output_key) || 'last_agent')
}

/** INPUT: nguồn Agent. OUTPUT: patch nguồn và Agent dự phòng nếu cần. */
function onChangeAgentSource(nextSource) {
  const patch = { agent_source: nextSource }
  if (nextSource === 'channel' && !props.data?.fallback_agent_code)
    patch.fallback_agent_code = props.data?.agent_code || 'omni_inbox.sales_consultant'

  emit('patch', patch)
}

/** INPUT: chế độ. OUTPUT: patch, tắt gửi/chờ khách khi chạy hậu trường. */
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

/** INPUT: mã Agent. OUTPUT: patch Agent và Skill/Tool mặc định khi chưa chọn. */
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

/** INPUT: token biến. OUTPUT: nối vào prompt qua patch. */
function insertTokenIntoPrompt(token) {
  const current = String(props.data?.prompt_template || '')
  const sep = current && !current.endsWith(' ') ? ' ' : ''

  updateField('prompt_template', `${current}${sep}${token}`)
}

/** INPUT: nhánh hiện tại. OUTPUT: patch thêm một nhánh phản hồi. */
function addResponseRoute() {
  const idx = responseRoutes.value.length + 1

  const next = [
    ...responseRoutes.value.map(r => ({ ...r })),
    { key: `route_${idx}`, label: `Phản hồi ${idx}`, keywords: [], stay_on_node: false },
  ]

  updateField('response_routes', next)
}

/** INPUT: vị trí, trường và giá trị. OUTPUT: patch nhánh chuẩn hóa mã/từ khóa. */
function updateResponseRoute(idx, field, val) {
  const next = responseRoutes.value.map((r, i) => {
    if (i !== idx)
      return { ...r }

    if (field === 'key')
      return { ...r, key: slugifyWorkflowCode(val) }

    if (field === 'keywords') {
      return {
        ...r,
        keywords: String(val || '')
          .split(/[,;\n]+/)
          .map(s => s.trim())
          .filter(Boolean),
      }
    }

    return { ...r, [field]: val }
  })

  updateField('response_routes', next)
}

/** INPUT: vị trí. OUTPUT: patch danh sách bỏ nhánh đã chọn. */
function removeResponseRoute(idx) {
  updateField('response_routes', responseRoutes.value.filter((_, i) => i !== idx))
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
      :model-value="props.data?.output_key ?? 'last_agent'"
      label="Biến lưu kết quả chặng (output_key)"
      placeholder="vd: design_proposal, draft_quote..."
      density="compact"
      @update:model-value="val => updateField('output_key', val)"
      @blur="normalizeOutputKey"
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
      :model-value="props.data?.consume_pending_attachments !== false"
      label="Tự đính kèm ảnh/file từ chuyên gia hậu trường"
      color="info"
      density="compact"
      hide-details
      @update:model-value="val => updateField('consume_pending_attachments', Boolean(val))"
    />

    <VSwitch
      v-if="!isBackgroundMode"
      :model-value="Boolean(props.data?.wait_for_reply)"
      label="Dừng chờ khách phản hồi tại chặng này"
      color="warning"
      density="compact"
      hide-details
      @update:model-value="val => updateField('wait_for_reply', Boolean(val))"
    />

    <div
      v-if="!isBackgroundMode && props.data?.wait_for_reply"
      class="pa-3 border rounded-lg d-flex flex-column gap-3"
    >
      <AppTextField
        :model-value="Math.max(1, Math.round(Number(props.data?.timeout_seconds ?? 7200) / 60))"
        type="number"
        min="1"
        label="Hẹn giờ chờ phản hồi (phút)"
        density="compact"
        @update:model-value="val => updateField('timeout_seconds', Math.max(60, Number(val || 120) * 60))"
      />

      <AppTextField
        :model-value="props.data?.confirmation_context || ''"
        label="Ngữ cảnh chờ khách xác nhận (khóa chữ 'Ok')"
        placeholder="VD: Xác nhận duyệt mẫu thiết kế / Xác nhận báo giá & đặt đơn"
        density="compact"
        @update:model-value="val => updateField('confirmation_context', val)"
      />

      <AppCombobox
        :model-value="watchedSlots"
        label="Thông số theo dõi đổi ý (rẽ cổng slot_changed)"
        placeholder="Chọn hoặc gõ tên slot (size, qty...)"
        :items="slotSuggestions"
        multiple
        chips
        closable-chips
        density="compact"
        @update:model-value="val => updateField('watched_slots', Array.isArray(val) ? val : [])"
      />

      <AppCombobox
        :model-value="invalidateStateKeys"
        label="Biến kết quả cần hủy khi khách đổi thông số"
        placeholder="VD: tem_match, design_proposal..."
        :items="stateKeySuggestions"
        multiple
        chips
        closable-chips
        density="compact"
        @update:model-value="val => updateField('invalidate_state_keys', Array.isArray(val) ? val : [])"
      />

      <VDivider />

      <div class="d-flex align-center justify-space-between">
        <span class="text-caption font-weight-semibold text-high-emphasis">
          Nhánh rẽ khi khách phản hồi ({{ responseRoutes.length }})
        </span>
        <VBtn
          size="x-small"
          color="primary"
          variant="tonal"
          prepend-icon="tabler-plus"
          @click="addResponseRoute"
        >
          Thêm nhánh
        </VBtn>
      </div>

      <div
        v-for="(route, idx) in responseRoutes"
        :key="idx"
        class="pa-2 border rounded d-flex flex-column gap-2"
      >
        <div class="d-flex align-center justify-space-between">
          <code class="text-caption text-primary">{{ route.key || '...' }}</code>
          <VBtn
            icon="tabler-trash"
            size="x-small"
            variant="text"
            color="error"
            @click="removeResponseRoute(idx)"
          />
        </div>

        <VRow dense>
          <VCol cols="6">
            <AppTextField
              :model-value="route.key"
              label="Mã cổng (key)"
              density="compact"
              @update:model-value="val => updateResponseRoute(idx, 'key', val)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              :model-value="route.label"
              label="Nhãn hiển thị"
              density="compact"
              @update:model-value="val => updateResponseRoute(idx, 'label', val)"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              :model-value="Array.isArray(route.keywords) ? route.keywords.join(', ') : ''"
              label="Từ khóa khớp nhanh (0 token)"
              placeholder="ok, chốt, duyệt mẫu"
              density="compact"
              @update:model-value="val => updateResponseRoute(idx, 'keywords', val)"
            />
          </VCol>
        </VRow>

        <VSwitch
          :model-value="Boolean(route.stay_on_node)"
          label="Giữ khách ở lại chặng này sau khi đáp (hỏi phụ)"
          color="secondary"
          density="compact"
          hide-details
          @update:model-value="val => updateResponseRoute(idx, 'stay_on_node', Boolean(val))"
        />
      </div>
    </div>
  </div>
</template>
