<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận Lưu trữ hoặc Xóa quy trình (`AiWorkflowDeleteDialog`).
  =====================================================================
-->
<script setup>
import { computed, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { firstErrorMessage } from '@/utils/api'
import { useAiWorkflowStore } from '../../stores/aiWorkflow'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  workflow: { type: Object, default: null },
  mode: { type: String, default: 'delete' },
})

const emit = defineEmits(['update:modelValue', 'completed'])

defineOptions({ name: 'AiWorkflowDeleteDialog' })

const store = useAiWorkflowStore()
const errorMessage = shallowRef('')

const isArchiveMode = computed(() => props.mode === 'archive')

const isBusy = computed(() => Boolean(props.workflow?.id && store.mutatingId === props.workflow.id))

const dialogTitle = computed(() => (isArchiveMode.value ? 'Lưu trữ Quy trình Workflow' : 'Xóa Quy trình Workflow'))

watch(
  () => props.modelValue,
  isOpen => {
    if (isOpen)
      errorMessage.value = ''
  },
)

function requestClose() {
  if (!isBusy.value)
    emit('update:modelValue', false)
}

async function handleConfirm() {
  if (!props.workflow?.id || isBusy.value)
    return

  errorMessage.value = ''

  try {
    if (isArchiveMode.value)
      await store.archiveWorkflow(props.workflow.id)
    else
      await store.deleteWorkflow(props.workflow.id)

    emit('update:modelValue', false)
    emit('completed', { id: props.workflow.id, mode: props.mode })
  } catch (error) {
    errorMessage.value = firstErrorMessage(error)
  }
}
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="500"
    :persistent="isBusy"
    @update:model-value="val => { if (!isBusy) emit('update:modelValue', val) }"
  >
    <AppDialogLayout
      :title="dialogTitle"
      :subtitle="props.workflow?.name || props.workflow?.code || 'Xác nhận thao tác'"
      :close-disabled="isBusy"
      @close="requestClose"
    >
      <VCardText class="pa-6">
        <VAlert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          class="mb-4"
        >
          {{ errorMessage }}
        </VAlert>

        <VAlert
          v-if="!isArchiveMode && Number(props.workflow?.waiting_runs_count || 0) > 0"
          color="warning"
          variant="tonal"
          class="mb-4"
        >
          Quy trình này đang có <strong>{{ props.workflow.waiting_runs_count }}</strong> phiên khách chờ phản hồi.
          Hệ thống sẽ chặn xóa cho tới khi các phiên chạy kết thúc — bạn nên chọn <strong>Lưu trữ</strong> hoặc tạm tắt công tắc kích hoạt.
        </VAlert>

        <p
          v-if="isArchiveMode"
          class="text-body-2 text-medium-emphasis mb-0"
        >
          Chuyển quy trình <strong>{{ props.workflow?.name }}</strong> (<code>{{ props.workflow?.code }}</code>)
          sang trạng thái <strong>Lưu trữ</strong> và tự động tắt kích hoạt cho phiên mới? Bạn vẫn có thể mở lại sơ đồ và lịch sử phiên bản bất cứ lúc nào.
        </p>

        <p
          v-else
          class="text-body-2 text-medium-emphasis mb-0"
        >
          Bạn có chắc chắn muốn xóa quy trình <strong>{{ props.workflow?.name }}</strong>
          (<code>{{ props.workflow?.code }}</code>)? Nếu chỉ muốn ngừng nhận phiên chạy mới, hãy tắt công tắc kích hoạt hoặc chuyển sang Lưu trữ.
        </p>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="isBusy"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            :color="isArchiveMode ? 'warning' : 'error'"
            :loading="isBusy"
            @click="handleConfirm"
          >
            {{ isArchiveMode ? 'Lưu trữ ngay' : 'Xóa quy trình' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
