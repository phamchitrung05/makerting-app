<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Xem chi tiết thông số kỹ thuật của 1 AI Tool
  (`AiToolDetailDialog.vue`).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  tool: {
    type: Object,
    default: null,
  },
  agents: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'openAgent'])

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

function closeDialog() {
  isOpen.value = false
}

function handleOpenAgent(agentId) {
  isOpen.value = false
  emit('openAgent', agentId)
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="640"
  >
    <AppDialogLayout
      :title="tool?.label || 'Chi tiết Tool'"
      :subtitle="tool?.key || ''"
      @close="closeDialog"
    >
      <VCardText v-if="tool">
        <div class="d-flex flex-wrap gap-2 mb-4">
          <VChip
            size="small"
            color="primary"
            variant="tonal"
          >
            Module: {{ tool.module }}
          </VChip>
          <VChip
            size="small"
            :color="tool.required_permission ? 'warning' : 'success'"
            variant="tonal"
          >
            {{ tool.required_permission ? `Quyền: ${tool.required_permission}` : 'Không khóa quyền Spatie' }}
          </VChip>
        </div>

        <div class="mb-4">
          <div class="text-caption text-medium-emphasis mb-1">
            Mã định danh Tool (Tool Key)
          </div>
          <code class="text-body-2">{{ tool.key }}</code>
        </div>

        <div class="mb-4">
          <div class="text-caption text-medium-emphasis mb-1">
            Mô tả gửi cho LLM (khi nào AI sẽ gọi Tool này)
          </div>
          <div class="text-body-1 text-high-emphasis">
            {{ tool.description }}
          </div>
        </div>

        <div>
          <div class="text-caption text-medium-emphasis mb-2">
            Các AI Agent đang được bật Tool này ({{ agents.length }})
          </div>
          <div
            v-if="agents.length"
            class="d-flex flex-wrap gap-2"
          >
            <VChip
              v-for="agent in agents"
              :key="agent.id"
              color="success"
              variant="tonal"
              class="cursor-pointer"
              prepend-icon="tabler-robot"
              @click="handleOpenAgent(agent.id)"
            >
              {{ agent.name }}
            </VChip>
          </div>
          <div
            v-else
            class="text-body-2 text-disabled"
          >
            Hiện chưa có AI Agent nào bật Tool này. Bạn có thể vào trang chỉnh sửa từng Agent để gắn thêm.
          </div>
        </div>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="closeDialog"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
