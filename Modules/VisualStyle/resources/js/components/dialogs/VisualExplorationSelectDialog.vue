<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chốt phương án thiết kế và tùy chọn mượn yếu tố
  từ phương án khác (`VisualExplorationSelectDialog`).
  =====================================================================
  - Dùng `AppDialogLayout` kết hợp `useId` + `<form>` để gửi biểu mẫu.
  - Cho phép mượn 5 nhóm yếu tố (kiểu chữ, bố cục & khung, chất liệu nền,
  họa tiết, bảng màu) từ các mẫu còn lại và ghi nhận góp ý của khách.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: baseCode, dialogTitle, borrowOptions, hasHybrid,
  resetDraft khi mở, handleClose, handleDialogUpdate, handleSubmit.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Phương án và trạng thái → update:modelValue, confirm.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, useId, watch } from 'vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  variant: { type: Object, default: null },
  variants: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'confirm'])

const formId = useId()

const BORROW_FIELDS = [
  { key: 'typography', label: 'Kiểu chữ' },
  { key: 'composition', label: 'Bố cục & khung' },
  { key: 'environment', label: 'Chất liệu nền' },
  { key: 'decoration', label: 'Họa tiết' },
  { key: 'color_mood', label: 'Bảng màu' },
]

const draft = reactive({
  feedback: '',
  hybrid: {
    typography: null,
    composition: null,
    environment: null,
    decoration: null,
    color_mood: null,
  },
})

const baseCode = computed(() => props.variant?.slot_code || '')
const dialogTitle = computed(() => `Chốt phương án ${baseCode.value}`.trim())

const borrowOptions = computed(() => {
  const base = [{ title: `Giữ của mẫu ${baseCode.value}`.trim(), value: null }]

  const others = (props.variants || [])
    .filter(item => Number(item.id) !== Number(props.variant?.id))
    .map(item => ({
      title: item.label || `Phương án ${item.slot_code}`,
      value: item.slot_code,
    }))

  return [...base, ...others]
})

const hasHybrid = computed(() =>
  BORROW_FIELDS.some(field => Boolean(draft.hybrid[field.key])),
)

/**
 * CHỨC NĂNG: Đặt lại dữ liệu nháp mỗi khi mở dialog chốt phương án.
 */
function resetDraft() {
  draft.feedback = ''
  for (const field of BORROW_FIELDS)
    draft.hybrid[field.key] = null
}

watch(
  () => props.modelValue,
  isOpen => {
    if (isOpen)
      resetDraft()
  },
  { immediate: true },
)

/**
 * CHỨC NĂNG: Đóng dialog khi không đang gửi yêu cầu chốt mẫu.
 */
function handleClose() {
  if (!props.loading)
    emit('update:modelValue', false)
}

/**
 * CHỨC NĂNG: Đồng bộ trạng thái đóng mở của VDialog về component cha.
 */
function handleDialogUpdate(value) {
  if (!value && props.loading)
    return
  emit('update:modelValue', value)
}

/**
 * CHỨC NĂNG: Gom góp ý và các phần mượn rồi phát sự kiện xác nhận chốt mẫu.
 */
function handleSubmit() {
  if (!props.variant?.id || props.loading)
    return

  const payload = {
    variant_id: props.variant.id,
  }

  const trimmedFeedback = draft.feedback.trim()
  if (trimmedFeedback)
    payload.feedback = trimmedFeedback

  const hybridSections = {}
  for (const field of BORROW_FIELDS) {
    if (draft.hybrid[field.key])
      hybridSections[field.key] = draft.hybrid[field.key]
  }
  if (Object.keys(hybridSections).length)
    payload.hybrid_sections = hybridSections

  emit('confirm', payload)
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="580"
    :persistent="loading"
    @update:model-value="handleDialogUpdate"
  >
    <AppDialogLayout
      :title="dialogTitle"
      :close-disabled="loading"
      @close="handleClose"
    >
      <VCardText>
        <form
          :id="formId"
          class="d-flex flex-column gap-4"
          @submit.prevent="handleSubmit"
        >
          <div class="d-flex flex-column gap-3">
            <div class="text-subtitle-1 font-weight-medium">
              Mượn từ mẫu khác (nếu khách muốn)
            </div>

            <VRow dense>
              <VCol
                v-for="field in BORROW_FIELDS"
                :key="field.key"
                cols="12"
                sm="6"
              >
                <AppSelect
                  v-model="draft.hybrid[field.key]"
                  :items="borrowOptions"
                  :label="field.label"
                />
              </VCol>
            </VRow>
          </div>

          <AppTextarea
            v-model="draft.feedback"
            label="Góp ý của khách"
            placeholder="VD: Giữ bố cục này, làm chữ tên quán đậm hơn một chút..."
            rows="3"
            auto-grow
          />

          <VAlert
            type="info"
            variant="tonal"
            density="compact"
          >
            Sau khi chốt, các lần sửa số điện thoại hoặc chữ sẽ giữ nguyên bố cục này.
          </VAlert>

          <VAlert
            v-if="hasHybrid"
            type="warning"
            variant="tonal"
            density="compact"
          >
            Công thức chốt sẽ có phần mượn, nhưng ảnh đang xem chưa thể hiện phần này.
          </VAlert>
        </form>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            type="button"
            variant="tonal"
            color="secondary"
            :disabled="loading"
            @click="handleClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            color="primary"
            variant="flat"
            :loading="loading"
          >
            Xác nhận chốt mẫu
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
