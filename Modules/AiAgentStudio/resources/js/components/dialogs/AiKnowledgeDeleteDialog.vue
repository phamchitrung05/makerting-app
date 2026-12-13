<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận xóa hoặc tạm tắt 1 mục tri thức trong
  Kho Tri thức chung `AiAgentStudio` (`AiKnowledgeDeleteDialog.vue`).
  =====================================================================
-->
<script setup>
import { computed, ref } from 'vue'
import { useAiKnowledgeStore } from '../../stores/aiKnowledge'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  item: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'deleted'])

const store = useAiKnowledgeStore()
const errorMessage = ref('')

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const isBusy = computed(() => Boolean(props.item?.id && store.mutatingId === props.item.id))

function closeDialog() {
  if (!isBusy.value) {
    errorMessage.value = ''
    isOpen.value = false
  }
}

/**
 * CHỨC NĂNG: Thực thi tắt mềm (`soft = true`) hoặc xóa cứng (`soft = false`).
 */
async function confirmAction(soft = false) {
  if (!props.item?.id)
    return

  errorMessage.value = ''
  try {
    await store.deleteItem(props.item.id, { soft })
    isOpen.value = false
    emit('deleted', { id: props.item.id, soft })
  } catch (e) {
    errorMessage.value = e?.data?.message ?? e?.message ?? 'Không thể thực hiện thao tác.'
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
      title="Xóa hoặc tạm tắt mục tri thức"
      :subtitle="item?.title_or_question || 'Xác nhận thao tác'"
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

        <p class="text-body-2 text-medium-emphasis mb-0">
          Bạn có thể <strong>Tạm tắt (chuyển chờ duyệt)</strong> để AI ngừng dùng ngay mà vẫn giữ lại lịch sử,
          hoặc <strong>Xóa vĩnh viễn</strong> khỏi cơ sở dữ liệu.
        </p>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end flex-wrap gap-2">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="isBusy"
            @click="closeDialog"
          >
            Hủy
          </VBtn>
          <VBtn
            v-if="item?.is_approved"
            variant="tonal"
            color="warning"
            :loading="isBusy"
            @click="confirmAction(true)"
          >
            Tạm tắt duyệt
          </VBtn>
          <VBtn
            variant="flat"
            color="error"
            :loading="isBusy"
            @click="confirmAction(false)"
          >
            Xóa vĩnh viễn
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
