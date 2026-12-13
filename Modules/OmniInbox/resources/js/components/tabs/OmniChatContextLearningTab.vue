<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "AI Học" đặt cạnh tab "Media" trong cột ngữ cảnh
  `OmniChatContextSidebar.vue`.
  =====================================================================

  Hiển thị các mẫu Q&A mà AI đã lọc từ đúng hội thoại đang mở (`inbox_qa_examples`),
  cho phép:
  - Bấm "Lọc bài học ngay" đẩy Job vào hàng đợi AI Tự Học (TaskCenter).
  - Thêm mẫu thủ công, sửa nhanh câu hỏi/trả lời/chủ đề/tags.
  - Duyệt / Bỏ duyệt 1 chạm hoặc xóa bỏ mẫu không cần thiết.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - filteredItems / filterChips: lọc theo Trạng thái (`all` | `pending` | `approved`).
  - startEdit() / cancelEdit() / submitEdit(): chỉnh sửa inline từng thẻ Q&A.
  - submitManualCreate(): lưu mẫu thủ công từ form gọn trên đầu tab.
  - updateScroll() / resetTransientForms(): expose cho `OmniChatContextSidebar`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `items`, `counts`, `loading`, `distilling`, `busyId`.
  - OUTPUT: emit `distill`, `refresh`, `createExample`, `updateExample`, `approveExample`, `unapproveExample`, `deleteExample`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, reactive, ref, shallowRef } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'

const props = defineProps({
  items: {
    type: Array,
    default: () => [],
  },
  counts: {
    type: Object,
    default: () => ({ all: 0, pending: 0, approved: 0 }),
  },
  loading: {
    type: Boolean,
    default: false,
  },
  distilling: {
    type: Boolean,
    default: false,
  },
  busyId: {
    type: Number,
    default: null,
  },
})

const emit = defineEmits([
  'distill',
  'refresh',
  'createExample',
  'updateExample',
  'approveExample',
  'unapproveExample',
  'deleteExample',
])

defineOptions({ name: 'OmniChatContextLearningTab' })

const scrollRef = ref(null)
const statusFilter = shallowRef('all')
const showCreateForm = shallowRef(false)
const editingId = shallowRef(null)

const createForm = reactive({
  customer_question: '',
  staff_answer: '',
  category: '',
  tagsText: '',
})

const editForm = reactive({
  customer_question: '',
  staff_answer: '',
  category: '',
  tagsText: '',
})

const filterChips = computed(() => [
  { key: 'all', label: 'Tất cả', count: Number(props.counts?.all || 0) },
  { key: 'pending', label: 'Chờ duyệt', count: Number(props.counts?.pending || 0) },
  { key: 'approved', label: 'Đã duyệt', count: Number(props.counts?.approved || 0) },
])

const filteredItems = computed(() => {
  const list = Array.isArray(props.items) ? props.items : []
  if (statusFilter.value === 'pending')
    return list.filter(i => !i.is_approved)
  if (statusFilter.value === 'approved')
    return list.filter(i => Boolean(i.is_approved))

  return list
})

function sourceBadgeColor(sourceType) {
  if (sourceType === 'owner_training')
    return 'success'
  if (sourceType === 'studio_lab')
    return 'primary'
  if (sourceType === 'draft_edit')
    return 'warning'
  if (sourceType === 'owner_shadow')
    return 'info'
  if (sourceType === 'won_conversation')
    return 'teal'

  return 'secondary'
}

function knowledgeTypeShortLabel(type) {
  if (type === 'rule')
    return 'Rule'
  if (type === 'guideline')
    return 'Guideline'

  return 'Q&A'
}

function knowledgeTypeColor(type) {
  if (type === 'rule')
    return 'warning'
  if (type === 'guideline')
    return 'info'

  return 'primary'
}

function parseTagsText(raw) {
  return String(raw || '')
    .split(',')
    .map(t => t.trim())
    .filter(Boolean)
}

function toggleCreateForm() {
  showCreateForm.value = !showCreateForm.value
  if (showCreateForm.value)
    editingId.value = null
}

function submitManualCreate() {
  const question = createForm.customer_question.trim()
  const answer = createForm.staff_answer.trim()
  if (!question || !answer)
    return

  emit('createExample', {
    customer_question: question,
    staff_answer: answer,
    category: createForm.category.trim() || null,
    tags: parseTagsText(createForm.tagsText),
    is_approved: true,
  })

  createForm.customer_question = ''
  createForm.staff_answer = ''
  createForm.category = ''
  createForm.tagsText = ''
  showCreateForm.value = false
}

function startEdit(item) {
  editingId.value = item.id
  showCreateForm.value = false
  editForm.customer_question = item.customer_question || ''
  editForm.staff_answer = item.staff_answer || ''
  editForm.category = item.category || ''
  editForm.tagsText = Array.isArray(item.tags) ? item.tags.join(', ') : ''
}

function cancelEdit() {
  editingId.value = null
}

function submitEdit(item) {
  const question = editForm.customer_question.trim()
  const answer = editForm.staff_answer.trim()
  if (!question || !answer)
    return

  emit('updateExample', {
    id: item.id,
    payload: {
      customer_question: question,
      staff_answer: answer,
      category: editForm.category.trim() || null,
      tags: parseTagsText(editForm.tagsText),
    },
  })
  editingId.value = null
}

function resetTransientForms() {
  editingId.value = null
  showCreateForm.value = false
  statusFilter.value = 'all'
}

async function updateScroll() {
  await nextTick()
  scrollRef.value?.ps?.update()
}

defineExpose({ updateScroll, resetTransientForms })
</script>

<template>
  <div class="omni-learning-tab-root d-flex flex-column">
    <div class="px-4 py-3 border-b flex-shrink-0">
      <div class="d-flex align-center justify-space-between gap-2 mb-3">
        <div class="d-flex align-center gap-2">
          <VBtn
            variant="tonal"
            color="primary"
            size="small"
            prepend-icon="tabler-sparkles"
            :loading="distilling"
            @click="emit('distill')"
          >
            Lọc bài học ngay
          </VBtn>

          <VBtn
            variant="text"
            color="secondary"
            size="small"
            prepend-icon="tabler-plus"
            @click="toggleCreateForm"
          >
            Thêm mẫu
          </VBtn>
        </div>

        <IconBtn
          size="small"
          color="secondary"
          aria-label="Làm mới danh sách AI học"
          :loading="loading"
          @click="emit('refresh')"
        >
          <VIcon
            icon="tabler-refresh"
            size="18"
          />
        </IconBtn>
      </div>

      <div class="d-flex align-center flex-wrap gap-2">
        <VChip
          v-for="chip in filterChips"
          :key="chip.key"
          size="small"
          :variant="statusFilter === chip.key ? 'flat' : 'tonal'"
          :color="statusFilter === chip.key ? 'primary' : (chip.key === 'pending' && chip.count > 0 ? 'warning' : 'secondary')"
          label
          class="cursor-pointer"
          @click="statusFilter = chip.key"
        >
          {{ chip.label }} ({{ chip.count }})
        </VChip>
      </div>

      <!-- Form thêm mẫu Q&A thủ công -->
      <div
        v-if="showCreateForm"
        class="mt-3 pa-3 rounded border bg-var-theme-background"
      >
        <div class="text-caption font-weight-medium mb-2">
          Thêm mẫu Q&amp;A chuẩn cho AI
        </div>
        <AppTextarea
          v-model="createForm.customer_question"
          label="Khách hỏi / Tình huống *"
          placeholder="VD: Báo giá 500 hộp giấy Ivory cán màng"
          rows="2"
          auto-grow
          density="compact"
          class="mb-2"
        />
        <AppTextarea
          v-model="createForm.staff_answer"
          label="Câu trả lời chuẩn của Shop *"
          placeholder="VD: 500 hộp Ivory 350gsm giá 4.500đ/hộp, miễn phí thiết kế..."
          rows="2"
          auto-grow
          density="compact"
          class="mb-2"
        />
        <VRow dense>
          <VCol cols="6">
            <AppTextField
              v-model="createForm.category"
              label="Chủ đề"
              placeholder="bao_gia"
              density="compact"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="createForm.tagsText"
              label="Từ khóa (dấu phẩy)"
              placeholder="hộp giấy, ivory"
              density="compact"
            />
          </VCol>
        </VRow>
        <div class="d-flex justify-end gap-2 mt-2">
          <VBtn
            size="x-small"
            variant="text"
            color="secondary"
            @click="showCreateForm = false"
          >
            Hủy
          </VBtn>
          <VBtn
            size="x-small"
            variant="flat"
            color="primary"
            :disabled="!createForm.customer_question.trim() || !createForm.staff_answer.trim()"
            @click="submitManualCreate"
          >
            Lưu &amp; Duyệt
          </VBtn>
        </div>
      </div>
    </div>

    <PerfectScrollbar
      ref="scrollRef"
      :options="{ wheelPropagation: false }"
      class="omni-chat-scroll-full flex-grow-1 pa-4"
    >
      <div
        v-if="loading && !filteredItems.length"
        class="text-center py-8 text-medium-emphasis text-body-2"
      >
        <VProgressCircular
          indeterminate
          color="primary"
          size="26"
          class="mb-2"
        />
        <div>Đang tải mẫu bài học AI...</div>
      </div>

      <div
        v-else-if="!filteredItems.length"
        class="text-center py-8 text-medium-emphasis"
      >
        <VIcon
          icon="tabler-brain"
          size="38"
          color="secondary"
          class="mb-2"
        />
        <div class="text-body-2 font-weight-medium mb-1">
          Chưa có mẫu Q&amp;A nào từ hội thoại này
        </div>
        <div class="text-caption">
          Bấm "Lọc bài học ngay" để AI đọc đoạn chat và rút trích Q&amp;A vào hàng đợi.
        </div>
      </div>

      <div
        v-for="item in filteredItems"
        :key="item.id"
        class="omni-qa-card border rounded-lg pa-3 mb-3"
      >
        <div class="d-flex align-center justify-space-between flex-wrap gap-1 mb-2">
          <div class="d-flex align-center flex-wrap gap-1">
            <VChip
              size="x-small"
              :color="sourceBadgeColor(item.source_type)"
              variant="tonal"
              label
            >
              {{ item.source_label }}
            </VChip>
            <VChip
              v-if="item.domain_label || item.knowledge_domain"
              size="x-small"
              color="info"
              variant="tonal"
              label
            >
              {{ item.domain_label || item.knowledge_domain }}
            </VChip>
            <VChip
              v-if="item.knowledge_type"
              size="x-small"
              :color="knowledgeTypeColor(item.knowledge_type)"
              variant="outlined"
              label
            >
              {{ knowledgeTypeShortLabel(item.knowledge_type) }}
            </VChip>
            <VChip
              size="x-small"
              :color="item.is_approved ? 'success' : 'warning'"
              :variant="item.is_approved ? 'flat' : 'tonal'"
              label
            >
              {{ item.is_approved ? 'Đã duyệt' : 'Chờ duyệt' }}
            </VChip>
            <VChip
              v-if="item.category"
              size="x-small"
              color="secondary"
              variant="outlined"
              label
            >
              {{ item.category }}
            </VChip>
          </div>

          <span
            v-if="item.usage_count > 0"
            class="text-caption text-medium-emphasis"
          >
            Dùng {{ item.usage_count }} lần
          </span>
        </div>

        <!-- Chế độ chỉnh sửa nhanh inline -->
        <template v-if="editingId === item.id">
          <AppTextarea
            v-model="editForm.customer_question"
            label="Khách hỏi"
            rows="2"
            auto-grow
            density="compact"
            class="mb-2"
          />
          <AppTextarea
            v-model="editForm.staff_answer"
            label="Trả lời chuẩn"
            rows="3"
            auto-grow
            density="compact"
            class="mb-2"
          />
          <VRow dense>
            <VCol cols="6">
              <AppTextField
                v-model="editForm.category"
                label="Chủ đề"
                density="compact"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model="editForm.tagsText"
                label="Từ khóa"
                density="compact"
              />
            </VCol>
          </VRow>
          <div class="d-flex justify-end gap-2 mt-2">
            <VBtn
              size="x-small"
              variant="text"
              color="secondary"
              @click="cancelEdit"
            >
              Hủy
            </VBtn>
            <VBtn
              size="x-small"
              variant="flat"
              color="primary"
              :loading="busyId === item.id"
              @click="submitEdit(item)"
            >
              Lưu thay đổi
            </VBtn>
          </div>
        </template>

        <!-- Chế độ xem thẻ Q&A -->
        <template v-else>
          <div class="text-caption text-medium-emphasis font-weight-medium">
            Khách hỏi:
          </div>
          <div class="text-body-2 mb-2 whitespace-pre-line">
            {{ item.customer_question }}
          </div>

          <div
            v-if="item.ai_original_answer"
            class="omni-qa-original-draft pa-2 rounded mb-2 text-caption text-medium-emphasis"
          >
            <div class="font-weight-medium mb-1">
              AI từng gợi ý:
            </div>
            <div class="whitespace-pre-line">
              {{ item.ai_original_answer }}
            </div>
          </div>

          <div class="text-caption text-primary font-weight-medium">
            Trả lời chuẩn:
          </div>
          <div class="text-body-2 mb-2 whitespace-pre-line">
            {{ item.staff_answer }}
          </div>

          <div
            v-if="Array.isArray(item.tags) && item.tags.length"
            class="d-flex flex-wrap gap-1 mb-2"
          >
            <VChip
              v-for="tag in item.tags"
              :key="tag"
              size="x-small"
              variant="tonal"
              color="secondary"
            >
              #{{ tag }}
            </VChip>
          </div>

          <VDivider class="my-2" />

          <div class="d-flex align-center justify-space-between gap-2">
            <VBtn
              v-if="!item.is_approved"
              size="x-small"
              variant="flat"
              color="success"
              prepend-icon="tabler-check"
              :loading="busyId === item.id"
              @click="emit('approveExample', item)"
            >
              Duyệt cho AI
            </VBtn>
            <VBtn
              v-else
              size="x-small"
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-arrow-back-up"
              :loading="busyId === item.id"
              @click="emit('unapproveExample', item)"
            >
              Bỏ duyệt
            </VBtn>

            <div class="d-flex align-center gap-1">
              <VBtn
                size="x-small"
                variant="text"
                color="secondary"
                prepend-icon="tabler-edit"
                :disabled="busyId === item.id"
                @click="startEdit(item)"
              >
                Sửa
              </VBtn>
              <IconBtn
                size="x-small"
                color="error"
                aria-label="Xóa mẫu Q&A"
                :loading="busyId === item.id"
                @click="emit('deleteExample', item)"
              >
                <VIcon
                  icon="tabler-trash"
                  size="16"
                />
              </IconBtn>
            </div>
          </div>
        </template>
      </div>
    </PerfectScrollbar>
  </div>
</template>

<style scoped>
.omni-learning-tab-root {
  flex: 1 1 0%;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.omni-qa-original-draft {
  background-color: rgba(var(--v-theme-warning), 0.08);
  border-inline-start: 2px solid rgb(var(--v-theme-warning));
}

.whitespace-pre-line {
  white-space: pre-line;
}
</style>
