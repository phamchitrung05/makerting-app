<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Tạo mới / Chỉnh sửa Tài xế & Nhà xe (`ShippingDriverEditorDialog`).
  =====================================================================
  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`), `useId()`, `VForm`,
  `@after-leave` và cập nhật dữ liệu tập trung qua `useShippingStore`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `isOpen`, prop `driver` (null = tạo mới, Object = chỉnh sửa).
  - OUTPUT: Emit `'saved'` sau khi lưu thành công qua Pinia Store.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, shallowRef, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { useShippingStore } from '../../stores/shipping'

defineOptions({ name: 'ShippingDriverEditorDialog' })

const props = defineProps({
  driver: { type: Object, default: null },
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
  phone: '',
  vehicle_plate: '',
  vehicle_type: '',
  shipping_method_id: null,
  note: '',
  is_active: true,
})

const isEdit = computed(() => Boolean(props.driver?.id))

function hydrateForm(driver) {
  errors.value = {}
  form.name = driver?.name || ''
  form.phone = driver?.phone || ''
  form.vehicle_plate = driver?.vehicle_plate || ''
  form.vehicle_type = driver?.vehicle_type || ''
  form.shipping_method_id = driver?.shipping_method_id ? Number(driver.shipping_method_id) : null
  form.note = driver?.note || ''
  form.is_active = driver ? driver.is_active !== false : true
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
  const validResult = await formRef.value?.validate()
  if (validResult && !validResult.valid)
    return

  errors.value = {}
  saving.value = true

  const payload = {
    name: form.name.trim(),
    phone: form.phone.trim(),
    vehicle_plate: form.vehicle_plate.trim() || null,
    vehicle_type: form.vehicle_type.trim() || null,
    shipping_method_id: form.shipping_method_id || null,
    note: form.note.trim() || null,
    is_active: Boolean(form.is_active),
  }

  try {
    const saved = isEdit.value
      ? await store.updateDriver(props.driver.id, payload)
      : await store.createDriver(payload)

    snackbar.success(isEdit.value ? 'Đã cập nhật hồ sơ tài xế' : `Đã thêm tài xế "${saved?.name || payload.name}"`)
    emit('saved', saved)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

watch(
  () => [isOpen.value, props.driver],
  ([open]) => {
    if (open)
      hydrateForm(props.driver)
  },
  { immediate: true },
)
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="640"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="isEdit ? 'Chỉnh sửa hồ sơ tài xế / nhà xe' : 'Thêm tài xế / nhà xe mới'"
      :subtitle="isEdit ? 'Cập nhật liên hệ, phương tiện và trạng thái hoạt động (không làm đổi snapshot đơn cũ)' : 'Lưu vào danh bạ dùng chung cho Đơn hàng và Phiếu giao hàng'"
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
            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form.name"
                label="Tên tài xế / Nhà xe *"
                placeholder="VD: Anh Ba hoặc Chành xe Tô Châu"
                :disabled="saving"
                :rules="[v => !!String(v || '').trim() || 'Vui lòng nhập tên tài xế hoặc nhà xe']"
                :error-messages="errors.name"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form.phone"
                label="Số điện thoại liên hệ *"
                placeholder="VD: 0909 123 456"
                :disabled="saving"
                :rules="[v => !!String(v || '').trim() || 'Vui lòng nhập số điện thoại']"
                :error-messages="errors.phone"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form.vehicle_plate"
                label="Biển số xe"
                placeholder="VD: 59C-123.45"
                :disabled="saving"
                :error-messages="errors.vehicle_plate"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form.vehicle_type"
                label="Loại xe / Phương tiện"
                placeholder="VD: Xe máy, Xe tải 1.5T, Chành xe..."
                :disabled="saving"
                :error-messages="errors.vehicle_type"
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="form.shipping_method_id"
                label="Phương thức thường chạy"
                placeholder="Chọn phương thức vận chuyển gắn kèm (tùy chọn)"
                :items="store.methods"
                item-title="name"
                item-value="id"
                clearable
                :disabled="saving"
                :error-messages="errors.shipping_method_id"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.note"
                label="Ghi chú tuyến chạy / liên hệ"
                placeholder="Tuyến đường phụ trách, giờ nhận hàng hoặc ghi chú nội bộ..."
                rows="3"
                auto-grow
                maxlength="1000"
                :disabled="saving"
                :error-messages="errors.note"
              />
            </VCol>

            <VCol cols="12">
              <VSwitch
                v-model="form.is_active"
                label="Đang hoạt động (hiển thị trong danh sách chọn của Đơn hàng)"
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
            :prepend-icon="isEdit ? 'tabler-device-floppy' : 'tabler-plus'"
            :loading="saving"
          >
            {{ isEdit ? 'Lưu thay đổi' : 'Thêm tài xế' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
