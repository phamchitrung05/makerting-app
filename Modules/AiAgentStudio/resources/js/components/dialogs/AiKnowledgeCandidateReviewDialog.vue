<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết, đối chiếu 2 cột & duyệt ứng viên
  Q&A Phòng chờ (`AiKnowledgeCandidateReviewDialog.vue`).
  =====================================================================

  Dùng `AppDialogLayout` đồng bộ với `AiKnowledgeEditorDialog.vue`:
  - Hiển thị phân loại quan hệ, độ khớp embedding, cảnh báo giá động và
    nhận định hệ thống.
  - Cho phép sửa câu hỏi/câu trả lời trước khi duyệt, đồng thời đối chiếu
    trực tiếp với Q&A chuẩn đang có trong Kho Tri thức (nếu trùng/liên quan).
  - Hỗ trợ đầy đủ các thao tác xử lý: Duyệt tạo mới, Gom biến thể,
    Cập nhật bản cũ, Giữ nguyên bản cũ và Từ chối.
  =====================================================================
-->
<script setup>
import { computed, shallowRef, watch } from 'vue'
import { getKnowledgeDomainMeta } from '../../data/aiKnowledgeStaticData'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  candidate: {
    type: Object,
    default: null,
  },
  busy: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'review'])

const draftQuestion = shallowRef('')
const draftAnswer = shallowRef('')

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const isPending = computed(() => props.candidate?.status === 'pending')
const hasMatched = computed(() => Boolean(props.candidate?.matched_knowledge))
const domainMeta = computed(() => getKnowledgeDomainMeta(props.candidate?.knowledge_domain))

watch(
  () => [props.modelValue, props.candidate?.id],
  ([open]) => {
    if (open && props.candidate) {
      draftQuestion.value = props.candidate.question || ''
      draftAnswer.value = props.candidate.answer || ''
    }
  },
  { immediate: true },
)

function requestClose() {
  if (!props.busy)
    isOpen.value = false
}

function submitAction(action) {
  if (!props.candidate || props.busy)
    return

  emit('review', {
    candidate: props.candidate,
    action,
    question: draftQuestion.value,
    answer: draftAnswer.value,
  })
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    :max-width="hasMatched ? 960 : 720"
    scrollable
    :persistent="busy"
  >
    <AppDialogLayout
      v-if="candidate"
      :title="`Chi tiết ứng viên Q&A #${candidate.id}`"
      :subtitle="isPending
        ? 'Kiểm tra, chỉnh sửa nội dung và đối chiếu với Kho Tri thức chuẩn trước khi duyệt.'
        : `Trạng thái hiện tại: ${candidate.status_label || candidate.status}`"
      :close-disabled="busy"
      @close="requestClose"
    >
      <VCardText class="d-flex flex-column gap-4">
        <!-- Dải chip ngữ cảnh -->
        <div class="d-flex flex-wrap align-center gap-2">
          <VChip
            size="small"
            :color="candidate.relation_color || 'primary'"
            variant="flat"
          >
            {{ candidate.relation_label || candidate.relation_type }}
          </VChip>

          <VChip
            v-if="candidate.similarity_score > 0"
            size="small"
            variant="tonal"
            color="secondary"
          >
            Khớp {{ Math.round(candidate.similarity_score * 100) }}%
          </VChip>

          <VChip
            size="small"
            variant="tonal"
            :color="domainMeta.color"
            :prepend-icon="domainMeta.icon"
          >
            {{ domainMeta.label }}
          </VChip>

          <VChip
            v-if="candidate.dynamic_price_risk"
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
            {{ candidate.evidence_count }} bằng chứng · {{ candidate.answer_actor }}
          </VChip>

          <VChip
            v-if="candidate.source_conversation_id"
            size="x-small"
            color="info"
            variant="tonal"
          >
            Box Zalo #{{ candidate.source_conversation_id }}
          </VChip>
        </div>

        <!-- Cảnh báo rủi ro giá động -->
        <VAlert
          v-if="candidate.dynamic_price_risk"
          type="error"
          variant="tonal"
          density="compact"
        >
          <strong>Cảnh báo giá động:</strong> {{ (candidate.price_risk_reasons || []).join(' · ') }}.
          Không nên duyệt mức giá cụ thể vào Kho Tri thức chung để tránh mâu thuẫn bảng giá <code>Product</code>.
        </VAlert>

        <!-- Nhận định phân loại của hệ thống -->
        <div
          v-if="candidate.relation_reason"
          class="text-body-2 text-medium-emphasis"
        >
          <strong>Nhận định hệ thống:</strong> {{ candidate.relation_reason }}
        </div>

        <!-- So sánh 2 cột -->
        <VRow dense>
          <VCol
            cols="12"
            :md="hasMatched ? 6 : 12"
          >
            <div class="text-caption font-weight-semibold text-primary mb-2">
              Đề xuất mới từ hội thoại {{ isPending ? '(có thể chỉnh trước khi duyệt)' : '' }}
            </div>

            <AppTextField
              v-model="draftQuestion"
              label="Câu hỏi"
              density="compact"
              :disabled="!isPending || busy"
              class="mb-3"
            />

            <AppTextarea
              v-model="draftAnswer"
              label="Câu trả lời"
              rows="5"
              density="compact"
              :disabled="!isPending || busy"
            />
          </VCol>

          <VCol
            v-if="hasMatched"
            cols="12"
            md="6"
          >
            <div class="pa-4 rounded border h-100 matched-knowledge-box">
              <div class="d-flex align-center justify-space-between gap-2 mb-3">
                <span class="text-caption font-weight-semibold text-secondary">
                  Bản chuẩn trong Kho Tri thức (#{{ candidate.matched_knowledge.id }})
                </span>
                <VChip
                  size="x-small"
                  color="success"
                  variant="tonal"
                >
                  {{ candidate.matched_knowledge.usage_count }} lượt dùng
                </VChip>
              </div>

              <div class="text-body-1 font-weight-medium text-high-emphasis mb-2">
                {{ candidate.matched_knowledge.title_or_question }}
              </div>

              <div class="text-body-2 text-medium-emphasis matched-answer-text">
                {{ candidate.matched_knowledge.content_or_answer }}
              </div>
            </div>
          </VCol>
        </VRow>
      </VCardText>

      <template #footer>
        <VCardActions class="flex-wrap justify-end gap-2">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="busy"
            @click="requestClose"
          >
            Đóng
          </VBtn>

          <template v-if="isPending">
            <VBtn
              color="error"
              variant="tonal"
              prepend-icon="tabler-x"
              :loading="busy"
              @click="submitAction('reject')"
            >
              Từ chối
            </VBtn>

            <template v-if="hasMatched">
              <VBtn
                color="info"
                variant="tonal"
                prepend-icon="tabler-git-merge"
                :loading="busy"
                @click="submitAction('merge_variant')"
              >
                Gom biến thể
              </VBtn>

              <VBtn
                color="success"
                variant="tonal"
                prepend-icon="tabler-edit-circle"
                :loading="busy"
                @click="submitAction('update_existing')"
              >
                Cập nhật bản cũ
              </VBtn>

              <VBtn
                v-if="candidate.relation_type === 'conflict'"
                color="warning"
                variant="tonal"
                prepend-icon="tabler-shield-check"
                :loading="busy"
                @click="submitAction('keep_existing')"
              >
                Giữ nguyên bản cũ
              </VBtn>
            </template>

            <VBtn
              color="primary"
              variant="flat"
              prepend-icon="tabler-check"
              :loading="busy"
              @click="submitAction('approve_new')"
            >
              Duyệt tạo mới vào kho
            </VBtn>
          </template>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.matched-knowledge-box {
  background-color: rgba(var(--v-theme-surface-variant), 0.08);
}

.matched-answer-text {
  white-space: pre-line;
}
</style>
