<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận xóa AI Agent tùy chỉnh
  (`AiAgentDeleteDialog.vue`), dùng chung `AppDialogLayout` 3 vùng.
  =====================================================================
-->
<script setup>
import { computed, shallowRef } from 'vue'
import { useAiAgentsStore } from '../../stores/aiAgents'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  agent: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'deleted'])

const store = useAiAgentsStore()
const errorMessage = shallowRef('')

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const isBusy = computed(() => Boolean(props.agent?.id && store.mutatingId === props.agent.id))

function closeDialog() {
  if (!isBusy.value) {
    errorMessage.value = ''
    isOpen.value = false
  }
}

async function confirmDelete() {
  if (!props.agent?.id)
    return

  errorMessage.value = ''
  try {
    const deletedAgent = props.agent

    await store.deleteAgent(deletedAgent.id)
    isOpen.value = false
    emit('deleted', deletedAgent)
  } catch (e) {
    errorMessage.value = e?.data?.message ?? e?.message ?? 'Không thể xóa AI Agent này.'
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="500"
    :persistent="isBusy"
  >
    <AppDialogLayout
      title="Xóa AI Agent tùy chỉnh"
      :subtitle="agent?.name || agent?.code || 'Xác nhận thao tác'"
      :close-disabled="isBusy"
      @close="closeDialog"
    >
      <VCardText>
        <VAlert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          class="mb-3"
        >
          {{ errorMessage }}
        </VAlert>

        <p class="text-body-2 text-medium-emphasis mb-2">
          Bạn có chắc chắn muốn xóa vĩnh viễn Agent
          <strong>{{ agent?.name }}</strong> (<code>{{ agent?.code }}</code>)?
        </p>

        <p class="text-caption text-medium-emphasis mb-0">
          Các kênh OmniInbox từng chọn Agent này sẽ tự động quay về dùng Agent mặc định toàn cục. Nếu chỉ muốn tạm ngưng, hãy chuyển trạng thái sang <strong>Tạm tắt</strong> thay vì xóa.
        </p>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end gap-2">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="isBusy"
            @click="closeDialog"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            color="error"
            :loading="isBusy"
            @click="confirmDelete"
          >
            Xóa vĩnh viễn
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
