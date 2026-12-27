<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Phòng chờ duyệt Q&A & Rà soát kho cũ"
  (`AiKnowledgeCandidatesTab.vue`) nhúng trong `AiKnowledgeList.vue`.
  =====================================================================
  - Trình bày đồng bộ dạng bảng `VDataTableServer` giống Tab Kho Tri thức
    chuẩn (4 thẻ KPI tổng quan + thanh bộ lọc + bảng dữ liệu phân trang).
  - Hỗ trợ duyệt nhanh / từ chối 1 chạm ngay trên dòng, hoặc mở dialog
    `AiKnowledgeCandidateReviewDialog` để đối chiếu 2 cột & chỉnh nội dung.
  - Công cụ Quét rà soát kho cũ (chỉ đọc) & gỡ duyệt hàng loạt Q&A giá cũ.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { getKnowledgeDomainMeta } from '../../data/aiKnowledgeStaticData'
import {
  auditLegacyKnowledge,
  bulkUnapproveLegacyKnowledge,
  listKnowledgeCandidates,
  reviewKnowledgeCandidate,
} from '../../services/aiKnowledgeCandidateApi'
import { useAiKnowledgeStore } from '../../stores/aiKnowledge'
import AiKnowledgeCandidateReviewDialog from '../dialogs/AiKnowledgeCandidateReviewDialog.vue'

const emit = defineEmits(['published', 'summaryUpdated'])

const store = useAiKnowledgeStore()
const snackbar = useSnackbar()

const loading = shallowRef(false)
const auditing = shallowRef(false)
const busyId = shallowRef(null)
const bulkBusy = shallowRef(false)

const items = ref([])
const totalItems = shallowRef(0)
const summary = ref({
  pending_total: 0,
  price_risk: 0,
  conflict: 0,
  paraphrase: 0,
  complementary: 0,
  new: 0,
  related: 0,
})

const searchQuery = shallowRef('')
const domainFilter = shallowRef('')
const relationFilter = shallowRef('')
const statusFilter = shallowRef('pending')
const onlyPriceRisk = shallowRef(false)

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
})

const reviewDialogOpen = shallowRef(false)
const activeCandidate = ref(null)
const legacyReport = ref(null)

let searchTimer = null

const headers = [
  { title: 'Câu hỏi & Câu trả lời đề xuất', key: 'question', sortable: false },
  { title: 'Nhóm Domain', key: 'knowledge_domain', sortable: false, width: '185px' },
  { title: 'Phân loại & Khớp', key: 'relation_type', sortable: false, width: '175px' },
  { title: 'Nguồn', key: 'source_conversation_id', sortable: false, width: '150px' },
  { title: 'Trạng thái', key: 'status', sortable: false, width: '135px' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end', width: '140px' },
]

const statusOptions = [
  { label: 'Đang chờ duyệt', value: 'pending' },
  { label: 'Đã duyệt vào kho', value: 'approved' },
  { label: 'Đã gộp / Cập nhật', value: 'merged' },
  { label: 'Đã từ chối', value: 'rejected' },
  { label: 'Tất cả trạng thái', value: 'all' },
]

const relationOptions = computed(() => [
  { label: `Tất cả quan hệ (${summary.value.pending_total})`, value: '' },
  { label: `Mâu thuẫn (${summary.value.conflict})`, value: 'conflict' },
  { label: `Biến thể (${summary.value.paraphrase})`, value: 'paraphrase' },
  { label: `Bổ sung (${summary.value.complementary})`, value: 'complementary' },
  { label: `Mới (${summary.value.new})`, value: 'new' },
  { label: `Liên quan (${summary.value.related})`, value: 'related' },
])

const domainFilterOptions = computed(() => [
  { value: '', label: 'Tất cả nhóm Domain' },
  ...store.domains,
])

const hasFilters = computed(() =>
  Boolean(
    searchQuery.value.trim()
    || domainFilter.value
    || relationFilter.value
    || statusFilter.value !== 'pending'
    || onlyPriceRisk.value,
  ),
)

function statusMeta(status) {
  switch (status) {
    case 'approved':
      return { color: 'success', icon: 'tabler-circle-check', label: 'Đã duyệt' }
    case 'merged':
      return { color: 'info', icon: 'tabler-git-merge', label: 'Đã gộp' }
    case 'rejected':
      return { color: 'secondary', icon: 'tabler-circle-x', label: 'Từ chối' }
    default:
      return { color: 'warning', icon: 'tabler-clock', label: 'Chờ duyệt' }
  }
}

function canQuickApprove(cand) {
  return cand?.status === 'pending'
    && !cand.dynamic_price_risk
    && cand.relation_type !== 'conflict'
    && !cand.matched_knowledge
}

async function loadCandidates(optionsOverride = null) {
  if (optionsOverride) {
    tableOptions.value = {
      ...tableOptions.value,
      page: optionsOverride.page ?? tableOptions.value.page,
      itemsPerPage: optionsOverride.itemsPerPage ?? tableOptions.value.itemsPerPage,
    }
  }

  loading.value = true
  try {
    /* eslint-disable camelcase -- query params backend AiKnowledgeCandidateController */
    const res = await listKnowledgeCandidates({
      page: tableOptions.value.page,
      per_page: tableOptions.value.itemsPerPage,
      status: statusFilter.value,
      knowledge_domain: domainFilter.value || undefined,
      relation_type: relationFilter.value || undefined,
      only_price_risk: onlyPriceRisk.value ? 1 : undefined,
      search: searchQuery.value.trim() || undefined,
    })
    /* eslint-enable camelcase */

    items.value = Array.isArray(res?.items) ? res.items : []
    totalItems.value = Number(res?.pagination?.total ?? items.value.length)
    if (res?.summary) {
      summary.value = res.summary
      emit('summaryUpdated', res.summary)
    }
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    loading.value = false
  }
}

function reloadFromFirstPage() {
  tableOptions.value.page = 1
  loadCandidates()
}

function resetFilters() {
  const dirty = hasFilters.value
  searchQuery.value = ''
  domainFilter.value = ''
  relationFilter.value = ''
  statusFilter.value = 'pending'
  onlyPriceRisk.value = false
  if (!dirty)
    reloadFromFirstPage()
}

function togglePriceRiskCard() {
  onlyPriceRisk.value = !onlyPriceRisk.value
  if (onlyPriceRisk.value)
    statusFilter.value = 'pending'
}

function toggleConflictCard() {
  relationFilter.value = relationFilter.value === 'conflict' ? '' : 'conflict'
  if (relationFilter.value === 'conflict')
    statusFilter.value = 'pending'
}

function openReviewDialog(cand) {
  activeCandidate.value = cand
  reviewDialogOpen.value = true
}

async function submitReview({ candidate, action, question, answer }) {
  busyId.value = candidate.id
  try {
    /* eslint-disable camelcase -- payload backend ReviewKnowledgeCandidateRequest */
    await reviewKnowledgeCandidate(candidate.id, {
      action,
      question: question ?? candidate.question,
      answer: answer ?? candidate.answer,
      target_knowledge_id: candidate.matched_knowledge_id || undefined,
    })
    /* eslint-enable camelcase */

    snackbar.success(action === 'reject' ? 'Đã từ chối ứng viên Q&A.' : 'Đã xử lý & đồng bộ vào Kho Tri thức chuẩn.')
    if (activeCandidate.value?.id === candidate.id)
      reviewDialogOpen.value = false
    await loadCandidates()
    if (action !== 'reject')
      emit('published')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
}

function handleQuickApprove(cand) {
  if (!canQuickApprove(cand)) {
    openReviewDialog(cand)
    return
  }

  submitReview({
    candidate: cand,
    action: 'approve_new',
    question: cand.question,
    answer: cand.answer,
  })
}

function handleQuickReject(cand) {
  submitReview({
    candidate: cand,
    action: 'reject',
    question: cand.question,
    answer: cand.answer,
  })
}

async function handleRunLegacyAudit() {
  auditing.value = true
  try {
    legacyReport.value = await auditLegacyKnowledge()
    snackbar.success(`Đã quét ${legacyReport.value?.total_scanned ?? 0} mục trong kho Q&A hiện có.`)
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    auditing.value = false
  }
}

async function handleBulkUnapprovePriceRisks() {
  const riskItems = legacyReport.value?.price_risk_items ?? []
  const approvedIds = riskItems
    .filter(r => r.item?.is_approved)
    .map(r => r.item.id)
  if (!approvedIds.length) {
    snackbar.info('Không còn mục giá động nào đang ở trạng thái Đã duyệt.')
    return
  }

  // eslint-disable-next-line no-alert
  if (!window.confirm(`Gỡ duyệt ${approvedIds.length} mục Q&A cũ có chứa giá/ưu đãi động để AI luôn tra giá trực tiếp từ bảng Product?`))
    return

  bulkBusy.value = true
  try {
    const res = await bulkUnapproveLegacyKnowledge(approvedIds)
    snackbar.success(`Đã gỡ duyệt ${res?.unapproved_count ?? approvedIds.length} mục Q&A giá cũ.`)
    await handleRunLegacyAudit()
    emit('published')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    bulkBusy.value = false
  }
}

async function handleUnapproveSingleLegacy(id) {
  bulkBusy.value = true
  try {
    await bulkUnapproveLegacyKnowledge([id])
    snackbar.success(`Đã gỡ duyệt mục #${id}.`)
    await handleRunLegacyAudit()
    emit('published')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    bulkBusy.value = false
  }
}

watch(searchQuery, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(reloadFromFirstPage, 300)
})

watch([domainFilter, relationFilter, statusFilter, onlyPriceRisk], reloadFromFirstPage)

onMounted(() => {
  if (!store.domains.length)
    store.fetchOptions()
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
})

defineExpose({ reload: reloadFromFirstPage })
</script>

<template>
  <div>
    <!-- 4 thẻ KPI tổng quan đồng bộ với Tab Kho Tri thức chuẩn -->
    <VRow class="mb-5">
      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard
          class="cursor-pointer"
          @click="resetFilters"
        >
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Đang chờ duyệt
              </div>
              <div class="text-h4 font-weight-semibold text-warning mt-1">
                {{ summary.pending_total ?? 0 }}
              </div>
            </div>
            <VAvatar
              color="warning"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-inbox" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard
          class="cursor-pointer"
          :variant="onlyPriceRisk ? 'outlined' : 'elevated'"
          :color="onlyPriceRisk ? 'error' : undefined"
          @click="togglePriceRiskCard"
        >
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Rủi ro giá động
              </div>
              <div class="text-h4 font-weight-semibold text-error mt-1">
                {{ summary.price_risk ?? 0 }}
              </div>
            </div>
            <VAvatar
              color="error"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-coin-off" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard
          class="cursor-pointer"
          :variant="relationFilter === 'conflict' ? 'outlined' : 'elevated'"
          :color="relationFilter === 'conflict' ? 'error' : undefined"
          @click="toggleConflictCard"
        >
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Mâu thuẫn (Conflict)
              </div>
              <div class="text-h4 font-weight-semibold text-error mt-1">
                {{ summary.conflict ?? 0 }}
              </div>
            </div>
            <VAvatar
              color="error"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-alert-triangle" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">
                Mới / Liên quan / Bổ sung
              </div>
              <div class="text-h6 font-weight-semibold mt-1">
                {{ summary.new ?? 0 }} / {{ summary.related ?? 0 }} / {{ (summary.complementary ?? 0) + (summary.paraphrase ?? 0) }}
              </div>
            </div>
            <VAvatar
              color="info"
              variant="tonal"
              rounded
              size="44"
            >
              <VIcon icon="tabler-sparkles" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Báo cáo quét rà soát kho cũ (chỉ hiện khi người dùng bấm Quét) -->
    <VCard
      v-if="legacyReport"
      variant="outlined"
      color="warning"
      class="mb-5"
    >
      <VCardTitle class="d-flex flex-wrap align-center justify-space-between gap-2 pa-4 pb-2">
        <div class="d-flex align-center gap-2">
          <VIcon
            icon="tabler-shield-search"
            color="warning"
          />
          <span class="text-subtitle-1 font-weight-semibold">
            Báo cáo rà soát Kho Tri thức hiện có ({{ legacyReport.total_scanned }} mục)
          </span>
        </div>
        <div class="d-flex align-center gap-2">
          <VBtn
            v-if="legacyReport.price_risk_items?.some(r => r.item?.is_approved)"
            size="small"
            color="error"
            variant="tonal"
            prepend-icon="tabler-ban"
            :loading="bulkBusy"
            @click="handleBulkUnapprovePriceRisks"
          >
            Gỡ duyệt tất cả mục giá động
          </VBtn>
          <VBtn
            icon="tabler-x"
            size="x-small"
            variant="text"
            @click="legacyReport = null"
          />
        </div>
      </VCardTitle>
      <VDivider />
      <VCardText class="d-flex flex-column gap-4">
        <div>
          <div class="text-subtitle-2 font-weight-semibold text-error mb-2">
            1. Mục chứa giá cụ thể / ưu đãi riêng ({{ legacyReport.price_risk_items?.length ?? 0 }})
          </div>
          <div
            v-if="!legacyReport.price_risk_items?.length"
            class="text-body-2 text-medium-emphasis"
          >
            Không phát hiện Q&amp;A cũ nào chứa mức giá động.
          </div>
          <VTable
            v-else
            density="compact"
            class="border rounded"
          >
            <thead>
              <tr>
                <th>ID</th>
                <th>Câu hỏi &amp; Trả lời</th>
                <th>Lý do cảnh báo</th>
                <th class="text-end">
                  Thao tác
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in legacyReport.price_risk_items"
                :key="row.item.id"
              >
                <td class="text-caption">
                  #{{ row.item.id }}
                </td>
                <td class="py-2">
                  <div class="font-weight-medium text-body-2">
                    {{ row.item.title_or_question }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ row.item.content_or_answer }}
                  </div>
                </td>
                <td>
                  <VChip
                    v-for="(reason, idx) in row.reasons"
                    :key="idx"
                    size="x-small"
                    color="error"
                    variant="tonal"
                    class="me-1 mb-1"
                  >
                    {{ reason }}
                  </VChip>
                </td>
                <td class="text-end">
                  <VBtn
                    v-if="row.item.is_approved"
                    size="x-small"
                    color="error"
                    variant="tonal"
                    :loading="bulkBusy"
                    @click="handleUnapproveSingleLegacy(row.item.id)"
                  >
                    Gỡ duyệt
                  </VBtn>
                  <VChip
                    v-else
                    size="x-small"
                    color="secondary"
                    variant="tonal"
                  >
                    Đã ẩn
                  </VChip>
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>

        <div>
          <div class="text-subtitle-2 font-weight-semibold text-warning mb-2">
            2. Cặp Q&amp;A trùng / gần giống trong kho cũ ({{ legacyReport.duplicate_pairs?.length ?? 0 }})
          </div>
          <div
            v-if="!legacyReport.duplicate_pairs?.length"
            class="text-body-2 text-medium-emphasis"
          >
            Không phát hiện cặp Q&amp;A trùng lặp trong kho hiện có.
          </div>
          <VTable
            v-else
            density="compact"
            class="border rounded"
          >
            <thead>
              <tr>
                <th>Mục A</th>
                <th>Mục B</th>
                <th>Độ giống</th>
                <th class="text-end">
                  Gỡ bớt
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(pair, idx) in legacyReport.duplicate_pairs"
                :key="idx"
              >
                <td class="py-2">
                  <div class="text-body-2 font-weight-medium">
                    #{{ pair.left.id }} · {{ pair.left.title_or_question }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ pair.left.content_or_answer }}
                  </div>
                </td>
                <td class="py-2">
                  <div class="text-body-2 font-weight-medium">
                    #{{ pair.right.id }} · {{ pair.right.title_or_question }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ pair.right.content_or_answer }}
                  </div>
                </td>
                <td>
                  <VChip
                    size="x-small"
                    :color="pair.exact_normalized_match ? 'error' : 'warning'"
                    variant="tonal"
                  >
                    {{ Math.round(pair.similarity * 100) }}%
                  </VChip>
                </td>
                <td class="text-end">
                  <VBtn
                    v-if="pair.right.is_approved"
                    size="x-small"
                    color="warning"
                    variant="tonal"
                    :loading="bulkBusy"
                    @click="handleUnapproveSingleLegacy(pair.right.id)"
                  >
                    Gỡ #{{ pair.right.id }}
                  </VBtn>
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>
      </VCardText>
    </VCard>

    <!-- Bộ lọc + Bảng VDataTableServer giống Tab Kho Tri thức chuẩn -->
    <VCard>
      <VCardText>
        <VRow align="center">
          <VCol
            cols="12"
            md="3"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm câu hỏi, câu trả lời..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="domainFilter"
              :items="domainFilterOptions"
              item-title="label"
              item-value="value"
              placeholder="Nhóm Domain"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="relationFilter"
              :items="relationOptions"
              item-title="label"
              item-value="value"
              placeholder="Phân loại"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="statusFilter"
              :items="statusOptions"
              item-title="label"
              item-value="value"
              placeholder="Trạng thái"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
            class="d-flex align-center justify-end gap-2 flex-wrap"
          >
            <VChip
              :color="onlyPriceRisk ? 'error' : 'warning'"
              :variant="onlyPriceRisk ? 'flat' : 'tonal'"
              size="small"
              prepend-icon="tabler-coin-off"
              class="cursor-pointer"
              @click="onlyPriceRisk = !onlyPriceRisk"
            >
              Giá động ({{ summary.price_risk }})
            </VChip>

            <VBtn
              size="small"
              color="warning"
              variant="tonal"
              prepend-icon="tabler-radar-2"
              :loading="auditing"
              @click="handleRunLegacyAudit"
            >
              Quét kho cũ
            </VBtn>

            <VBtn
              v-if="hasFilters"
              variant="text"
              color="secondary"
              size="small"
              @click="resetFilters"
            >
              Đặt lại
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VDataTableServer
        v-model:items-per-page="tableOptions.itemsPerPage"
        v-model:page="tableOptions.page"
        :headers="headers"
        :items="items"
        :items-length="totalItems"
        :loading="loading"
        item-value="id"
        @update:options="loadCandidates"
      >
        <template #item.question="{ item }">
          <div
            class="py-2 cursor-pointer"
            @click="openReviewDialog(item)"
          >
            <div class="d-flex align-center gap-2 mb-1">
              <span class="text-caption text-medium-emphasis font-weight-medium">#{{ item.id }}</span>
              <span class="text-body-1 font-weight-medium text-high-emphasis">
                {{ item.question }}
              </span>
            </div>

            <div
              v-if="item.condition_text"
              class="text-caption text-warning mb-1"
            >
              Điều kiện: {{ item.condition_text }}
            </div>

            <div class="text-body-2 text-medium-emphasis candidate-preview-clamp">
              {{ item.answer }}
            </div>

            <div
              v-if="item.dynamic_price_risk || item.tags?.length"
              class="d-flex flex-wrap align-center gap-1 mt-1"
            >
              <VChip
                v-if="item.dynamic_price_risk"
                size="x-small"
                color="error"
                variant="tonal"
                prepend-icon="tabler-alert-triangle"
              >
                {{ item.price_risk_reasons?.[0] || 'Chứa giá / ưu đãi động' }}
              </VChip>

              <VChip
                v-for="tag in (item.tags || []).slice(0, 3)"
                :key="tag"
                size="x-small"
                variant="tonal"
                color="secondary"
              >
                {{ tag }}
              </VChip>
            </div>
          </div>
        </template>

        <template #item.knowledge_domain="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="getKnowledgeDomainMeta(item.knowledge_domain).color"
            :prepend-icon="getKnowledgeDomainMeta(item.knowledge_domain).icon"
          >
            {{ getKnowledgeDomainMeta(item.knowledge_domain).label }}
          </VChip>
        </template>

        <template #item.relation_type="{ item }">
          <div class="d-flex flex-column align-start gap-1 py-1">
            <VChip
              size="small"
              variant="tonal"
              :color="item.relation_color || 'primary'"
            >
              {{ item.relation_label || item.relation_type }}
            </VChip>
            <span
              v-if="item.similarity_score > 0 || item.matched_knowledge_id"
              class="text-caption text-medium-emphasis"
            >
              <template v-if="item.similarity_score > 0">
                Khớp {{ Math.round(item.similarity_score * 100) }}%
              </template>
              <template v-if="item.matched_knowledge_id">
                · Kho #{{ item.matched_knowledge_id }}
              </template>
            </span>
          </div>
        </template>

        <template #item.source_conversation_id="{ item }">
          <div class="d-flex flex-column align-start gap-1">
            <VChip
              v-if="item.source_conversation_id"
              size="x-small"
              variant="outlined"
              color="info"
            >
              Box #{{ item.source_conversation_id }}
            </VChip>
            <span class="text-caption text-medium-emphasis">
              {{ item.evidence_count }} bằng chứng · {{ item.answer_actor }}
            </span>
          </div>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            rounded="pill"
            variant="tonal"
            :color="statusMeta(item.status).color"
            :prepend-icon="statusMeta(item.status).icon"
          >
            {{ item.status_label || statusMeta(item.status).label }}
          </VChip>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              aria-label="Xem chi tiết & đối chiếu"
              @click="openReviewDialog(item)"
            >
              <VIcon :icon="item.status === 'pending' ? 'tabler-edit' : 'tabler-eye'" />
              <VTooltip activator="parent">
                {{ item.status === 'pending' ? 'Đối chiếu & Duyệt chi tiết' : 'Xem chi tiết' }}
              </VTooltip>
            </IconBtn>

            <IconBtn
              v-if="item.status === 'pending'"
              size="small"
              color="success"
              :disabled="busyId === item.id"
              aria-label="Duyệt ứng viên"
              @click="handleQuickApprove(item)"
            >
              <VIcon icon="tabler-check" />
              <VTooltip activator="parent">
                {{ canQuickApprove(item) ? 'Duyệt tạo mới nhanh' : 'Mở đối chiếu trước khi duyệt' }}
              </VTooltip>
            </IconBtn>

            <IconBtn
              v-if="item.status === 'pending'"
              size="small"
              color="error"
              :disabled="busyId === item.id"
              aria-label="Từ chối ứng viên"
              @click="handleQuickReject(item)"
            >
              <VIcon icon="tabler-x" />
              <VTooltip activator="parent">
                Từ chối
              </VTooltip>
            </IconBtn>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có ứng viên Q&amp;A nào khớp bộ lọc hiện tại.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <AiKnowledgeCandidateReviewDialog
      v-model="reviewDialogOpen"
      :candidate="activeCandidate"
      :busy="Boolean(activeCandidate && busyId === activeCandidate.id)"
      @review="submitReview"
    />
  </div>
</template>

<style scoped>
.candidate-preview-clamp {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}
</style>
