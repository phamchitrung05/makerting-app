<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Chỉnh sửa cấu hình Phương thức vận chuyển (`ShippingMethodEditorDialog`).
  =====================================================================
  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`), `useId()`, `VForm`,
  `@after-leave` và cập nhật qua `useShippingStore.updateMethod()`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `isOpen`, prop `method` (Object).
  - OUTPUT: Emit `'saved'` sau khi cập nhật thành công.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { reactive, ref, shallowRef, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { useShippingStore } from '../../stores/shipping'

defineOptions({ name: 'ShippingMethodEditorDialog' })

const props = defineProps({
  method: { type: Object, default: null },
})

const emit = defineEmits(['saved'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useShippingStore()

const formRef = ref(null)
const formId = useId()
const saving = shallowRef(false)
const errors = ref({})

const form = reactive({
  name: '',
  default_fee: 0,
  requires_driver: true,
  note: '',
  is_active: true,
})

function hydrateForm(method) {
  errors.value = {}
  form.name = method?.name || ''
  form.default_fee = Number(method?.default_fee || 0)
  form.requires_driver = Boolean(method?.requires_driver)
  form.note = method?.note || ''
  form.is_active = method ? method.is_active !== false : true
}

function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

function resetAfterLeave() {
  if (isOpen.value)
    return

  hydrateForm(null)
}

async function handleSubmit() {
  if (!props.method?.id)
    return

  const validResult = await formRef.value?.validate()
  if (validResult && !validResult.valid)
    return

  errors.value = {}
  saving.value = true

  const payload = {
    name: form.name.trim(),
    default_fee: Math.max(0, Number(form.default_fee) || 0),
    requires_driver: Boolean(form.requires_driver),
    note: form.note.trim() || null,
    is_active: Boolean(form.is_active),
  }

  try {
    const updated = await store.updateMethod(props.method.id, payload)

    snackbar.success('Đã cập nhật cấu hình phương thức vận chuyển')
    emit('saved', updated)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

watch(
  () => [isOpen.value, props.method],
  ([open]) => {
    if (open)
      hydrateForm(props.method)
  },
  { immediate: true },
)
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="580"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Chỉnh sửa phương thức vận chuyển"
      :subtitle="method ? `Mã: ${method.code} • Nhóm: ${method.group_label}` : ''"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="form.name"
                label="Tên hiển thị *"
                placeholder="VD: Chành xe / Xe tải"
                :disabled="saving"
                :rules="[v => !!String(v || '').trim() || 'Vui lòng nhập tên phương thức']"
                :error-messages="errors.name"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model.number="form.default_fee"
                type="number"
                min="0"
                step="1000"
                label="Cước vận chuyển gợi ý"
                suffix="₫"
                :disabled="saving"
                :error-messages="errors.default_fee"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.note"
                label="Ghi chú hướng dẫn áp dụng"
                placeholder="Ghi chú nội bộ khi nhân viên chọn phương thức này..."
                rows="2"
                auto-grow
                maxlength="1000"
                :disabled="saving"
                :error-messages="errors.note"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <VSwitch
                v-model="form.requires_driver"
                label="Cần chọn tài xế / nhà xe"
                color="primary"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <VSwitch
                v-model="form.is_active"
                label="Đang mở sử dụng"
                color="success"
                :disabled="saving"
              />
            </VCol>
          </VRow>
        </VForm>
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
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            prepend-icon="tabler-device-floppy"
            :loading="saving"
          >
            Lưu thay đổi
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
