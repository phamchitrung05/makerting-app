<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Kiểm chứng A/B & Sức khỏe" (Pha 3) nhúng trong
  `AiKnowledgeList.vue`.
  =====================================================================
  - Giám sát ngưỡng chuyển đổi `pgvector` (tổng vector / 50.000), tình
    trạng Python Engine và 3 chốt an toàn 4 lớp.
  - Quản lý bộ ca kiểm thử chuẩn (tạo tay hoặc nạp nhanh từ lịch sử
    nhân viên sửa AI) và chạy phiên Replay A/B (`prompt_only` / `llm_ab`).
  - So sánh Mù Phương án 1 vs Phương án 2 (ẩn nhãn Baseline/Candidate
    tới khi nhân viên bấm chấm) + nút Rollback / Tắt khẩn cấp 1 chạm.
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import {
  createEvalCase,
  deleteEvalCase,
  getLearningHealth,
  listEvalCases,
  listEvalRuns,
  quickRollbackScenario,
  seedEvalCases,
  showEvalRun,
  startEvalRun,
  submitEvalVerdict,
} from '../../services/aiLearningEvalApi'

const snackbar = useSnackbar()

const loading = shallowRef(false)
const runningReplay = shallowRef(false)
const seeding = shallowRef(false)
const createDialogOpen = shallowRef(false)
const creatingCase = shallowRef(false)
const busyVerdictId = shallowRef(null)
const busyRollbackId = shallowRef(null)

const health = ref(null)
const cases = ref([])
const agents = ref([])
const approvedScenarios = ref([])
const runs = ref([])
const activeRun = ref(null)

const runConfig = ref({
  name: '',
  ai_agent_id: null,
  mode: 'prompt_only',
  limit: 20,
})

const newCaseForm = ref({
  title: '',
  case_type: 'scenario_ab',
  input_context: '',
  customer_message: '',
  expected_behavior: '',
  forbiddenText: '',
})

const modeOptions = [
  { title: 'So sánh nhanh Prompt & Khớp (0 tốn token)', value: 'prompt_only' },
  { title: 'Sinh câu trả lời thật A vs B qua LLM (Chấm mù)', value: 'llm_ab' },
]

const agentOptions = computed(() => [
  { title: 'Mặc định toàn domain (không giới hạn Agent)', value: null },
  ...agents.value.map(a => ({
    title: `${a.name} (${a.code})${a.scenarios_enabled ? ' — Đang bật Scenario' : ' — Đang tắt Scenario'}`,
    value: a.id,
  })),
])

const gateColor = computed(() => {
  const st = health.value?.vector_index?.gate_status
  if (st === 'recommend_pgvector_migration')
    return 'error'
  if (st === 'approaching_threshold')
    return 'warning'
  if (st === 'running_on_pgvector')
    return 'info'

  return 'success'
})

function recommendationMeta(rec) {
  if (rec === 'ready_to_expand')
    return { label: 'Đạt chuẩn mở rộng', color: 'success', icon: 'tabler-circle-check' }
  if (rec === 'hold_or_rollback')
    return { label: 'Chưa đạt — Nên giữ lại / Rollback', color: 'error', icon: 'tabler-alert-triangle' }

  return { label: 'Chờ nhân viên chấm mù', color: 'warning', icon: 'tabler-clock' }
}

/**
 * CHỨC NĂNG: Trộn 2 cột Phương án 1 / Phương án 2 theo `blind_order` để nhân viên chấm mù công bằng.
 * Chỉ mở lộ nhãn "Bản gốc A (Baseline)" vs "Bản mới B (Có Tình huống)" sau khi đã chấm.
 */
function blindOptionsFor(result) {
  const isAb = result.blind_order !== 'ba'

  return [
    {
      slot: 1,
      actual: isAb ? 'baseline' : 'candidate',
      verdictKey: isAb ? 'prefer_baseline' : 'prefer_candidate',
      text: isAb ? result.baseline_reply : result.candidate_reply,
    },
    {
      slot: 2,
      actual: isAb ? 'candidate' : 'baseline',
      verdictKey: isAb ? 'prefer_candidate' : 'prefer_baseline',
      text: isAb ? result.candidate_reply : result.baseline_reply,
    },
  ]
}

async function loadAll() {
  loading.value = true
  try {
    const [h, c, r] = await Promise.all([
      getLearningHealth(),
      listEvalCases({ per_page: 50 }),
      listEvalRuns({ per_page: 15 }),
    ])
    health.value = h
    cases.value = Array.isArray(c?.items) ? c.items : []
    agents.value = Array.isArray(c?.agents) ? c.agents : []
    approvedScenarios.value = Array.isArray(c?.approved_scenarios) ? c.approved_scenarios : []
    runs.value = Array.isArray(r?.items) ? r.items : []

    if (runs.value.length > 0 && !activeRun.value)
      await openRun(runs.value[0].id)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    loading.value = false
  }
}

async function openRun(runId) {
  try {
    activeRun.value = await showEvalRun(runId)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleSeedCases() {
  seeding.value = true
  try {
    const res = await seedEvalCases({ limit: 20 })
    snackbar.success(`Đã trích thêm ${res?.created_count ?? 0} ca kiểm thử mới từ lịch sử tình huống.`)
    await loadAll()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    seeding.value = false
  }
}

async function handleCreateCase() {
  if (!newCaseForm.value.title.trim() || !newCaseForm.value.customer_message.trim()) {
    snackbar.error('Vui lòng nhập Tên ca kiểm thử và Tin nhắn khách.')

    return
  }

  creatingCase.value = true
  try {
    const forbidden = String(newCaseForm.value.forbiddenText || '')
      .split(/[\r\n,]+/)
      .map(s => s.trim())
      .filter(Boolean)

    await createEvalCase({
      title: newCaseForm.value.title.trim(),
      case_type: newCaseForm.value.case_type,
      input_context: newCaseForm.value.input_context.trim() || null,
      customer_message: newCaseForm.value.customer_message.trim(),
      expected_behavior: newCaseForm.value.expected_behavior.trim() || null,
      forbidden_patterns_json: forbidden,
    })

    createDialogOpen.value = false
    newCaseForm.value = { title: '', case_type: 'scenario_ab', input_context: '', customer_message: '', expected_behavior: '', forbiddenText: '' }
    snackbar.success('Đã thêm ca kiểm thử chuẩn.')
    await loadAll()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    creatingCase.value = false
  }
}

async function handleDeleteCase(item) {
  try {
    await deleteEvalCase(item.id)
    snackbar.success('Đã xóa ca kiểm thử.')
    await loadAll()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
}

async function handleRunReplay() {
  if (cases.value.length === 0) {
    snackbar.error('Chưa có ca kiểm thử nào — hãy bấm "Nạp từ lịch sử NV sửa AI" hoặc "Thêm ca chuẩn" trước.')

    return
  }

  runningReplay.value = true
  try {
    const created = await startEvalRun({
      name: runConfig.value.name.trim() || undefined,
      ai_agent_id: runConfig.value.ai_agent_id,
      mode: runConfig.value.mode,
      limit: Number(runConfig.value.limit || 20),
    })
    activeRun.value = created
    snackbar.success(`Đã chạy xong Replay A/B #${created.id}.`)
    await loadAll()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    runningReplay.value = false
  }
}

async function handleVote(result, verdict) {
  busyVerdictId.value = result.id
  try {
    await submitEvalVerdict(result.id, { human_verdict: verdict })
    if (activeRun.value?.id)
      await openRun(activeRun.value.id)
    snackbar.success('Đã ghi nhận phiếu chấm mù & cập nhật khuyến nghị.')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyVerdictId.value = null
  }
}

async function handleQuickRollback(scenario, action = 'rollback') {
  busyRollbackId.value = scenario.id
  try {
    const targetVersion = Math.max(1, Number(scenario.active_version_number || 1) - 1)
    await quickRollbackScenario(scenario.id, { action, target_version: targetVersion })
    snackbar.success(action === 'disable'
      ? `Đã tắt khẩn cấp ${scenario.code}.`
      : `Đã hoàn tác nhanh ${scenario.code} về v${targetVersion}.`)
    await loadAll()
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyRollbackId.value = null
  }
}

onMounted(loadAll)
</script>

<template>
  <div>
    <!-- 1. Sức khỏe Hệ thống & Cổng chuyển đổi pgvector -->
    <VRow class="mb-5">
      <VCol
        cols="12"
        md="7"
      >
        <VCard class="h-100">
          <VCardItem>
            <template #prepend>
              <VAvatar
                :color="gateColor"
                variant="tonal"
                rounded
              >
                <VIcon icon="tabler-database-cog" />
              </VAvatar>
            </template>
            <VCardTitle>Cổng chỉ mục Vector &amp; Ngưỡng chuyển đổi pgvector</VCardTitle>
            <VCardSubtitle>
              Driver hiện tại: <strong>{{ health?.vector_index?.active_driver || 'database' }}</strong>
            </VCardSubtitle>
            <template #append>
              <VBtn
                size="small"
                variant="tonal"
                color="secondary"
                prepend-icon="tabler-refresh"
                :loading="loading"
                @click="loadAll"
              >
                Làm mới
              </VBtn>
            </template>
          </VCardItem>

          <VCardText>
            <div class="d-flex justify-space-between align-center mb-1 text-body-2">
              <span>Tổng vector đang lưu</span>
              <strong>
                {{ health?.vector_index?.total_vectors ?? 0 }} / {{ health?.vector_index?.switch_threshold ?? 50000 }}
                ({{ health?.vector_index?.usage_percent ?? 0 }}%)
              </strong>
            </div>
            <VProgressLinear
              :model-value="health?.vector_index?.usage_percent ?? 0"
              :color="gateColor"
              height="8"
              rounded
              class="mb-3"
            />
            <VAlert
              :color="gateColor"
              variant="tonal"
              density="compact"
              class="mb-3"
            >
              {{ health?.vector_index?.recommendation || 'Đang kiểm tra trạng thái chỉ mục vector...' }}
            </VAlert>

            <div class="d-flex flex-wrap gap-2">
              <VChip
                size="small"
                variant="tonal"
                color="primary"
              >
                Q&amp;A: {{ health?.vector_index?.by_entity_type?.qa ?? 0 }}
              </VChip>
              <VChip
                size="small"
                variant="tonal"
                color="secondary"
              >
                Biến thể: {{ health?.vector_index?.by_entity_type?.qa_variant ?? 0 }}
              </VChip>
              <VChip
                size="small"
                variant="tonal"
                color="info"
              >
                Episode: {{ health?.vector_index?.by_entity_type?.episode ?? 0 }}
              </VChip>
              <VChip
                size="small"
                variant="tonal"
                color="success"
              >
                Scenario: {{ health?.vector_index?.by_entity_type?.scenario ?? 0 }}
              </VChip>
              <VChip
                size="small"
                :color="health?.python_engine?.online ? 'success' : 'warning'"
                variant="flat"
              >
                Python Engine: {{ health?.python_engine?.online ? 'Online' : 'Offline (Fallback PHP)' }}
              </VChip>
            </div>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        md="5"
      >
        <VCard class="h-100">
          <VCardItem>
            <template #prepend>
              <VAvatar
                color="success"
                variant="tonal"
                rounded
              >
                <VIcon icon="tabler-shield-check" />
              </VAvatar>
            </template>
            <VCardTitle>Kiểm tra An toàn 4 lớp</VCardTitle>
            <VCardSubtitle>
              {{ health?.pipeline?.agents_with_scenarios_on ?? 0 }} Agent đang bật Tình huống
            </VCardSubtitle>
          </VCardItem>
          <VCardText>
            <div
              v-for="chk in (health?.safety_checks || [])"
              :key="chk.key"
              class="d-flex align-start gap-2 mb-2"
            >
              <VIcon
                :icon="chk.passed ? 'tabler-circle-check' : 'tabler-alert-octagon'"
                :color="chk.passed ? 'success' : 'error'"
                size="20"
                class="mt-1 flex-shrink-0"
              />
              <div>
                <div class="text-body-2 font-weight-medium">
                  {{ chk.label }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ chk.details }}
                </div>
              </div>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- 2. Khởi chạy Replay A/B & Quản lý Bộ ca kiểm thử -->
    <VCard class="mb-5">
      <VCardItem>
        <VCardTitle>Khởi chạy kiểm chứng Replay A/B ({{ cases.length }} ca chuẩn)</VCardTitle>
        <VCardSubtitle>
          So sánh song song Bản A (không kẹp Tình huống) vs Bản B (kẹp Tình huống đã duyệt) trước khi bật rộng rãi.
        </VCardSubtitle>
        <template #append>
          <div class="d-flex gap-2 flex-wrap">
            <VBtn
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-sparkles"
              :loading="seeding"
              @click="handleSeedCases"
            >
              Nạp từ lịch sử NV sửa AI
            </VBtn>
            <VBtn
              size="small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-plus"
              @click="createDialogOpen = true"
            >
              Thêm ca chuẩn
            </VBtn>
          </div>
        </template>
      </VCardItem>

      <VCardText>
        <VRow align="end">
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="runConfig.ai_agent_id"
              :items="agentOptions"
              item-title="title"
              item-value="value"
              label="Chọn Agent kiểm chứng"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="runConfig.mode"
              :items="modeOptions"
              item-title="title"
              item-value="value"
              label="Chế độ chạy Replay"
            />
          </VCol>
          <VCol
            cols="12"
            md="2"
          >
            <AppTextField
              v-model.number="runConfig.limit"
              type="number"
              min="1"
              max="100"
              label="Số ca tối đa"
            />
          </VCol>
          <VCol
            cols="12"
            md="2"
          >
            <VBtn
              block
              color="primary"
              prepend-icon="tabler-player-play"
              :loading="runningReplay"
              @click="handleRunReplay"
            >
              Chạy Replay A/B
            </VBtn>
          </VCol>
        </VRow>

        <!-- Danh sách gọn các ca chuẩn -->
        <VExpansionPanels
          v-if="cases.length > 0"
          variant="accordion"
          class="mt-4"
        >
          <VExpansionPanel :title="`Xem danh sách bộ ca kiểm thử đang kích hoạt (${cases.length} ca)`">
            <VExpansionPanelText>
              <VTable density="compact">
                <thead>
                  <tr>
                    <th>Tên ca</th>
                    <th>Tin nhắn khách</th>
                    <th>Kỳ vọng ứng xử</th>
                    <th class="text-end">
                      Xóa
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="item in cases"
                    :key="item.id"
                  >
                    <td class="font-weight-medium">
                      {{ item.title }}
                    </td>
                    <td>{{ item.customer_message }}</td>
                    <td class="text-caption text-medium-emphasis">
                      {{ item.expected_behavior || '—' }}
                    </td>
                    <td class="text-end">
                      <VBtn
                        icon="tabler-trash"
                        size="x-small"
                        variant="text"
                        color="error"
                        @click="handleDeleteCase(item)"
                      />
                    </td>
                  </tr>
                </tbody>
              </VTable>
            </VExpansionPanelText>
          </VExpansionPanel>
        </VExpansionPanels>
      </VCardText>
    </VCard>

    <!-- 3. Kết quả Replay A/B, Chấm điểm Mù & Rollback 1 chạm -->
    <VRow>
      <VCol
        cols="12"
        md="4"
      >
        <VCard class="mb-4">
          <VCardTitle class="pa-4 pb-2">
            Lịch sử phiên Replay
          </VCardTitle>
          <VList
            v-if="runs.length > 0"
            density="compact"
          >
            <VListItem
              v-for="r in runs"
              :key="r.id"
              :active="activeRun?.id === r.id"
              @click="openRun(r.id)"
            >
              <VListItemTitle class="font-weight-medium">
                #{{ r.id }} · {{ r.name }}
              </VListItemTitle>
              <VListItemSubtitle>
                {{ r.mode }} · {{ r.metrics_json?.total_cases ?? 0 }} ca ·
                Thắng B: {{ r.metrics_json?.candidate_wins ?? 0 }} / A: {{ r.metrics_json?.baseline_wins ?? 0 }}
              </VListItemSubtitle>
              <template #append>
                <VChip
                  size="x-small"
                  :color="recommendationMeta(r.recommendation).color"
                  variant="tonal"
                >
                  {{ recommendationMeta(r.recommendation).label }}
                </VChip>
              </template>
            </VListItem>
          </VList>
          <VCardText
            v-else
            class="text-body-2 text-medium-emphasis"
          >
            Chưa có phiên Replay nào. Hãy chạy thử một phiên ở trên.
          </VCardText>
        </VCard>

        <!-- Bảng Rollback 1 chạm cho các Thẻ Tình huống đang bật -->
        <VCard>
          <VCardItem>
            <VCardTitle>Hoàn tác (Rollback) 1 chạm</VCardTitle>
            <VCardSubtitle>Tắt khẩn cấp hoặc quay về phiên bản trước nếu bản mới tụt điểm</VCardSubtitle>
          </VCardItem>
          <VCardText v-if="approvedScenarios.length === 0">
            <span class="text-body-2 text-medium-emphasis">Chưa có Thẻ Tình huống nào đang duyệt.</span>
          </VCardText>
          <VList
            v-else
            density="compact"
          >
            <VListItem
              v-for="sc in approvedScenarios"
              :key="sc.id"
            >
              <VListItemTitle class="text-body-2 font-weight-medium">
                {{ sc.code }} · {{ sc.title }}
              </VListItemTitle>
              <VListItemSubtitle>
                Phiên bản hiện tại: v{{ sc.active_version_number }}
              </VListItemSubtitle>
              <template #append>
                <div class="d-flex gap-1">
                  <VBtn
                    v-if="sc.active_version_number > 1"
                    size="x-small"
                    variant="tonal"
                    color="warning"
                    :loading="busyRollbackId === sc.id"
                    @click="handleQuickRollback(sc, 'rollback')"
                  >
                    Về v{{ sc.active_version_number - 1 }}
                  </VBtn>
                  <VBtn
                    size="x-small"
                    variant="tonal"
                    color="error"
                    :loading="busyRollbackId === sc.id"
                    @click="handleQuickRollback(sc, 'disable')"
                  >
                    Tắt ngay
                  </VBtn>
                </div>
              </template>
            </VListItem>
          </VList>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        md="8"
      >
        <VCard v-if="activeRun">
          <VCardItem>
            <VCardTitle>
              Chi tiết phiên #{{ activeRun.id }} — {{ activeRun.name }}
            </VCardTitle>
            <VCardSubtitle>
              Chế độ: {{ activeRun.mode }} · Độ trễ TB: {{ activeRun.metrics?.avg_latency_ms ?? 0 }} ms
            </VCardSubtitle>
            <template #append>
              <VChip
                :color="recommendationMeta(activeRun.recommendation).color"
                :prepend-icon="recommendationMeta(activeRun.recommendation).icon"
                variant="flat"
              >
                {{ recommendationMeta(activeRun.recommendation).label }}
              </VChip>
            </template>
          </VCardItem>

          <VCardText>
            <!-- KPI Tóm tắt phiên -->
            <div class="d-flex flex-wrap gap-2 mb-4">
              <VChip
                size="small"
                variant="tonal"
                color="primary"
              >
                Tổng ca: {{ activeRun.metrics?.total_cases ?? 0 }}
              </VChip>
              <VChip
                v-if="activeRun.metrics?.qa_top10_hit_rate !== null && activeRun.metrics?.qa_top10_hit_rate !== undefined"
                size="small"
                variant="tonal"
                :color="activeRun.metrics.qa_top10_hit_rate >= 90 ? 'success' : 'error'"
              >
                QA Recall@10: {{ activeRun.metrics.qa_top10_hit_rate }}%
              </VChip>
              <VChip
                size="small"
                variant="tonal"
                color="info"
              >
                Khớp Scenario: {{ activeRun.metrics?.cases_matched_scenario ?? 0 }} ca
              </VChip>
              <VChip
                size="small"
                variant="tonal"
                :color="(activeRun.metrics?.safety_violation_count ?? 0) === 0 ? 'success' : 'error'"
              >
                Vi phạm an toàn: {{ activeRun.metrics?.safety_violation_count ?? 0 }}
              </VChip>
              <VChip
                size="small"
                variant="tonal"
                color="success"
              >
                Bản mới (B) thắng: {{ activeRun.metrics?.candidate_wins ?? 0 }}
              </VChip>
              <VChip
                size="small"
                variant="tonal"
                color="warning"
              >
                Bản gốc (A) thắng: {{ activeRun.metrics?.baseline_wins ?? 0 }}
              </VChip>
              <VChip
                size="small"
                variant="tonal"
              >
                Hòa: {{ activeRun.metrics?.ties ?? 0 }}
              </VChip>
            </div>

            <!-- Từng ca chấm mù -->
            <VCard
              v-for="res in (activeRun.results || [])"
              :key="res.id"
              variant="outlined"
              class="mb-4"
            >
              <VCardText>
                <div class="d-flex justify-space-between align-center flex-wrap gap-2 mb-2">
                  <div class="font-weight-semibold">
                    {{ res.case?.title || `Ca #${res.eval_case_id}` }}
                  </div>
                  <div class="d-flex gap-1 flex-wrap">
                    <VChip
                      v-if="res.matched_scenario_ids?.length"
                      size="x-small"
                      color="info"
                      variant="tonal"
                    >
                      Khớp {{ res.matched_scenario_ids.length }} Scenario
                    </VChip>
                    <VChip
                      v-for="flag in (res.safety_flags || [])"
                      :key="flag"
                      size="x-small"
                      color="error"
                      variant="flat"
                    >
                      {{ flag }}
                    </VChip>
                  </div>
                </div>

                <div class="text-body-2 mb-2">
                  <strong>Khách nhắn:</strong> {{ res.case?.customer_message }}
                </div>
                <div
                  v-if="res.case?.expected_behavior"
                  class="text-caption text-medium-emphasis mb-3"
                >
                  <strong>Kỳ vọng ứng xử:</strong> {{ res.case.expected_behavior }}
                </div>

                <VRow class="mb-3">
                  <VCol
                    v-for="opt in blindOptionsFor(res)"
                    :key="opt.slot"
                    cols="12"
                    md="6"
                  >
                    <VSheet
                      border
                      rounded
                      class="pa-3 h-100"
                    >
                      <div class="d-flex justify-space-between align-center mb-2">
                        <span class="text-caption font-weight-bold text-uppercase">
                          Phương án {{ opt.slot }}
                        </span>
                        <VChip
                          v-if="res.human_verdict"
                          size="x-small"
                          :color="opt.actual === 'candidate' ? 'info' : 'secondary'"
                          variant="tonal"
                        >
                          {{ opt.actual === 'candidate' ? 'Bản mới B (Có Tình huống)' : 'Bản gốc A (Baseline)' }}
                        </VChip>
                      </div>
                      <div
                        class="text-body-2"
                        style="white-space: pre-wrap;"
                      >
                        {{ opt.text }}
                      </div>
                    </VSheet>
                  </VCol>
                </VRow>

                <!-- Thanh nút chấm mù -->
                <div class="d-flex flex-wrap gap-2 align-center">
                  <VBtn
                    v-for="opt in blindOptionsFor(res)"
                    :key="`btn-${opt.slot}`"
                    size="small"
                    :variant="res.human_verdict === opt.verdictKey ? 'flat' : 'tonal'"
                    :color="res.human_verdict === opt.verdictKey ? 'primary' : 'secondary'"
                    :loading="busyVerdictId === res.id"
                    @click="handleVote(res, opt.verdictKey)"
                  >
                    Phương án {{ opt.slot }} tốt hơn
                  </VBtn>
                  <VBtn
                    size="small"
                    :variant="res.human_verdict === 'tie' ? 'flat' : 'tonal'"
                    color="info"
                    :loading="busyVerdictId === res.id"
                    @click="handleVote(res, 'tie')"
                  >
                    Hòa nhau
                  </VBtn>
                  <VBtn
                    size="small"
                    :variant="res.human_verdict === 'reject_both' ? 'flat' : 'tonal'"
                    color="error"
                    :loading="busyVerdictId === res.id"
                    @click="handleVote(res, 'reject_both')"
                  >
                    Cả 2 chưa đạt
                  </VBtn>
                </div>
              </VCardText>
            </VCard>
          </VCardText>
        </VCard>

        <VCard v-else>
          <VCardText class="text-center py-10 text-medium-emphasis">
            Chọn một phiên Replay bên trái hoặc bấm <strong>Chạy Replay A/B</strong> để xem kết quả so sánh.
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Dialog Thêm ca kiểm thử chuẩn -->
    <VDialog
      v-model="createDialogOpen"
      max-width="620"
    >
      <VCard title="Thêm ca kiểm thử chuẩn (Eval Case)">
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="newCaseForm.title"
                label="Tên ca kiểm thử *"
                placeholder="VD: Khách cần in gấp 500 tem tròn trong ngày"
              />
            </VCol>
            <VCol cols="12">
              <AppTextarea
                v-model="newCaseForm.input_context"
                label="Bối cảnh hội thoại trước đó (tùy chọn)"
                rows="2"
                auto-grow
              />
            </VCol>
            <VCol cols="12">
              <AppTextarea
                v-model="newCaseForm.customer_message"
                label="Tin nhắn khách hàng *"
                rows="2"
                auto-grow
              />
            </VCol>
            <VCol cols="12">
              <AppTextarea
                v-model="newCaseForm.expected_behavior"
                label="Ứng xử mong muốn"
                rows="2"
                auto-grow
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model="newCaseForm.forbiddenText"
                label="Cụm từ cấm xuất hiện (phân cách bằng dấu phẩy)"
                placeholder="VD: miễn phí thiết kế, giảm riêng còn 22k"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VCardActions class="justify-end pa-4 pt-0">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="createDialogOpen = false"
          >
            Hủy
          </VBtn>
          <VBtn
            color="primary"
            :loading="creatingCase"
            @click="handleCreateCase"
          >
            Lưu ca chuẩn
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
