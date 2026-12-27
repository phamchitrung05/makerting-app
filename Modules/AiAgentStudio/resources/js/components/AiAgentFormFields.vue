<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối trường cấu hình dùng chung cho `AiAgentCreate.vue`
  và `AiAgentEdit.vue` (`AiAgentFormFields.vue`).
  =====================================================================

  Gom toàn bộ form cấu hình AI Agent để không trùng lặp code giữa Create/Edit:
  - Thông tin cơ bản (`code`, `name`, `module_scope`, `description`, `system_prompt`).
  - Khối chọn nhiều **Nhóm Tri thức được phép đọc (`allowed_knowledge_domains_json`)**
  kèm mô tả từng domain & cảnh báo bảo mật với nhóm `noi_bo_quan_ly`.
  - Chọn Provider / Model (lấy từ `useAiConfigStore`), tham số LLM (`temperature`,
  `max_steps`, `max_tokens`), Tools & Skills.
  =====================================================================
-->
<script setup>
import { computed, onMounted, shallowRef } from 'vue'
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'
import { getKnowledgeDomainMeta } from '../data/aiKnowledgeStaticData'
import { useAiAgentsStore } from '../stores/aiAgents'
import { evaluateSkillReadinessClient, getReadinessMeta } from '../utils/aiSkillMeta'
import AiQueryEntitiesPickerDialog from './dialogs/AiQueryEntitiesPickerDialog.vue'
import AiSkillsPickerDialog from './dialogs/AiSkillsPickerDialog.vue'
import AiToolsPickerDialog from './dialogs/AiToolsPickerDialog.vue'

const props = defineProps({
  modelValue: {
    type: Object,
    required: true,
  },
  isSystem: {
    type: Boolean,
    default: false,
  },
  isEdit: {
    type: Boolean,
    default: false,
  },
  skillReadinessMap: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['update:modelValue'])

defineOptions({ name: 'AiAgentFormFields' })

const agentStore = useAiAgentsStore()
const aiConfig = useAiConfigStore()

const form = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const providerOptions = computed(() =>
  aiConfig.providers
    .filter(p => p.is_active)
    .map(p => ({ value: p.id, title: `${p.name} (${p.driver})` })),
)

const modelOptions = computed(() => {
  const pid = form.value.ai_provider_id

  const source = pid
    ? aiConfig.providers.filter(p => p.id === pid)
    : aiConfig.providers

  return source.flatMap(p =>
    (p.models ?? [])
      .filter(m => m.is_enabled !== false)
      .map(m => ({
        value: m.id,
        title: `${m.label || m.remote_model_id} · ${p.name}`,
      })),
  )
})

const toolsDialogOpen = shallowRef(false)
const skillsDialogOpen = shallowRef(false)

const toolItems = computed(() => agentStore.tools || [])
const skillItems = computed(() => agentStore.skills || [])

const selectedTools = computed(() => (
  Array.isArray(form.value.enabled_tools_json)
    ? form.value.enabled_tools_json
    : []
))

const selectedToolObjects = computed(() => {
  const map = new Map(toolItems.value.map(item => [item.key, item]))

  return selectedTools.value.map(key => map.get(key) || { key, label: key })
})

const selectedSkills = computed(() => (
  Array.isArray(form.value.enabled_skills_json)
    ? form.value.enabled_skills_json
    : []
))

const selectedSkillObjects = computed(() => {
  const map = new Map(skillItems.value.map(item => [item.code, item]))

  return selectedSkills.value.map(code => {
    const skill = map.get(code) || { code, name: code }
    const client = evaluateSkillReadinessClient(skill, selectedTools.value, selectedQueryEntities.value)
    const server = props.skillReadinessMap?.[code]
    const status = client.status !== 'ready' ? client.status : (server?.status || client.status)

    return {
      ...skill,
      readinessStatus: status,
      readinessMeta: getReadinessMeta(status),
    }
  })
})

const writingProfileOptions = computed(() =>
  (agentStore.writingProfiles || []).map(p => ({
    value: p.id,
    title: p.content_type_label ? `${p.name} — ${p.content_type_label}` : p.name,
  })),
)

const domainItems = computed(() =>
  agentStore.knowledgeDomains.map(d => ({
    ...getKnowledgeDomainMeta(d.value),
    ...d,
  })),
)

/**
 * CHỨC NĂNG: Bật/tắt 1 nhóm domain trong `allowed_knowledge_domains_json`.
 */
const queryEntitiesDialogOpen = shallowRef(false)
const queryEntityItems = computed(() => agentStore.queryEntities || [])

const selectedQueryEntities = computed(() => (
  Array.isArray(form.value.allowed_query_entities_json)
    ? form.value.allowed_query_entities_json
    : []
))

const selectedQueryEntityObjects = computed(() => {
  const map = new Map(queryEntityItems.value.map(item => [item.entity, item]))

  return selectedQueryEntities.value.map(key => map.get(key) || { entity: key, label: key })
})

const hasQueryDataTool = computed(() => (
  Array.isArray(form.value.enabled_tools_json)
  && form.value.enabled_tools_json.includes('studio.query_data')
))

const hasSelectedQueryEntities = computed(() => selectedQueryEntities.value.length > 0)

function toggleDomain(domainValue) {
  const current = Array.isArray(form.value.allowed_knowledge_domains_json)
    ? [...form.value.allowed_knowledge_domains_json]
    : []

  const idx = current.indexOf(domainValue)
  if (idx === -1)
    current.push(domainValue)
  else
    current.splice(idx, 1)

  /* eslint-disable camelcase -- field API allowed_knowledge_domains_json */
  form.value = {
    ...form.value,
    allowed_knowledge_domains_json: current,
  }
  /* eslint-enable camelcase */
}

function hasDomain(domainValue) {
  return Array.isArray(form.value.allowed_knowledge_domains_json)
    && form.value.allowed_knowledge_domains_json.includes(domainValue)
}

/**
 * CHỨC NĂNG: Cập nhật danh sách nguồn dữ liệu từ dialog chọn.
 */
function applyQueryEntities(nextEntities) {
  /* eslint-disable camelcase -- field API allowed_query_entities_json */
  form.value = {
    ...form.value,
    allowed_query_entities_json: Array.isArray(nextEntities) ? [...nextEntities] : [],
  }
  /* eslint-enable camelcase */
}

/**
 * CHỨC NĂNG: Gỡ nhanh 1 nguồn dữ liệu khỏi `allowed_query_entities_json`.
 */
function removeQueryEntity(entityKey) {
  const next = selectedQueryEntities.value.filter(key => key !== entityKey)

  applyQueryEntities(next)
}

/**
 * CHỨC NĂNG: Cập nhật danh sách Tools được phép gọi từ dialog chọn.
 */
function applyTools(nextTools) {
  /* eslint-disable camelcase -- field API enabled_tools_json */
  form.value = {
    ...form.value,
    enabled_tools_json: Array.isArray(nextTools) ? [...nextTools] : [],
  }
  /* eslint-enable camelcase */
}

/**
 * CHỨC NĂNG: Gỡ nhanh 1 tool khỏi `enabled_tools_json`.
 */
function removeTool(toolKey) {
  applyTools(selectedTools.value.filter(key => key !== toolKey))
}

/**
 * CHỨC NĂNG: Cập nhật danh sách Skills đính kèm từ dialog chọn.
 */
function applySkills(nextSkills) {
  /* eslint-disable camelcase -- field API enabled_skills_json */
  form.value = {
    ...form.value,
    enabled_skills_json: Array.isArray(nextSkills) ? [...nextSkills] : [],
  }
  /* eslint-enable camelcase */
}

/**
 * CHỨC NĂNG: Gỡ nhanh 1 skill khỏi `enabled_skills_json`.
 */
function removeSkill(skillCode) {
  applySkills(selectedSkills.value.filter(code => code !== skillCode))
}

/**
 * CHỨC NĂNG: Bật nhanh tool `studio.query_data` khi Admin đã chọn nguồn dữ liệu.
 */
function enableQueryDataTool() {
  const current = Array.isArray(form.value.enabled_tools_json)
    ? [...form.value.enabled_tools_json]
    : []

  if (!current.includes('studio.query_data'))
    current.push('studio.query_data')

  /* eslint-disable camelcase -- field API enabled_tools_json */
  form.value = {
    ...form.value,
    enabled_tools_json: current,
  }
  /* eslint-enable camelcase */
}

function onProviderChange(newProviderId) {
  /* eslint-disable camelcase -- fields API ai_provider_id, ai_model_id */
  form.value = {
    ...form.value,
    ai_provider_id: newProviderId || null,
    ai_model_id: null,
  }
  /* eslint-enable camelcase */
}

onMounted(() => {
  agentStore.fetchMeta()
  if (!aiConfig.providersModelsAttempted && !aiConfig.loadingProviders)
    aiConfig.fetchProviders({ withModels: true })
})
</script>

<template>
  <VRow>
    <!-- Cột trái: Thông tin định danh, Prompt, Tools & Skills -->
    <VCol
      cols="12"
      lg="8"
    >
      <VCard class="mb-5">
        <VCardTitle class="pt-5 px-5">
          Thông tin Agent & Chỉ dẫn hệ thống
        </VCardTitle>
        <VCardText>
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.name"
                label="Tên hiển thị Agent"
                placeholder="vd: Trợ lý Tư vấn Bán hàng"
                required
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.code"
                label="Mã định danh (code)"
                placeholder="vd: omni_inbox.sales_consultant"
                :disabled="isEdit && isSystem"
                :hint="isEdit && isSystem ? 'Agent hệ thống không cho đổi mã code.' : 'Chỉ gồm chữ thường, số, dấu chấm, gạch ngang/dưới.'"
                persistent-hint
                required
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.module_scope"
                :items="agentStore.moduleScopes"
                item-title="label"
                item-value="value"
                label="Phạm vi module"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
              class="d-flex align-end"
            >
              <VSwitch
                v-model="form.is_active"
                label="Kích hoạt Agent"
                color="primary"
                inset
                hide-details
              />
            </VCol>

            <VCol cols="12">
              <VSwitch
                v-model="form.scenarios_enabled"
                label="Bật Kinh nghiệm Tình huống (Scenarios)"
                color="info"
                inset
                hint="Kẹp tối đa 1–2 hướng dẫn ứng xử mềm đã duyệt vào ngữ cảnh tư vấn (tách biệt với Q&A và không bao giờ ghi đè Skill / giá Product / thỏa thuận riêng trong phiên)."
                persistent-hint
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.writing_profile_id"
                :items="writingProfileOptions"
                item-title="title"
                item-value="value"
                label="Hồ sơ Văn phong mặc định (Writing Profile — tùy chọn)"
                placeholder="Không gắn mặc định (chỉ dùng System Prompt hoặc theo kênh)"
                clearable
                hint="Gắn 1 Writing Profile (khuyên dùng loại 'Văn phong AI Agent / Trợ lý') để Agent luôn giữ đúng chất giọng riêng ở mọi khung chat. Nếu kênh/hội thoại có chọn văn phong riêng sẽ ưu tiên theo kênh."
                persistent-hint
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.description"
                label="Mô tả vai trò Agent"
                rows="2"
                auto-grow
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.system_prompt"
                label="System Prompt (Chỉ dẫn gốc)"
                rows="7"
                auto-grow
                required
                hint="Các nguyên tắc (Rule) thuộc Domain được cấp bên cạnh sẽ tự động ghép thêm khi Agent chạy."
                persistent-hint
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <VCard class="mb-5">
        <VCardTitle class="pt-5 px-5 d-flex align-center justify-space-between flex-wrap gap-2">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-tool"
              color="primary"
              size="20"
            />
            <span>Danh sách Tools được phép gọi</span>
            <VChip
              size="x-small"
              color="primary"
              variant="tonal"
            >
              {{ selectedTools.length }} / {{ toolItems.length }}
            </VChip>
          </div>

          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-list-check"
            @click="toolsDialogOpen = true"
          >
            Chọn Tools
          </VBtn>
        </VCardTitle>
        <VCardSubtitle class="px-5">
          Chỉ cho phép Agent thực thi các công cụ đã được cấp quyền trong danh sách này.
        </VCardSubtitle>

        <VCardText class="d-flex flex-column gap-3">
          <div
            v-if="selectedToolObjects.length"
            class="d-flex flex-wrap gap-2"
          >
            <VChip
              v-for="tool in selectedToolObjects"
              :key="tool.key"
              size="small"
              color="primary"
              variant="tonal"
              closable
              @click:close="removeTool(tool.key)"
            >
              {{ tool.label }}
              <span class="text-caption text-medium-emphasis ms-1">({{ tool.key }})</span>
            </VChip>
          </div>

          <div
            v-else
            class="text-caption text-medium-emphasis"
          >
            {{ toolItems.length ? 'Chưa chọn tool nào. Bấm "Chọn Tools" để cấu hình.' : 'Chưa có tool nào đăng ký.' }}
          </div>
        </VCardText>
      </VCard>

      <VCard>
        <VCardTitle class="pt-5 px-5 d-flex align-center justify-space-between flex-wrap gap-2">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-book-2"
              color="info"
              size="20"
            />
            <span>Danh sách Skills đính kèm</span>
            <VChip
              size="x-small"
              color="info"
              variant="tonal"
            >
              {{ selectedSkills.length }} / {{ skillItems.length }}
            </VChip>
          </div>

          <VBtn
            size="small"
            variant="tonal"
            color="info"
            prepend-icon="tabler-list-check"
            @click="skillsDialogOpen = true"
          >
            Chọn Skills
          </VBtn>
        </VCardTitle>
        <VCardSubtitle class="px-5">
          Đính kèm các bộ hướng dẫn chuyên môn từ <code>ai_agent_skills</code> để Agent nạp khi xử lý tác vụ.
        </VCardSubtitle>

        <VCardText class="d-flex flex-column gap-3">
          <div
            v-if="selectedSkillObjects.length"
            class="d-flex flex-wrap gap-2"
          >
            <VChip
              v-for="skill in selectedSkillObjects"
              :key="skill.code"
              size="small"
              :color="skill.readinessStatus === 'ready' ? 'info' : skill.readinessMeta.color"
              :prepend-icon="skill.readinessStatus === 'ready' ? undefined : skill.readinessMeta.icon"
              variant="tonal"
              closable
              @click:close="removeSkill(skill.code)"
            >
              {{ skill.name }}
              <span class="text-caption text-medium-emphasis ms-1">({{ skill.code }})</span>
            </VChip>
          </div>

          <div
            v-else
            class="text-caption text-medium-emphasis"
          >
            {{ skillItems.length ? 'Chưa chọn skill nào. Bấm "Chọn Skills" để cấu hình.' : 'Chưa có skill nào đang kích hoạt.' }}
          </div>
        </VCardText>
      </VCard>

      <AiToolsPickerDialog
        v-model="toolsDialogOpen"
        :tools="toolItems"
        :selected="selectedTools"
        @confirm="applyTools"
      />

      <AiSkillsPickerDialog
        v-model="skillsDialogOpen"
        :skills="skillItems"
        :selected="selectedSkills"
        :agent-tools="selectedTools"
        :agent-entities="selectedQueryEntities"
        :readiness-map="props.skillReadinessMap"
        @confirm="applySkills"
      />
    </VCol>

    <!-- Cột phải: Phân quyền Nhóm Tri thức (Domain) & Model AI -->
    <VCol
      cols="12"
      lg="4"
    >
      <VCard class="mb-5">
        <VCardTitle class="pt-5 px-5 d-flex align-center gap-2">
          <VIcon
            icon="tabler-shield-lock"
            color="primary"
            size="20"
          />
          <span>Nhóm Tri thức được phép đọc</span>
        </VCardTitle>
        <VCardSubtitle class="px-5">
          Khóa cứng SQL ở tầng Database — Agent chỉ thấy Q&A, Guideline và Rule thuộc các nhóm được chọn.
        </VCardSubtitle>

        <VCardText class="d-flex flex-column gap-3">
          <div
            v-for="domain in domainItems"
            :key="domain.value"
            class="pa-3 rounded border cursor-pointer domain-select-card"
            :class="hasDomain(domain.value) ? `border-${domain.color} bg-var-theme-surface` : 'border-opacity-50'"
            @click="toggleDomain(domain.value)"
          >
            <div class="d-flex align-start gap-2">
              <VCheckboxBtn
                :model-value="hasDomain(domain.value)"
                :color="domain.color"
                density="compact"
                @click.stop="toggleDomain(domain.value)"
              />

              <div class="flex-grow-1">
                <div class="d-flex align-center gap-2 flex-wrap">
                  <VIcon
                    :icon="domain.icon"
                    :color="domain.color"
                    size="16"
                  />
                  <span class="text-body-2 font-weight-semibold">
                    {{ domain.label }}
                  </span>
                  <VChip
                    v-if="domain.value === 'noi_bo_quan_ly'"
                    size="x-small"
                    color="error"
                    variant="tonal"
                  >
                    Bảo mật
                  </VChip>
                </div>

                <div class="text-caption text-medium-emphasis mt-1">
                  {{ domain.description }}
                </div>
              </div>
            </div>
          </div>

          <VAlert
            v-if="hasDomain('noi_bo_quan_ly')"
            type="warning"
            variant="tonal"
            density="compact"
          >
            Lưu ý: Nhóm <strong>Nội bộ Quản lý</strong> chỉ nên cấp cho Agent quản trị nội bộ, không cấp cho Agent chat trực tiếp với khách.
          </VAlert>
        </VCardText>
      </VCard>

      <VCard class="mb-5">
        <VCardTitle class="pt-5 px-5 d-flex align-center justify-space-between flex-wrap gap-2">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-database-search"
              color="primary"
              size="20"
            />
            <span>Nguồn dữ liệu tra cứu</span>
            <VChip
              size="x-small"
              color="primary"
              variant="tonal"
            >
              {{ selectedQueryEntities.length }} / {{ queryEntityItems.length }}
            </VChip>
          </div>

          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-list-check"
            @click="queryEntitiesDialogOpen = true"
          >
            Chọn nguồn dữ liệu
          </VBtn>
        </VCardTitle>
        <VCardSubtitle class="px-5">
          Phân quyền entity cho Meta-Tool <code>studio.query_data</code> — Agent chỉ đọc được bảng &amp; trường nằm trong whitelist.
        </VCardSubtitle>

        <VCardText class="d-flex flex-column gap-3">
          <div
            v-if="selectedQueryEntityObjects.length"
            class="d-flex flex-wrap gap-2"
          >
            <VChip
              v-for="entity in selectedQueryEntityObjects"
              :key="entity.entity"
              size="small"
              color="primary"
              variant="tonal"
              closable
              @click:close="removeQueryEntity(entity.entity)"
            >
              {{ entity.label }}
              <span class="text-caption text-medium-emphasis ms-1">({{ entity.entity }})</span>
            </VChip>
          </div>

          <div
            v-else
            class="text-caption text-medium-emphasis"
          >
            {{ queryEntityItems.length ? 'Chưa chọn nguồn dữ liệu nào. Bấm "Chọn nguồn dữ liệu" để cấu hình.' : 'Chưa có nguồn dữ liệu nào đăng ký.' }}
          </div>

          <VAlert
            v-if="hasSelectedQueryEntities && !hasQueryDataTool"
            type="info"
            variant="tonal"
            density="compact"
          >
            <div class="d-flex flex-column gap-2">
              <span>Agent chưa bật tool <strong>studio.query_data</strong> nên chưa thể tra cứu các nguồn vừa chọn.</span>
              <div>
                <VBtn
                  size="x-small"
                  color="primary"
                  variant="flat"
                  @click="enableQueryDataTool"
                >
                  Bật tool studio.query_data
                </VBtn>
              </div>
            </div>
          </VAlert>
        </VCardText>
      </VCard>

      <AiQueryEntitiesPickerDialog
        v-model="queryEntitiesDialogOpen"
        :entities="queryEntityItems"
        :selected="selectedQueryEntities"
        @confirm="applyQueryEntities"
      />

      <VCard>
        <VCardTitle class="pt-5 px-5">
          Mô hình & Tham số LLM
        </VCardTitle>
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppSelect
                :model-value="form.ai_provider_id"
                :items="providerOptions"
                item-title="title"
                item-value="value"
                label="Nhà cung cấp AI (tùy chọn)"
                clearable
                @update:model-value="onProviderChange"
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.ai_model_id"
                :items="modelOptions"
                item-title="title"
                item-value="value"
                label="Mô hình (tùy chọn)"
                clearable
              />
            </VCol>

            <VCol cols="4">
              <AppTextField
                v-model.number="form.temperature"
                type="number"
                step="0.05"
                min="0"
                max="2"
                label="Temp"
              />
            </VCol>

            <VCol cols="4">
              <AppTextField
                v-model.number="form.max_steps"
                type="number"
                min="1"
                max="15"
                label="Max steps"
              />
            </VCol>

            <VCol cols="4">
              <AppTextField
                v-model.number="form.max_tokens"
                type="number"
                min="64"
                max="128000"
                label="Max tokens"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>

<style scoped>
.domain-select-card {
  transition: border-color 0.15s ease, background-color 0.15s ease;
}
</style>
