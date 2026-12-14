<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối tab "Ghi chú nội bộ" trong sidebar Live Chat
  (`OmniChatInternalNotesPanel.vue`), tách khỏi `OmniChatContextInfoTab.vue`.
  =====================================================================

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `conversationName`, `internalNotes`, `noteSaving`.
  - OUTPUT: Emit `addNote`, `deleteNote`.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'

defineProps({
  conversationName: {
    type: String,
    default: '',
  },
  internalNotes: {
    type: Array,
    default: () => [],
  },
  noteSaving: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['addNote', 'deleteNote'])

const newInternalNote = ref('')

function submitInternalNote() {
  const content = newInternalNote.value.trim()
  if (!content)
    return

  emit('addNote', content)
  newInternalNote.value = ''
}

function resetForm() {
  newInternalNote.value = ''
}

defineExpose({ resetForm })
</script>

<template>
  <div>
    <VForm
      class="mb-3"
      @submit.prevent="submitInternalNote"
    >
      <AppTextarea
        v-model="newInternalNote"
        rows="2"
        auto-grow
        placeholder="Nhập ghi chú nội bộ (chỉ team nhìn thấy)..."
        class="mb-2"
      />
      <div class="d-flex justify-end">
        <VBtn
          size="small"
          color="primary"
          type="submit"
          prepend-icon="tabler-note"
          :loading="noteSaving"
          :disabled="!newInternalNote.trim()"
        >
          Lưu ghi chú
        </VBtn>
      </div>
    </VForm>

    <div
      v-if="internalNotes.length"
      class="d-flex flex-column gap-2"
    >
      <div
        v-for="note in internalNotes"
        :key="note.id"
        class="pa-3 rounded border omni-soft-panel"
      >
        <div class="d-flex justify-space-between align-center gap-2 mb-1">
          <span class="text-caption font-weight-medium text-high-emphasis">
            {{ note.user_name }}
          </span>
          <div class="d-flex align-center gap-1">
            <span class="text-caption text-disabled">
              {{ note.timeLabel }}
            </span>
            <IconBtn
              size="x-small"
              color="secondary"
              aria-label="Xóa ghi chú"
              @click="emit('deleteNote', note.id)"
            >
              <VIcon
                icon="tabler-trash"
                size="14"
              />
            </IconBtn>
          </div>
        </div>
        <div class="text-body-2 text-medium-emphasis whitespace-pre-wrap">
          {{ note.content }}
        </div>
      </div>
    </div>
    <div
      v-else
      class="text-body-2 text-medium-emphasis"
    >
      Chưa có ghi chú nội bộ cho khách hàng {{ conversationName }}.
    </div>
  </div>
</template>

<style scoped>
.omni-soft-panel {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.whitespace-pre-wrap {
  white-space: pre-wrap;
}
</style>
