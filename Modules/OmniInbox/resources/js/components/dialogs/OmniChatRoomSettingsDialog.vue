<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog "Cài đặt phòng AI" (`OmniChatRoomSettingsDialog.vue`).
  =====================================================================

  Gom 2 mục cấu hình chuyên biệt (`Phòng Train AI` và `Phòng Điều hành
  (Center Agent)`) ra khỏi tab Thông tin của cột phải để tab Thông tin
  thông thoáng, rộng rãi hơn. Mở bằng nút cài đặt hoặc chip chế độ phòng
  trên Header khung chat.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `modelValue` (Boolean), `conversation` (Object|null).
  - OUTPUT: Emit `update:modelValue`, `updateTraining`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import OmniChatExecutiveRoomCard from '../chat/OmniChatExecutiveRoomCard.vue'
import OmniChatTrainingRoomCard from '../chat/OmniChatTrainingRoomCard.vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  conversation: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'updateTraining'])

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

function closeDialog() {
  isOpen.value = false
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="640"
    scrollable
  >
    <AppDialogLayout
      title="Cài đặt phòng AI"
      :subtitle="conversation?.name || 'Phòng Train AI & Phòng Điều hành'"
      @close="closeDialog"
    >
      <VCardText v-if="conversation">
        <div class="d-flex flex-column gap-4">
          <OmniChatTrainingRoomCard
            :conversation="conversation"
            @update-training="emit('updateTraining', $event)"
          />

          <OmniChatExecutiveRoomCard
            :conversation="conversation"
            @update-training="emit('updateTraining', $event)"
          />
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
