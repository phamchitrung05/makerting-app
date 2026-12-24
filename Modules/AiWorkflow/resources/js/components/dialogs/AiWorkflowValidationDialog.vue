<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog hiển thị kết quả Kiểm định Đồ thị (`AiWorkflowValidationDialog`).
  =====================================================================
  Cho phép bấm vào từng dòng lỗi để nhảy (focus) thẳng tới đúng Node đang lỗi
  trên bảng vẽ Canvas và mở ngay bảng cấu hình sửa lỗi.
  =====================================================================
-->
<script setup>
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  errors: { type: Array, default: () => [] },
  nodes: { type: Array, default: () => [] },
})

const emit = defineEmits(['update:modelValue', 'focusNode'])

defineOptions({ name: 'AiWorkflowValidationDialog' })

function resolveNodeTitle(nodeId) {
  if (!nodeId)
    return 'Cấu trúc tổng thể sơ đồ'

  const found = props.nodes.find(n => n.id === nodeId)

  return found?.data?.label ? `${found.data.label} (${nodeId})` : nodeId
}

function handleJumpToNode(nodeId) {
  if (!nodeId)
    return

  emit('update:modelValue', false)
  emit('focusNode', nodeId)
}
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="580"
    @update:model-value="val => emit('update:modelValue', val)"
  >
    <AppDialogLayout
      title="Kết quả Kiểm định Sơ đồ Workflow"
      :subtitle="props.errors.length === 0 ? 'Sơ đồ đạt chuẩn 100%, sẵn sàng xuất bản' : `Phát hiện ${props.errors.length} điểm cần hoàn thiện trước khi xuất bản`"
      @close="emit('update:modelValue', false)"
    >
      <VCardText class="pa-6">
        <VAlert
          v-if="props.errors.length === 0"
          color="success"
          variant="tonal"
          icon="tabler-circle-check"
        >
          Toàn bộ Node, dây nối, cổng ra, biểu thức điều kiện và kiểm tra chống vòng lặp vô hạn đều hợp lệ.
        </VAlert>

        <div
          v-else
          class="d-flex flex-column gap-3"
        >
          <VCard
            v-for="(err, idx) in props.errors"
            :key="idx"
            variant="outlined"
            :class="{ 'cursor-pointer': Boolean(err.node_id) }"
            @click="handleJumpToNode(err.node_id)"
          >
            <VCardText class="d-flex align-start justify-space-between gap-3 pa-3">
              <div class="d-flex align-start gap-2">
                <VIcon
                  icon="tabler-alert-triangle"
                  color="error"
                  size="19"
                  class="mt-1 flex-shrink-0"
                />

                <div>
                  <div class="text-body-2 font-weight-semibold text-high-emphasis">
                    {{ resolveNodeTitle(err.node_id) }}
                  </div>
                  <div class="text-caption text-medium-emphasis mt-1">
                    {{ err.message }}
                  </div>
                </div>
              </div>

              <VBtn
                v-if="err.node_id"
                size="x-small"
                variant="tonal"
                color="primary"
                @click.stop="handleJumpToNode(err.node_id)"
              >
                Mở Node
              </VBtn>
            </VCardText>
          </VCard>
        </div>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="emit('update:modelValue', false)"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
