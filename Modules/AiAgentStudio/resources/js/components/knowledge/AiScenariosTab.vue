<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Kinh nghiệm Tình huống (Scenarios)" (Pha 2)
  nhúng cạnh Tab Tri thức & Phòng chờ Q&A trong `AiKnowledgeList.vue`.
  =====================================================================
  - Chạy khám phá cụm HDBSCAN thủ công hoặc xem kết quả chạy đêm `03:45`.
  - Quản trị Thẻ Tình huống tách biệt hoàn toàn với Q&A: xem dấu hiệu,
    điều kiện loại trừ, nên làm / cần tránh, gắn riêng theo Agent, xem
    các đoạn chat Zalo bằng chứng và Khôi phục phiên bản cũ (Rollback).
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import {
  approveScenario,
  createScenario,
  deleteScenario,
  disableScenario,
  discoverScenarios,
  listScenarios,
  rollbackScenario,
  updateScenario,
} from '../../services/aiScenarioApi'

const emit = defineEmits(['summaryUpdated'])

const snackbar = useSnackbar()

const loading = shallowRef(false)
const discovering = shallowRef(false)
const busyId = shallowRef(null)
const createDialogOpen = shallowRef(false)
const creating = shallowRef(false)

const items = ref([])
const agents = ref([])
const latestRun = ref(null)
const summary = ref({
  draft: 0,
  approved: 0,
  disabled: 0,
  unassigned_episodes: 0,
  total_episodes: 0,
})
const pagination = ref({ current_page: 1, last_page: 1, per_page: 15, total: 0 })

const statusFilter = shallowRef('all')
const searchQuery = shallowRef('')
const drafts = ref({})
const expandedEvidence = ref({})

const newForm = ref({
  title: '',
  trigger_summary: '',
  signalsText: '',
  exclusionsText: '',
  do_guidelines: '',
  dont_guidelines: '',
  agent_ids: [],
})

const statusChips = computed(() => [
  { value: 'all', label: `Tất cả (${summary.value.draft + summary.value.approved + summary.value.disabled})`, color: 'secondary' },
  { value: 'draft', label: `Nháp chờ duyệt (${summary.value.draft})`, color: 'warning' },
  { value: 'approved', label: `Đang áp dụng (${summary.value.approved})`, color: 'success' },
  { value: 'disabled', label: `Tạm tắt (${summary.value.disabled})`, color: 'default' },
])

function splitCsv(text) {
  return String(text || '')
    .split(/[\r\n,]+/)
    .map(s => s.trim())
    .filter(Boolean)
}

function getDraft(sc) {
  if (!drafts.value[sc.id]) {
    drafts.value[sc.id] = {
      title: sc.title,
      trigger_summary: sc.trigger_summary,
      signalsText: (sc.signals || []).join(', '),
      exclusionsText: (sc.exclusions || []).join('\n'),
      do_guidelines: sc.do_guidelines,
      dont_guidelines: sc.dont_guidelines || '',
      agent_ids: Array.isArray(sc.agent_ids) ? [...sc.agent_ids] : [],
      change_note: '',
    }
  }

  return drafts.value[sc.id]
}

async function loadScenarios(page = 1) {
  loading.value = true
  try {
    const res = await listScenarios({
      page,
      per_page: pagination.value.per_page,
      status: statusFilter.value,
      search: searchQuery.value.trim() || undefined,
    })
    items.value = Array.isArray(res?.items) ? res.items : []
    agents.value = Array.isArray(res?.agents) ? res.agents : []
    latestRun.value = res?.latest_run ?? null
    if (res?.summary) {
      summary.value = res.summary
      emit('summaryUpdated', res.summary)
    }
    if (res?.pagination)
      pagination.value = res.pagination
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    loading.value = false
  }
}

async function handleDiscover() {
  discovering.value = true
  try {
    const res = await discoverScenarios({ min_cluster_size: 3, min_distinct_boxes: 3 })
    const created = Array.isArray(res?.scenarios) ? res.scenarios.length : 0
    snackbar.success(created > 0
      ? `HDBSCAN đã đề xuất ${created} Thẻ Tình huống nháp mới.`
      : 'Đã hoàn tất phân cụm HDBSCAN (chưa có cụm mới đạt ngưỡng).')
    await loadScenarios(1)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    discovering.value = false
  }
}

async function handleSaveScenario(sc) {
  busyId.value = sc.id
  try {
    const d = getDraft(sc)
    await updateScenario(sc.id, {
      title: d.title,
      trigger_summary: d.trigger_summary,
      signals: splitCsv(d.signalsText),
      exclusions: splitCsv(d.exclusionsText),
      do_guidelines: d.do_guidelines,
      dont_guidelines: d.dont_guidelines || null,
      agent_ids: d.agent_ids,
      change_note: d.change_note || 'Chỉnh sửa trên giao diện quản trị',
    })
    delete drafts.value[sc.id]
    snackbar.success(`Đã lưu phiên bản mới cho "${d.title}".`)
    await loadScenarios(pagination.value.current_page)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleApprove(sc) {
  busyId.value = sc.id
  try {
    const d = getDraft(sc)
    await updateScenario(sc.id, {
      title: d.title,
      trigger_summary: d.trigger_summary,
      signals: splitCsv(d.signalsText),
      exclusions: splitCsv(d.exclusionsText),
      do_guidelines: d.do_guidelines,
      dont_guidelines: d.dont_guidelines || null,
      agent_ids: d.agent_ids,
      change_note: 'Cập nhật trước khi duyệt',
    })
    await approveScenario(sc.id, d.agent_ids)
    delete drafts.value[sc.id]
    snackbar.success(`Đã duyệt Tình huống "${sc.code}".`)
    await loadScenarios(pagination.value.current_page)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleDisable(sc) {
  busyId.value = sc.id
  try {
    await disableScenario(sc.id)
    snackbar.success(`Đã tạm tắt Tình huống "${sc.code}".`)
    await loadScenarios(pagination.value.current_page)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleRollback(sc, verNum) {
  // eslint-disable-next-line no-alert
  if (!window.confirm(`Khôi phục Tình huống "${sc.code}" về phiên bản v${verNum}?`))
    return

  busyId.value = sc.id
  try {
    await rollbackScenario(sc.id, verNum)
    delete drafts.value[sc.id]
    snackbar.success(`Đã khôi phục về v${verNum}.`)
    await loadScenarios(pagination.value.current_page)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleDelete(sc) {
  // eslint-disable-next-line no-alert
  if (!window.confirm(`Xóa vĩnh viễn Thẻ Tình huống "${sc.title}"?`))
    return

  busyId.value = sc.id
  try {
    await deleteScenario(sc.id)
    snackbar.success('Đã xóa Thẻ Tình huống.')
    await loadScenarios(pagination.value.current_page)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

async function handleCreateManual() {
  creating.value = true
  try {
    await createScenario({
      title: newForm.value.title,
      trigger_summary: newForm.value.trigger_summary,
      signals: splitCsv(newForm.value.signalsText),
      exclusions: splitCsv(newForm.value.exclusionsText),
      do_guidelines: newForm.value.do_guidelines,
      dont_guidelines: newForm.value.dont_guidelines || null,
      agent_ids: newForm.value.agent_ids,
      status: 'draft',
    })
    createDialogOpen.value = false
    newForm.value = { title: '', trigger_summary: '', signalsText: '', exclusionsText: '', do_guidelines: '', dont_guidelines: '', agent_ids: [] }
    snackbar.success('Đã tạo Thẻ Tình huống nháp.')
    await loadScenarios(1)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    creating.value = false
  }
}

onMounted(() => {
  loadScenarios(1)
})

defineExpose({ reload: () => loadScenarios(1) })
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <!-- Thanh tổng quan & Khám phá cụm HDBSCAN -->
    <VCard>
      <VCardText class="d-flex flex-column gap-4">
        <div class="d-flex flex-wrap align-center justify-space-between gap-3">
          <div class="d-flex flex-wrap align-center gap-2">
            <VChip
              v-for="chip in statusChips"
              :key="chip.value"
              :color="statusFilter === chip.value ? chip.color : 'default'"
              :variant="statusFilter === chip.value ? 'flat' : 'tonal'"
              size="small"
              class="cursor-pointer"
              @click="statusFilter = chip.value; loadScenarios(1)"
            >
              {{ chip.label }}
            </VChip>
            <VChip
              size="small"
              color="info"
              variant="tonal"
              prepend-icon="tabler-messages"
            >
              {{ summary.unassigned_episodes }} mảnh tình huống chờ phân cụm (tổng {{ summary.total_episodes }})
            </VChip>
          </div>

          <div class="d-flex flex-wrap align-center gap-2">
            <VBtn
              color="secondary"
              variant="tonal"
              size="small"
              prepend-icon="tabler-plus"
              @click="createDialogOpen = true"
            >
              Tạo tay
            </VBtn>
            <VBtn
              color="primary"
              variant="flat"
              size="small"
              prepend-icon="tabler-sparkles"
              :loading="discovering"
              @click="handleDiscover"
            >
              Khám phá Tình huống (HDBSCAN)
            </VBtn>
          </div>
        </div>

        <VAlert
          v-if="latestRun"
          type="info"
          variant="tonal"
          density="compact"
        >
          Lần chạy HDBSCAN gần nhất (#{{ latestRun.id }} · <code>{{ latestRun.algorithm }}</code>):
          quét <strong>{{ latestRun.episodes_count }}</strong> episode →
          <strong>{{ latestRun.clusters_found }}</strong> cụm,
          <strong>{{ latestRun.draft_scenarios_created }}</strong> thẻ nháp mới,
          <strong>{{ latestRun.noise_count }}</strong> điểm nhiễu.
          Lịch tự động chạy mỗi đêm lúc <strong>03:45</strong>.
        </VAlert>

        <VRow dense>
          <VCol
            cols="12"
            md="9"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm theo tên tình huống, bối cảnh nhận diện hoặc hướng dẫn..."
              prepend-inner-icon="tabler-search"
              hide-details
              @keydown.enter="loadScenarios(1)"
            />
          </VCol>
          <VCol
            cols="12"
            md="3"
          >
            <VBtn
              block
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-refresh"
              :loading="loading"
              @click="loadScenarios(1)"
            >
              Tải lại
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VProgressLinear
      v-if="loading"
      indeterminate
      color="primary"
    />

    <VAlert
      v-if="!loading && !items.length"
      type="info"
      variant="tonal"
    >
      Chưa có Thẻ Tình huống nào. Hệ thống tự tách mảnh tình huống (Episode) khi học chat Zalo và chạy phân cụm HDBSCAN ban đêm (hoặc bấm nút <strong>Khám phá Tình huống</strong> ở trên).
    </VAlert>

    <!-- Danh sách Thẻ Tình huống -->
    <VCard
      v-for="sc in items"
      :key="sc.id"
      :variant="sc.dynamic_price_risk ? 'outlined' : 'elevated'"
    >
      <VCardTitle class="d-flex flex-wrap align-center justify-space-between gap-2 pa-4 pb-2">
        <div class="d-flex flex-wrap align-center gap-2">
          <VChip
            size="small"
            :color="sc.status_color"
            variant="flat"
          >
            {{ sc.status_label }}
          </VChip>
          <code class="text-caption text-primary">{{ sc.code }}</code>
          <VChip
            size="x-small"
            variant="tonal"
          >
            v{{ sc.active_version_number }}
          </VChip>
          <VChip
            v-if="sc.distinct_box_count > 0"
            size="x-small"
            color="info"
            variant="tonal"
          >
            {{ sc.distinct_box_count }} box Zalo độc lập
          </VChip>
          <VChip
            v-if="sc.dynamic_price_risk"
            size="x-small"
            color="error"
            variant="tonal"
            prepend-icon="tabler-alert-triangle"
          >
            Cảnh báo có giá/ưu đãi động
          </VChip>
        </div>

        <div class="d-flex align-center gap-1">
          <VMenu v-if="sc.versions?.length > 1">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                size="x-small"
                variant="tonal"
                color="secondary"
                prepend-icon="tabler-history"
              >
                Lịch sử ({{ sc.versions.length }})
              </VBtn>
            </template>
            <VList density="compact">
              <VListItem
                v-for="ver in sc.versions"
                :key="ver.id"
                :disabled="ver.version_number === sc.active_version_number"
                @click="handleRollback(sc, ver.version_number)"
              >
                <VListItemTitle class="text-body-2">
                  Khôi phục v{{ ver.version_number }}
                </VListItemTitle>
                <VListItemSubtitle class="text-caption">
                  {{ ver.change_note || 'Bản lưu cũ' }}
                </VListItemSubtitle>
              </VListItem>
            </VList>
          </VMenu>

          <VBtn
            icon="tabler-trash"
            size="x-small"
            variant="text"
            color="error"
            :loading="busyId === sc.id"
            @click="handleDelete(sc)"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 d-flex flex-column gap-3">
        <VAlert
          v-if="sc.dynamic_price_risk"
          type="error"
          variant="tonal"
          density="compact"
        >
          Thẻ Tình huống chỉ nên mô tả <strong>cách ứng xử</strong>, hãy xóa con số giá tiền/ưu đãi cụ thể trước khi duyệt để tránh mâu thuẫn với bảng <code>Product</code>.
        </VAlert>

        <VRow dense>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="getDraft(sc).title"
              label="Tên tình huống"
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <VSelect
              v-model="getDraft(sc).agent_ids"
              :items="agents"
              item-title="name"
              item-value="id"
              label="Áp dụng cho Agent (để trống = mọi Agent đã bật Tình huống)"
              multiple
              chips
              closable-chips
              density="compact"
              variant="outlined"
              hide-details
            />
          </VCol>
          <VCol cols="12">
            <AppTextarea
              v-model="getDraft(sc).trigger_summary"
              label="Bối cảnh nhận diện (Khi nào áp dụng)"
              rows="2"
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="getDraft(sc).signalsText"
              label="Tín hiệu (phân tách bằng dấu phẩy)"
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextarea
              v-model="getDraft(sc).exclusionsText"
              label="Điều kiện loại trừ (mỗi dòng 1 ngoại lệ)"
              rows="2"
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextarea
              v-model="getDraft(sc).do_guidelines"
              label="Nên làm (Hướng dẫn ứng xử mềm)"
              rows="3"
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextarea
              v-model="getDraft(sc).dont_guidelines"
              label="Cần tránh"
              rows="3"
              density="compact"
            />
          </VCol>
        </VRow>

        <!-- Bằng chứng các box Zalo gốc -->
        <div v-if="sc.episodes?.length">
          <VBtn
            size="x-small"
            variant="text"
            color="info"
            :prepend-icon="expandedEvidence[sc.id] ? 'tabler-chevron-up' : 'tabler-chevron-down'"
            @click="expandedEvidence[sc.id] = !expandedEvidence[sc.id]"
          >
            Xem bằng chứng ({{ sc.episodes.length }} đoạn chat Zalo mẫu)
          </VBtn>
          <div
            v-if="expandedEvidence[sc.id]"
            class="d-flex flex-column gap-2 mt-2"
          >
            <div
              v-for="ep in sc.episodes"
              :key="ep.id"
              class="pa-2 rounded border text-caption"
            >
              <div class="d-flex align-center gap-2 mb-1">
                <strong>Box #{{ ep.conversation_id || 'N/A' }}</strong>
                <VChip
                  size="x-small"
                  variant="tonal"
                >
                  {{ ep.outcome }}
                </VChip>
                <VChip
                  v-if="ep.was_staff_corrected"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                >
                  Nhân viên sửa AI
                </VChip>
              </div>
              <div><strong>Bối cảnh:</strong> {{ ep.context_before }}</div>
              <div v-if="ep.observed_action">
                <strong>Xử lý:</strong> {{ ep.observed_action }}
              </div>
            </div>
          </div>
        </div>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-3 justify-end flex-wrap gap-2">
        <VBtn
          size="small"
          color="secondary"
          variant="tonal"
          prepend-icon="tabler-device-floppy"
          :loading="busyId === sc.id"
          @click="handleSaveScenario(sc)"
        >
          Lưu phiên bản mới
        </VBtn>
        <VBtn
          v-if="sc.status === 'approved'"
          size="small"
          color="warning"
          variant="tonal"
          prepend-icon="tabler-player-pause"
          :loading="busyId === sc.id"
          @click="handleDisable(sc)"
        >
          Tạm tắt
        </VBtn>
        <VBtn
          v-else
          size="small"
          color="success"
          variant="flat"
          prepend-icon="tabler-check"
          :loading="busyId === sc.id"
          @click="handleApprove(sc)"
        >
          Duyệt &amp; Áp dụng
        </VBtn>
      </VCardActions>
    </VCard>

    <!-- Dialog tạo tay Thẻ Tình huống -->
    <VDialog
      v-model="createDialogOpen"
      max-width="700"
    >
      <VCard title="Tạo Thẻ Kinh nghiệm Tình huống">
        <VCardText class="d-flex flex-column gap-3">
          <AppTextField
            v-model="newForm.title"
            label="Tên tình huống *"
            placeholder="VD: Khách mới bán, muốn thử ít tem, chưa có logo"
          />
          <AppTextarea
            v-model="newForm.trigger_summary"
            label="Bối cảnh nhận diện *"
            rows="2"
          />
          <AppTextField
            v-model="newForm.signalsText"
            label="Tín hiệu nhận diện (cách nhau bằng dấu phẩy)"
            placeholder="khach_moi, chua_co_logo, hoi_thu_it"
          />
          <AppTextarea
            v-model="newForm.exclusionsText"
            label="Điều kiện loại trừ (mỗi dòng 1 trường hợp)"
            rows="2"
          />
          <AppTextarea
            v-model="newForm.do_guidelines"
            label="Nên làm *"
            rows="3"
          />
          <AppTextarea
            v-model="newForm.dont_guidelines"
            label="Cần tránh"
            rows="2"
          />
        </VCardText>
        <VCardActions class="pa-4 justify-end gap-2">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="createDialogOpen = false"
          >
            Hủy
          </VBtn>
          <VBtn
            color="primary"
            :loading="creating"
            @click="handleCreateManual"
          >
            Tạo thẻ nháp
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
