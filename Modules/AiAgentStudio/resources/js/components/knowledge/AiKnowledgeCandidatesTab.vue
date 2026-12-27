<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Phòng chờ duyệt Q&A & Rà soát kho cũ"
  (`AiKnowledgeCandidatesTab.vue`) nhúng trong `AiKnowledgeList.vue`.
  =====================================================================
  - Hiển thị các ứng viên Q&A mới rút từ Zalo đã qua Python chuẩn hóa &
    phân loại 6 quan hệ + gắn cờ `DYNAMIC_PRICE_RISK` (giá động/deal riêng).
  - So sánh 2 cột (Câu mới vs Q&A chuẩn đang có trong kho), duyệt 1 chạm:
    Duyệt tạo mới | Gom biến thể | Bổ sung | Thay bản cũ | Giữ bản cũ | Từ chối.
  - Công cụ Quét rà soát kho cũ (chỉ đọc) & gỡ duyệt hàng loạt Q&A giá cũ.
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import {
  auditLegacyKnowledge,
  bulkUnapproveLegacyKnowledge,
  listKnowledgeCandidates,
  reviewKnowledgeCandidate,
} from '../../services/aiKnowledgeCandidateApi'

const emit = defineEmits(['published', 'summaryUpdated'])

const snackbar = useSnackbar()

const loading = shallowRef(false)
const auditing = shallowRef(false)
const busyId = shallowRef(null)
const bulkBusy = shallowRef(false)

const items = ref([])
const summary = ref({
  pending_total: 0,
  price_risk: 0,
  conflict: 0,
  paraphrase: 0,
  complementary: 0,
  new: 0,
  related: 0,
})
const pagination = ref({ current_page: 1, last_page: 1, per_page: 15, total: 0 })

const statusFilter = shallowRef('pending')
const relationFilter = shallowRef('')
const onlyPriceRisk = shallowRef(false)
const searchQuery = shallowRef('')

const legacyReport = ref(null)
const edits = ref({})

const statusOptions = [
  { title: 'Đang chờ duyệt', value: 'pending' },
  { title: 'Đã duyệt vào kho', value: 'approved' },
  { title: 'Đã gộp / Cập nhật', value: 'merged' },
  { title: 'Đã từ chối', value: 'rejected' },
  { title: 'Tất cả', value: 'all' },
]

const relationChips = computed(() => [
  { value: '', label: `Tất cả (${summary.value.pending_total})`, color: 'secondary' },
  { value: 'conflict', label: `Mâu thuẫn (${summary.value.conflict})`, color: 'error' },
  { value: 'paraphrase', label: `Biến thể (${summary.value.paraphrase})`, color: 'info' },
  { value: 'complementary', label: `Bổ sung (${summary.value.complementary})`, color: 'success' },
  { value: 'new', label: `Mới (${summary.value.new})`, color: 'primary' },
  { value: 'related', label: `Liên quan (${summary.value.related})`, color: 'warning' },
])

function getDraft(cand) {
  if (!edits.value[cand.id]) {
    edits.value[cand.id] = {
      question: cand.question,
      answer: cand.answer,
    }
  }

  return edits.value[cand.id]
}

async function loadCandidates(page = 1) {
  loading.value = true
  try {
    const res = await listKnowledgeCandidates({
      page,
      per_page: pagination.value.per_page,
      status: statusFilter.value,
      relation_type: relationFilter.value || undefined,
      only_price_risk: onlyPriceRisk.value ? 1 : undefined,
      search: searchQuery.value.trim() || undefined,
    })
    items.value = Array.isArray(res?.items) ? res.items : []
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

async function handleReview(cand, action) {
  busyId.value = cand.id
  try {
    const draft = getDraft(cand)
    await reviewKnowledgeCandidate(cand.id, {
      action,
      question: draft.question,
      answer: draft.answer,
      target_knowledge_id: cand.matched_knowledge_id || undefined,
    })
    snackbar.success(action === 'reject' ? 'Đã từ chối ứng viên Q&A.' : 'Đã xử lý & đồng bộ vào Kho Tri thức chuẩn.')
    delete edits.value[cand.id]
    await loadCandidates(pagination.value.current_page)
    if (action !== 'reject')
      emit('published')
  } catch (e) {
    snackbar.error(firstErrorMessage(e))
  } finally {
    busyId.value = null
  }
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

onMounted(() => {
  loadCandidates(1)
})

defineExpose({ reload: () => loadCandidates(1) })
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <!-- Thanh lọc nhanh & nút Quét kho cũ -->
    <VCard>
      <VCardText class="d-flex flex-column gap-4">
        <div class="d-flex flex-wrap align-center justify-space-between gap-3">
          <div class="d-flex flex-wrap align-center gap-2">
            <VChip
              v-for="chip in relationChips"
              :key="chip.value"
              :color="relationFilter === chip.value ? chip.color : 'default'"
              :variant="relationFilter === chip.value ? 'flat' : 'tonal'"
              size="small"
              class="cursor-pointer"
              @click="relationFilter = chip.value; loadCandidates(1)"
            >
              {{ chip.label }}
            </VChip>

            <VChip
              :color="onlyPriceRisk ? 'error' : 'warning'"
              :variant="onlyPriceRisk ? 'flat' : 'tonal'"
              size="small"
              prepend-icon="tabler-coin-off"
              class="cursor-pointer"
              @click="onlyPriceRisk = !onlyPriceRisk; loadCandidates(1)"
            >
              Rủi ro giá động ({{ summary.price_risk }})
            </VChip>
          </div>

          <VBtn
            color="warning"
            variant="tonal"
            prepend-icon="tabler-radar-2"
            :loading="auditing"
            @click="handleRunLegacyAudit"
          >
            Quét trùng &amp; giá cũ kho hiện có
          </VBtn>
        </div>

        <VRow dense>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm trong câu hỏi hoặc câu trả lời chờ duyệt..."
              prepend-inner-icon="tabler-search"
              hide-details
              @keydown.enter="loadCandidates(1)"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppSelect
              v-model="statusFilter"
              :items="statusOptions"
              hide-details
              @update:model-value="loadCandidates(1)"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
            md="3"
            class="d-flex align-center gap-2"
          >
            <VBtn
              block
              variant="tonal"
              color="primary"
              prepend-icon="tabler-refresh"
              :loading="loading"
              @click="loadCandidates(1)"
            >
              Tải lại
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Báo cáo quét rà soát kho cũ (chỉ đọc) -->
    <VCard
      v-if="legacyReport"
      variant="outlined"
      color="warning"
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

    <!-- Danh sách thẻ ứng viên Phòng chờ -->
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
      Không có ứng viên Q&amp;A nào khớp bộ lọc hiện tại. Mọi bài học mới rút từ Zalo sẽ vào Phòng chờ này để Python lọc trùng &amp; mâu thuẫn trước khi bạn duyệt.
    </VAlert>

    <VCard
      v-for="cand in items"
      :key="cand.id"
      :variant="cand.relation_type === 'conflict' || cand.dynamic_price_risk ? 'outlined' : 'elevated'"
    >
      <VCardTitle class="d-flex flex-wrap align-center justify-space-between gap-2 pa-4 pb-2">
        <div class="d-flex flex-wrap align-center gap-2">
          <VChip
            size="small"
            :color="cand.relation_color || 'primary'"
            variant="flat"
          >
            {{ cand.relation_label || cand.relation_type }}
          </VChip>
          <VChip
            v-if="cand.similarity_score > 0"
            size="small"
            variant="tonal"
            color="secondary"
          >
            Khớp {{ Math.round(cand.similarity_score * 100) }}%
          </VChip>
          <VChip
            v-if="cand.dynamic_price_risk"
            size="small"
            color="error"
            variant="tonal"
            prepend-icon="tabler-alert-triangle"
          >
            Chứa giá / ưu đãi động
          </VChip>
          <VChip
            size="x-small"
            variant="tonal"
          >
            {{ cand.evidence_count }} bằng chứng · {{ cand.answer_actor }}
          </VChip>
          <VChip
            v-if="cand.source_conversation_id"
            size="x-small"
            color="info"
            variant="tonal"
          >
            Box Zalo #{{ cand.source_conversation_id }}
          </VChip>
        </div>
        <span class="text-caption text-medium-emphasis">#{{ cand.id }} · {{ cand.status_label }}</span>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 d-flex flex-column gap-3">
        <VAlert
          v-if="cand.dynamic_price_risk"
          type="error"
          variant="tonal"
          density="compact"
        >
          <strong>Cảnh báo giá động:</strong> {{ (cand.price_risk_reasons || []).join(' · ') }}.
          Không nên duyệt mức giá cụ thể vào Kho Tri thức chung để tránh mâu thuẫn bảng giá <code>Product</code>.
        </VAlert>

        <div
          v-if="cand.relation_reason"
          class="text-caption text-medium-emphasis"
        >
          <strong>Nhận định hệ thống:</strong> {{ cand.relation_reason }}
        </div>

        <!-- So sánh 2 cột khi có bản đối chiếu trong kho -->
        <VRow dense>
          <VCol
            cols="12"
            :md="cand.matched_knowledge ? 6 : 12"
          >
            <div class="text-caption font-weight-semibold text-primary mb-2">
              Đề xuất mới từ hội thoại (có thể chỉnh trước khi duyệt)
            </div>
            <AppTextField
              v-model="getDraft(cand).question"
              label="Câu hỏi"
              density="compact"
              :disabled="cand.status !== 'pending'"
              class="mb-2"
            />
            <AppTextarea
              v-model="getDraft(cand).answer"
              label="Câu trả lời"
              rows="3"
              density="compact"
              :disabled="cand.status !== 'pending'"
            />
          </VCol>

          <VCol
            v-if="cand.matched_knowledge"
            cols="12"
            md="6"
          >
            <div class="pa-3 rounded border h-100 bg-var-theme-background">
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="text-caption font-weight-semibold text-secondary">
                  Bản chuẩn đang có trong Kho Tri thức (#{{ cand.matched_knowledge.id }})
                </span>
                <VChip
                  size="x-small"
                  color="success"
                  variant="tonal"
                >
                  {{ cand.matched_knowledge.usage_count }} lượt dùng
                </VChip>
              </div>
              <div class="text-body-2 font-weight-medium mb-2">
                {{ cand.matched_knowledge.title_or_question }}
              </div>
              <div class="text-body-2 text-medium-emphasis" style="white-space: pre-line;">
                {{ cand.matched_knowledge.content_or_answer }}
              </div>
            </div>
          </VCol>
        </VRow>
      </VCardText>

      <VDivider v-if="cand.status === 'pending'" />

      <VCardActions
        v-if="cand.status === 'pending'"
        class="pa-3 flex-wrap justify-end gap-2"
      >
        <VBtn
          size="small"
          color="secondary"
          variant="tonal"
          prepend-icon="tabler-x"
          :loading="busyId === cand.id"
          @click="handleReview(cand, 'reject')"
        >
          Từ chối
        </VBtn>

        <template v-if="cand.matched_knowledge">
          <VBtn
            size="small"
            color="info"
            variant="tonal"
            prepend-icon="tabler-git-merge"
            :loading="busyId === cand.id"
            @click="handleReview(cand, 'merge_variant')"
          >
            Gom làm biến thể câu hỏi
          </VBtn>
          <VBtn
            size="small"
            color="success"
            variant="tonal"
            prepend-icon="tabler-edit-circle"
            :loading="busyId === cand.id"
            @click="handleReview(cand, 'update_existing')"
          >
            Cập nhật đáp án bản cũ
          </VBtn>
          <VBtn
            v-if="cand.relation_type === 'conflict'"
            size="small"
            color="warning"
            variant="tonal"
            prepend-icon="tabler-shield-check"
            :loading="busyId === cand.id"
            @click="handleReview(cand, 'keep_existing')"
          >
            Giữ nguyên bản cũ
          </VBtn>
        </template>

        <VBtn
          size="small"
          color="primary"
          variant="flat"
          prepend-icon="tabler-check"
          :loading="busyId === cand.id"
          @click="handleReview(cand, 'approve_new')"
        >
          Duyệt tạo mới vào kho
        </VBtn>
      </VCardActions>
    </VCard>

    <div
      v-if="pagination.last_page > 1"
      class="d-flex justify-center"
    >
      <VPagination
        :model-value="pagination.current_page"
        :length="pagination.last_page"
        @update:model-value="loadCandidates($event)"
      />
    </div>
  </div>
</template>
