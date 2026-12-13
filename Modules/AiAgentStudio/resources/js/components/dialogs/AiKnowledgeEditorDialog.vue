<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Thêm / Chỉnh sửa mục tri thức trong Kho Tri thức
  chung `AiAgentStudio` (`AiKnowledgeEditorDialog.vue`).
  =====================================================================

  Dùng `AppDialogLayout` 3 vùng và kết nối trực tiếp `useAiKnowledgeStore`:
  - Tự đổi nhãn các trường theo `knowledge_type` (`qa`, `guideline`, `rule`).
  - Hỗ trợ gắn đa tags, chọn nhóm Domain (kèm mô tả phạm vi), bật/tắt
  trạng thái duyệt và tùy chọn ẩn danh PII tự động trước khi lưu.
  =====================================================================
-->
<script setup>
import { computed, ref, useId, watch } from 'vue'
import { getKnowledgeDomainMeta, getKnowledgeTypeMeta } from '../../data/aiKnowledgeStaticData'
import { useAiKnowledgeStore } from '../../stores/aiKnowledge'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  editingItem: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const store = useAiKnowledgeStore()
const formId = useId()
const errorMessage = ref('')

const blankForm = () => ({
  knowledgeDomain: 'chung_toan_shop',
  knowledgeType: 'qa',
  sourceType: 'manual',
  category: '',
  titleOrQuestion: '',
  conditionText: '',
  originalAnswer: '',
  contentOrAnswer: '',
  tags: [],
  isApproved: true,
  anonymize: true,
})

const form = ref(blankForm())

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const isEdit = computed(() => Boolean(props.editingItem?.id))
const activeTypeMeta = computed(() => getKnowledgeTypeMeta(form.value.knowledgeType))
const activeDomainMeta = computed(() => getKnowledgeDomainMeta(form.value.knowledgeDomain))

/**
 * CHỨC NĂNG: Nạp dữ liệu mục tri thức khi mở dialog (create/edit).
 */
function hydrateForm() {
  errorMessage.value = ''

  const item = props.editingItem

  if (item?.id) {
    form.value = {
      knowledgeDomain: item.knowledge_domain || 'chung_toan_shop',
      knowledgeType: item.knowledge_type || 'qa',
      sourceType: item.source_type || 'manual',
      category: item.category || '',
      titleOrQuestion: item.title_or_question || '',
      conditionText: item.condition_text || '',
      contentOrAnswer: item.content_or_answer || '',
      tags: Array.isArray(item.tags_json) ? [...item.tags_json] : [],
      originalAnswer: item.original_answer || '',
      isApproved: Boolean(item.is_approved),
      anonymize: item.anonymize !== undefined ? Boolean(item.anonymize) : false,
    }

    return
  }

  if (item) {
    form.value = {
      knowledgeDomain: item.knowledge_domain || 'chung_toan_shop',
      knowledgeType: item.knowledge_type || 'qa',
      sourceType: item.source_type || 'studio_lab',
      category: item.category || '',
      titleOrQuestion: item.title_or_question || '',
      conditionText: item.condition_text || '',
      originalAnswer: item.original_answer || '',
      contentOrAnswer: item.content_or_answer || '',
      tags: Array.isArray(item.tags_json) ? [...item.tags_json] : [],
      isApproved: item.is_approved !== undefined ? Boolean(item.is_approved) : true,
      anonymize: item.anonymize !== undefined ? Boolean(item.anonymize) : true,
    }

    return
  }

  form.value = blankForm()
}

watch(
  () => props.modelValue,
  open => {
    if (open)
      hydrateForm()
  },
  { immediate: true },
)

function requestClose() {
  if (!store.saving)
    isOpen.value = false
}

function resetAfterLeave() {
  errorMessage.value = ''
  form.value = blankForm()
}

/**
 * CHỨC NĂNG: Gửi API tạo mới hoặc cập nhật mục tri thức qua Pinia Store.
 */
async function saveKnowledge() {
  const f = form.value
  if (!f.titleOrQuestion.trim() || !f.contentOrAnswer.trim()) {
    errorMessage.value = 'Vui lòng nhập đầy đủ tiêu đề/câu hỏi và nội dung tri thức.'

    return
  }

  errorMessage.value = ''

  /* eslint-disable camelcase -- payload backend AiAgentKnowledgeController */
  const payload = {
    knowledge_domain: f.knowledgeDomain,
    knowledge_type: f.knowledgeType,
    source_type: f.sourceType,
    category: f.category.trim() || null,
    title_or_question: f.titleOrQuestion.trim(),
    condition_text: f.conditionText.trim() || null,
    original_answer: f.originalAnswer?.trim() || null,
    content_or_answer: f.contentOrAnswer.trim(),
    tags_json: f.tags.map(t => String(t).trim()).filter(Boolean),
    is_approved: Boolean(f.isApproved),
    anonymize: Boolean(f.anonymize),
  }
  /* eslint-enable camelcase */

  try {
    const saved = isEdit.value
      ? await store.updateItem(props.editingItem.id, payload)
      : await store.createItem(payload)

    isOpen.value = false
    emit('saved', saved)
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    errorMessage.value = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Không thể lưu mục tri thức')
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="720"
    scrollable
    :persistent="store.saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="isEdit ? `Chỉnh sửa tri thức #${editingItem?.id}` : 'Thêm tri thức mới vào Studio'"
      :subtitle="isEdit
        ? 'Cập nhật nội dung, nhóm quyền đọc (Domain), tags hoặc trạng thái duyệt.'
        : 'Tri thức sau khi duyệt sẽ được tự động chia sẻ cho mọi Agent thuộc Domain tương ứng.'"
      :close-disabled="store.saving"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          class="mb-4"
          closable
          @click:close="errorMessage = ''"
        >
          {{ errorMessage }}
        </VAlert>

        <VForm
          :id="formId"
          @submit.prevent="saveKnowledge"
        >
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.knowledgeDomain"
                :items="store.domains"
                item-title="label"
                item-value="value"
                label="Nhóm tri thức (Domain)"
                :hint="activeDomainMeta.description"
                persistent-hint
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.knowledgeType"
                :items="store.types"
                item-title="label"
                item-value="value"
                label="Loại tri thức"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="form.titleOrQuestion"
                :label="activeTypeMeta.titleLabel"
                placeholder="Nhập tiêu đề ngắn gọn hoặc câu hỏi khách thường hỏi..."
                required
              />
            </VCol>

            <VCol
              v-if="form.knowledgeType === 'rule' || form.conditionText"
              cols="12"
            >
              <AppTextField
                v-model="form.conditionText"
                label="Điều kiện áp dụng"
                :placeholder="activeTypeMeta.conditionPlaceholder"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.contentOrAnswer"
                :label="activeTypeMeta.contentLabel"
                placeholder="Nhập câu trả lời chuẩn, quy chuẩn kỹ thuật hoặc nguyên tắc AI phải tuân theo..."
                rows="4"
                auto-grow
                required
              />
            </VCol>

            <VCol
              cols="12"
              md="5"
            >
              <AppTextField
                v-model="form.category"
                label="Chủ đề / Phân mục"
                placeholder="vd: Báo giá, File in, Chính sách..."
              />
            </VCol>

            <VCol
              cols="12"
              md="7"
            >
              <AppCombobox
                v-model="form.tags"
                label="Từ khóa tìm kiếm (Tags)"
                placeholder="Nhập từ khóa rồi nhấn Enter"
                multiple
                chips
                closable-chips
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VSwitch
                v-model="form.isApproved"
                label="Duyệt áp dụng cho AI ngay"
                color="primary"
                inset
                hide-details
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VSwitch
                v-model="form.anonymize"
                label="Tự động ẩn danh PII (SĐT, email, tên khách)"
                color="info"
                inset
                hide-details
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="store.saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            :loading="store.saving"
          >
            {{ isEdit ? 'Lưu cập nhật' : 'Lưu vào Kho Tri thức' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
