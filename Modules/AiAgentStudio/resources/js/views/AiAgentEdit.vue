<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Chi tiết, Chỉnh sửa & Sandbox Test AI Agent
  (`AiAgentEdit.vue`).
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import AiAgentExecutionsPanel from '../components/AiAgentExecutionsPanel.vue'
import AiAgentFormFields from '../components/AiAgentFormFields.vue'
import AiAgentSandboxPanel from '../components/AiAgentSandboxPanel.vue'
import AiSkillImpactDialog from '../components/dialogs/AiSkillImpactDialog.vue'
import { aiSkillApi } from '../services/aiSkillApi'
import { useAiAgentsStore } from '../stores/aiAgents'
import { getMappingModeMeta, getReadinessMeta } from '../utils/aiSkillMeta'

const route = useRoute()
const router = useRouter()
const store = useAiAgentsStore()
const snackbar = useSnackbar()

const agentId = computed(() => String(route.params.id ?? ''))
const activeTab = ref(['sandbox', 'executions'].includes(route.query.tab) ? route.query.tab : 'config')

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
  scenarios_enabled: false,
})
/* eslint-enable camelcase */

const form = ref(blankForm())
const originalTools = ref([])
const originalEntities = ref([])
const readinessData = ref(null)
const loadingReadiness = shallowRef(false)
const impactOpen = shallowRef(false)
const impactData = ref(null)

const readinessMap = computed(() => {
  const map = {}
  for (const item of (readinessData.value?.items || []))
    map[item.skill] = item

  return map
})

const readinessItems = computed(() => (Array.isArray(readinessData.value?.items) ? readinessData.value.items : []))
const readinessSummary = computed(() => readinessData.value?.summary || {})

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
    scenarios_enabled: Boolean(agent.scenarios_enabled),
  }
  originalTools.value = Array.isArray(agent.enabled_tools_json) ? [...agent.enabled_tools_json] : []
  originalEntities.value = Array.isArray(agent.allowed_query_entities_json) ? [...agent.allowed_query_entities_json] : []
  /* eslint-enable camelcase */
}

async function loadReadiness() {
  if (!agentId.value)
    return

  loadingReadiness.value = true
  try {
    readinessData.value = await aiSkillApi.agentSkillReadiness(agentId.value)
  } catch {
    readinessData.value = null
  } finally {
    loadingReadiness.value = false
  }
}

async function loadAgent() {
  if (!agentId.value)
    return

  try {
    const data = await store.fetchAgent(agentId.value)

    hydrateForm(data)
    loadReadiness()
  } catch (e) {
    snackbar.error(e?.data?.message ?? e?.message ?? 'Không tải được thông tin AI Agent')
  }
}

function goBackToList() {
  router.push({ name: 'admin-ai-agent-studio-agents-list' })
}

async function performSave() {
  try {
    const payload = { ...form.value }
    if (store.currentAgent?.is_system)
      delete payload.code

    const updated = await store.updateAgent(agentId.value, payload)

    hydrateForm(updated)
    loadReadiness()
    snackbar.success('Cập nhật AI Agent thành công.')
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    const msg = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Cập nhật Agent thất bại')

    snackbar.error(msg)
  }
}

async function handleUpdate() {
  const nextTools = new Set(Array.isArray(form.value.enabled_tools_json) ? form.value.enabled_tools_json : [])
  const nextEntities = new Set(Array.isArray(form.value.allowed_query_entities_json) ? form.value.allowed_query_entities_json : [])
  const nextSkills = new Set(Array.isArray(form.value.enabled_skills_json) ? form.value.enabled_skills_json : [])

  const removedTools = originalTools.value.filter(key => !nextTools.has(key))
  const removedEntities = originalEntities.value.filter(key => !nextEntities.has(key))

  if ((removedTools.length || removedEntities.length) && nextSkills.size > 0) {
    try {
      /* eslint-disable camelcase -- payload backend AiSkillReadinessController */
      const impact = await aiSkillApi.previewImpact({
        tool_keys_removed: removedTools,
        resource_keys_removed: removedEntities,
      })

      const relevant = (impact?.impacts || []).filter(
        row => row.agent_id === Number(agentId.value) && nextSkills.has(row.skill_code),
      )

      if (relevant.length) {
        const becameBlocked = relevant.filter(r => r.after_status === 'blocked' || r.after_status === 'incompatible').length
        const becameDisabled = relevant.filter(r => r.after_status === 'disabled').length
        const becameDegraded = relevant.filter(r => r.after_status === 'degraded' && r.before_status === 'ready').length

        impactData.value = {
          ...impact,
          has_breaking_impact: (becameBlocked + becameDisabled) > 0,
          summary: {
            affected_agents_count: 1,
            affected_skills_count: relevant.length,
            became_disabled: becameDisabled,
            became_blocked: becameBlocked,
            became_degraded: becameDegraded,
          },
          impacts: relevant,
        }
        impactOpen.value = true

        return
      }
      /* eslint-enable camelcase */
    } catch {
      // Fallback: không chặn lưu nếu endpoint preview impact tạm gián đoạn.
    }
  }

  await performSave()
}

watch(agentId, loadAgent)

watch(
  () => route.query.tab,
  tab => {
    if (tab === 'sandbox' || tab === 'config' || tab === 'executions')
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
      <VTab
        value="executions"
        prepend-icon="tabler-history"
      >
        Nhật ký chạy &amp; Soi Prompt
      </VTab>
    </VTabs>

    <VWindow v-model="activeTab">
      <VWindowItem value="config">
        <VCard
          v-if="readinessItems.length"
          class="mb-5"
        >
          <VCardItem>
            <VCardTitle class="d-flex align-center gap-2 flex-wrap">
              <VIcon
                icon="tabler-heart-rate-monitor"
                color="primary"
                size="20"
              />
              <span>Trạng thái sẵn sàng Skill (theo cấu hình đã lưu)</span>
              <VChip
                v-if="readinessData?.enforcement_mode"
                size="x-small"
                variant="tonal"
                :color="readinessData.enforcement_mode === 'enforce' ? 'warning' : 'secondary'"
              >
                mode: {{ readinessData.enforcement_mode }}
              </VChip>
            </VCardTitle>
            <template #append>
              <VBtn
                size="small"
                variant="tonal"
                color="secondary"
                prepend-icon="tabler-refresh"
                :loading="loadingReadiness"
                @click="loadReadiness"
              >
                Kiểm tra lại
              </VBtn>
            </template>
          </VCardItem>

          <VDivider />

          <VCardText class="d-flex flex-column gap-3">
            <div class="d-flex flex-wrap gap-2">
              <VChip
                v-if="readinessSummary.ready"
                size="small"
                color="success"
                variant="tonal"
              >
                {{ readinessSummary.ready }} sẵn sàng
              </VChip>
              <VChip
                v-if="readinessSummary.degraded"
                size="small"
                color="warning"
                variant="tonal"
              >
                {{ readinessSummary.degraded }} suy giảm
              </VChip>
              <VChip
                v-if="readinessSummary.blocked"
                size="small"
                color="error"
                variant="tonal"
              >
                {{ readinessSummary.blocked }} bị chặn
              </VChip>
              <VChip
                v-if="readinessSummary.incompatible"
                size="small"
                color="error"
                variant="tonal"
              >
                {{ readinessSummary.incompatible }} khai báo lỗi
              </VChip>
              <VChip
                v-if="readinessSummary.disabled"
                size="small"
                color="secondary"
                variant="tonal"
              >
                {{ readinessSummary.disabled }} đang tắt
              </VChip>
            </div>

            <VTable density="compact">
              <thead>
                <tr>
                  <th>Skill</th>
                  <th>Khai báo</th>
                  <th>Trạng thái</th>
                  <th>Chi tiết thiếu / cảnh báo</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="item in readinessItems"
                  :key="item.skill"
                >
                  <td><code>{{ item.skill }}</code></td>
                  <td>
                    <VChip
                      size="x-small"
                      variant="outlined"
                      :color="getMappingModeMeta(item.mapping_mode).color"
                    >
                      {{ getMappingModeMeta(item.mapping_mode).label }}
                    </VChip>
                  </td>
                  <td>
                    <VChip
                      size="x-small"
                      variant="tonal"
                      :color="getReadinessMeta(item.status).color"
                      :prepend-icon="getReadinessMeta(item.status).icon"
                    >
                      {{ getReadinessMeta(item.status).label }}
                    </VChip>
                  </td>
                  <td class="text-caption text-medium-emphasis">
                    <div v-if="item.reasons?.length">
                      {{ item.reasons.join(' · ') }}
                    </div>
                    <span v-else>Đủ toàn bộ Tool &amp; nguồn dữ liệu.</span>
                  </td>
                </tr>
              </tbody>
            </VTable>
          </VCardText>
        </VCard>

        <AiAgentFormFields
          v-model="form"
          is-edit
          :is-system="Boolean(store.currentAgent?.is_system)"
          :skill-readiness-map="readinessMap"
        />
      </VWindowItem>

      <VWindowItem value="sandbox">
        <AiAgentSandboxPanel :locked-agent="store.currentAgent" />
      </VWindowItem>

      <VWindowItem value="executions">
        <AiAgentExecutionsPanel :agent-id="agentId" />
      </VWindowItem>
    </VWindow>

    <AiSkillImpactDialog
      v-model="impactOpen"
      :impact="impactData"
      title="Gỡ công cụ / dữ liệu sẽ ảnh hưởng tới Skill đang bật"
      confirm-label="Vẫn lưu cấu hình"
      @confirm="performSave"
    />
  </div>
</template>
