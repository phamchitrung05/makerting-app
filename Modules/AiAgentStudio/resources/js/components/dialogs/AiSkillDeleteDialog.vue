<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận xóa Skill tùy chỉnh
  (`AiSkillDeleteDialog.vue`).
  =====================================================================
-->
<script setup>
import { computed, shallowRef } from 'vue'
import { useAiSkillsStore } from '../../stores/aiSkills'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  skill: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'deleted'])

const skillStore = useAiSkillsStore()
const errorMessage = shallowRef('')

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const isBusy = computed(() => Boolean(props.skill?.id && skillStore.mutatingId === props.skill.id))

function closeDialog() {
  if (!isBusy.value) {
    errorMessage.value = ''
    isOpen.value = false
  }
}

async function confirmDelete() {
  if (!props.skill?.id)
    return

  errorMessage.value = ''
  try {
    await skillStore.deleteSkill(props.skill.id)
    isOpen.value = false
    emit('deleted', props.skill.id)
  } catch (e) {
    errorMessage.value = e?.data?.message ?? e?.message ?? 'Không thể xóa Skill này.'
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="480"
    :persistent="isBusy"
  >
    <AppDialogLayout
      title="Xóa Skill tùy chỉnh"
      :subtitle="skill?.name || skill?.code || 'Xác nhận thao tác'"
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
          Bạn có chắc chắn muốn xóa vĩnh viễn Skill
          <strong>{{ skill?.name }}</strong> (<code>{{ skill?.code }}</code>)?
          Nếu chỉ muốn tạm ngừng áp dụng, hãy tắt trạng thái ở danh sách thay vì xóa.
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
