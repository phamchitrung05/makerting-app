<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Chi tiết, Chỉnh sửa & Sandbox Test AI Agent
  (`AiAgentEdit.vue`).
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiAgentFormFields from '../components/AiAgentFormFields.vue'
import AiAgentSandboxPanel from '../components/AiAgentSandboxPanel.vue'
import { useAiAgentsStore } from '../stores/aiAgents'

const route = useRoute()
const router = useRouter()
const store = useAiAgentsStore()
const snackbar = useSnackbar()

const agentId = computed(() => String(route.params.id ?? ''))
const activeTab = ref(route.query.tab === 'sandbox' ? 'sandbox' : 'config')

/* eslint-disable camelcase -- schema fields match UpdateAiAgentRequest */
const blankForm = () => ({
  code: '',
  name: '',
  module_scope: 'general',
  description: '',
  system_prompt: '',
  ai_provider_id: null,
  ai_model_id: null,
  writing_profile_id: null,
  temperature: 0.4,
  max_steps: 6,
  max_tokens: 4096,
  enabled_tools_json: [],
  enabled_skills_json: [],
  allowed_knowledge_domains_json: ['chung_toan_shop'],
  allowed_query_entities_json: [],
  is_active: true,
})
/* eslint-enable camelcase */

const form = ref(blankForm())

function hydrateForm(agent) {
  if (!agent)
    return

  /* eslint-disable camelcase -- map fields from AiAgentResource */
  form.value = {
    code: agent.code || '',
    name: agent.name || '',
    module_scope: agent.module_scope || 'general',
    description: agent.description || '',
    system_prompt: agent.system_prompt || '',
    ai_provider_id: agent.ai_provider_id ?? null,
    ai_model_id: agent.ai_model_id ?? null,
    writing_profile_id: agent.writing_profile_id ?? null,
    temperature: Number(agent.temperature ?? 0.4),
    max_steps: Number(agent.max_steps ?? 6),
    max_tokens: Number(agent.max_tokens ?? 4096),
    enabled_tools_json: Array.isArray(agent.enabled_tools_json) ? [...agent.enabled_tools_json] : [],
    enabled_skills_json: Array.isArray(agent.enabled_skills_json) ? [...agent.enabled_skills_json] : [],
    allowed_knowledge_domains_json: Array.isArray(agent.allowed_knowledge_domains_json) && agent.allowed_knowledge_domains_json.length
      ? [...agent.allowed_knowledge_domains_json]
      : ['chung_toan_shop'],
    allowed_query_entities_json: Array.isArray(agent.allowed_query_entities_json)
      ? [...agent.allowed_query_entities_json]
      : [],
    is_active: agent.is_active !== false,
  }
  /* eslint-enable camelcase */
}

async function loadAgent() {
  if (!agentId.value)
    return

  try {
    const data = await store.fetchAgent(agentId.value)

    hydrateForm(data)
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được thông tin AI Agent')
  }
}

function goBackToList() {
  router.push({ name: 'admin-ai-agent-studio-agents-list' })
}

async function handleUpdate() {
  try {
    const payload = { ...form.value }
    if (store.currentAgent?.is_system)
      delete payload.code

    const updated = await store.updateAgent(agentId.value, payload)

    hydrateForm(updated)
    snackbar.success('Cập nhật AI Agent thành công.')
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    const msg = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Cập nhật Agent thất bại')

    snackbar.error(msg)
  }
}

watch(agentId, loadAgent)

watch(
  () => route.query.tab,
  tab => {
    if (tab === 'sandbox' || tab === 'config')
      activeTab.value = tab
  },
)

onMounted(loadAgent)
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-4">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-2 flex-wrap">
          <h4 class="text-h4 font-weight-medium mb-1">
            {{ store.currentAgent?.name || `Agent #${agentId}` }}
          </h4>
          <VChip
            v-if="store.currentAgent?.is_system"
            size="small"
            color="info"
            variant="tonal"
          >
            Agent hệ thống
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          {{ store.currentAgent?.code || 'Cấu hình Domain tri thức, Tools và chạy thử trên Sandbox' }}
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          @click="goBackToList"
        >
          Quay lại danh sách
        </VBtn>
        <VBtn
          v-if="activeTab === 'config'"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          @click="handleUpdate"
        >
          Lưu cấu hình
        </VBtn>
      </div>
    </div>

    <VTabs
      v-model="activeTab"
      class="mb-4"
    >
      <VTab
        value="config"
        prepend-icon="tabler-settings"
      >
        Cấu hình &amp; Phân quyền Domain
      </VTab>
      <VTab
        value="sandbox"
        prepend-icon="tabler-flask"
      >
        Sandbox Test &amp; Train
      </VTab>
    </VTabs>

    <VWindow v-model="activeTab">
      <VWindowItem value="config">
        <AiAgentFormFields
          v-model="form"
          is-edit
          :is-system="Boolean(store.currentAgent?.is_system)"
        />
      </VWindowItem>

      <VWindowItem value="sandbox">
        <AiAgentSandboxPanel :locked-agent="store.currentAgent" />
      </VWindowItem>
    </VWindow>
  </div>
</template>
