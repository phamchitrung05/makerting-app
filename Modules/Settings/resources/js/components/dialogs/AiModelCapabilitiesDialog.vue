<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chỉnh sửa danh sách Capabilities cho 1 mô hình AI
  sử dụng `AppDialogLayout` và gọi trực tiếp `useAiConfigStore`.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - watch(() => props.modelValue): nạp danh sách capabilities hiện tại của model khi mở dialog.
  - requestClose()               : đóng dialog khi không đang lưu.
  - saveCapabilities()           : gọi `ai.saveModelCapabilities`, đóng dialog và emit `saved`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `modelValue` (Boolean), `model` (Object|null).
  - OUTPUT: emits `update:modelValue`, `saved(capabilities)`.
  =====================================================================
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  model: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const ai = useAiConfigStore()

const saving = ref(false)
const errorMessage = ref('')
const selectedCaps = ref([])

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

watch(
  () => props.modelValue,
  open => {
    if (open) {
      selectedCaps.value = [...(props.model?.capabilities ?? [])]
      errorMessage.value = ''
    }
  },
  { immediate: true },
)

/**
 * CHỨC NĂNG: Đóng dialog nếu không đang lưu capabilities.
 * INPUT: không. OUTPUT: void.
 */
function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Lưu danh sách capabilities mới cho model thông qua `useAiConfigStore`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function saveCapabilities() {
  if (!props.model?.id || !ai.selectedProvider?.id)
    return

  saving.value = true
  errorMessage.value = ''
  try {
    await ai.saveModelCapabilities(ai.selectedProvider.id, props.model.id, selectedCaps.value)
    isOpen.value = false
    emit('saved', [...selectedCaps.value])
  } catch (e) {
    const errs = e?.data?.errors ?? e?.errors

    errorMessage.value = errs
      ? Object.values(errs).flat()[0]
      : (e?.data?.message ?? e?.message ?? 'Không lưu được')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="560"
    scrollable
    :persistent="saving"
  >
    <AppDialogLayout
      title="Capabilities của mô hình"
      :subtitle="model ? `${model.name} (${model.remoteModelId})` : ''"
      :close-disabled="saving"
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

        <div class="text-body-2 text-medium-emphasis mb-3">
          Chọn các tác vụ mô hình này có thể thực hiện (dùng để resolve model khi chạy AI).
        </div>

        <VCheckbox
          v-for="cap in ai.capabilityOptions"
          :key="cap.value"
          v-model="selectedCaps"
          :value="cap.value"
          :label="cap.label"
          :color="cap.color"
          hide-details
          density="compact"
          class="mb-1"
        >
          <template #prepend>
            <VIcon
              :color="cap.color"
              size="18"
              class="me-2"
              :icon="cap.icon"
            />
          </template>
        </VCheckbox>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            :loading="saving"
            @click="saveCapabilities"
          >
            Lưu capabilities
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
