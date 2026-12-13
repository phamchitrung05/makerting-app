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
import { computed, onMounted } from 'vue'
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'
import { getKnowledgeDomainMeta } from '../data/aiKnowledgeStaticData'
import { useAiAgentsStore } from '../stores/aiAgents'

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
})

const emit = defineEmits(['update:modelValue'])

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

const toolOptions = computed(() =>
  agentStore.tools.map(t => ({
    value: t.key,
    title: `${t.label} (${t.key})`,
  })),
)

const skillOptions = computed(() =>
  agentStore.skills.map(s => ({
    value: s.code,
    title: `${s.name} (${s.code})`,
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

      <VCard>
        <VCardTitle class="pt-5 px-5">
          Công cụ (Tools) & Kỹ năng (Skills)
        </VCardTitle>
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="form.enabled_tools_json"
                :items="toolOptions"
                item-title="title"
                item-value="value"
                label="Danh sách Tools được phép gọi"
                multiple
                chips
                closable-chips
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.enabled_skills_json"
                :items="skillOptions"
                item-title="title"
                item-value="value"
                label="Danh sách Skills đính kèm"
                multiple
                chips
                closable-chips
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>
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
