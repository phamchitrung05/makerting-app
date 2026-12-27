<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Tạo AI Agent mới (`AiAgentCreate.vue`).
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiAgentFormFields from '../components/AiAgentFormFields.vue'
import { useAiAgentsStore } from '../stores/aiAgents'

const router = useRouter()
const store = useAiAgentsStore()
const snackbar = useSnackbar()

/* eslint-disable camelcase -- schema fields match StoreAiAgentRequest */
const form = ref({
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
  scenarios_enabled: false,
})
/* eslint-enable camelcase */

function goBackToList() {
  router.push({ name: 'admin-ai-agent-studio-agents-list' })
}

async function handleSave() {
  if (!form.value.name.trim() || !form.value.code.trim() || !form.value.system_prompt.trim()) {
    snackbar.error('Vui lòng nhập đầy đủ Tên, Mã code và System Prompt cho Agent.')

    return
  }

  try {
    const created = await store.createAgent(form.value)

    snackbar.success(`Đã tạo Agent "${created.name}" thành công.`)
    router.push({ name: 'admin-ai-agent-studio-agents-edit-id', params: { id: created.id } })
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    const msg = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Không thể tạo AI Agent')

    snackbar.error(msg)
  }
}
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-4">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Tạo Agent mới
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Thiết lập vai trò, System Prompt, công cụ và phân quyền Nhóm Tri thức được phép đọc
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
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          @click="handleSave"
        >
          Lưu Agent
        </VBtn>
      </div>
    </div>

    <AiAgentFormFields v-model="form" />
  </div>
</template>
