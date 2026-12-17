<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog thêm nhanh Tài xế / Nhà xe ngay từ form Đơn hàng.
  =====================================================================

  Dùng `AppDialogLayout` chuẩn 3 vùng, gọi `orderApi.quickCreateShippingDriver()`,
  cập nhật cache trong `useOrderStore` và emit `'created'` để tự snapshot
  vào đơn hàng đang tạo/sửa.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, props `shippingMethodItems`, `defaultMethodId`.
  - OUTPUT: Emit `'created'` kèm bản ghi `ShippingDriver` vừa tạo.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { ref, shallowRef, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { orderApi } from '../../services/orderApi'
import { useOrderStore } from '../../stores/order'

const props = defineProps({
  shippingMethodItems: { type: Array, default: () => [] },
  defaultMethodId: { type: Number, default: null },
})

const emit = defineEmits(['created'])

defineOptions({ name: 'OrderQuickShippingDriverDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const orderStore = useOrderStore()

const formRef = ref(null)
const formId = useId()
const saving = shallowRef(false)
const name = shallowRef('')
const phone = shallowRef('')
const shippingMethodId = shallowRef(null)
const note = shallowRef('')
const errors = ref({})

/**
 * CHỨC NĂNG: Đóng dialog an toàn khi không ở trạng thái đang lưu.
 */
function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Reset trạng thái form sau khi dialog đóng hoàn toàn.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  name.value = ''
  phone.value = ''
  shippingMethodId.value = props.defaultMethodId || null
  note.value = ''
  errors.value = {}
}

/**
 * CHỨC NĂNG: Gửi API thêm nhanh tài xế / nhà xe và cập nhật cache danh mục.
 */
async function handleSubmit() {
  const validResult = await formRef.value?.validate()
  if (validResult && !validResult.valid)
    return

  errors.value = {}
  saving.value = true

  try {
    const created = await orderApi.quickCreateShippingDriver({
      shipping_method_id: shippingMethodId.value || null,
      name: name.value.trim(),
      phone: phone.value.trim(),
      note: note.value.trim() || null,
      is_active: true,
    })

    orderStore.prependOrUpdateShippingDriverOption(created)
    snackbar.success(`Đã thêm tài xế "${created.name}"`)
    emit('created', created)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

watch(isOpen, open => {
  if (!open)
    return

  name.value = ''
  phone.value = ''
  shippingMethodId.value = props.defaultMethodId || null
  note.value = ''
  errors.value = {}
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="540"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Thêm nhanh tài xế / nhà xe"
      subtitle="Lưu hồ sơ tài xế và tự động gắn vào đơn hàng hiện tại"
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
                v-model="name"
                label="Tên tài xế / Nhà xe"
                placeholder="VD: Anh Ba, Chành xe Tô Châu..."
                :rules="[v => !!String(v || '').trim() || 'Vui lòng nhập tên tài xế hoặc nhà xe']"
                :error-messages="errors.name"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="phone"
                label="Số điện thoại"
                placeholder="VD: 0909123456"
                :rules="[v => !!String(v || '').trim() || 'Vui lòng nhập số điện thoại']"
                :error-messages="errors.phone"
                :disabled="saving"
              />
            </VCol>

            <VCol cols="12">
              <AppSelect
                v-model="shippingMethodId"
                label="Phương thức thường chạy (tùy chọn)"
                placeholder="Áp dụng cho tất cả hoặc chọn 1 phương thức..."
                :items="props.shippingMethodItems"
                item-title="name"
                item-value="id"
                clearable
                :error-messages="errors.shipping_method_id"
                :disabled="saving"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="note"
                label="Ghi chú"
                placeholder="Tuyến đường phụ trách, khung giờ nhận hàng..."
                rows="2"
                :error-messages="errors.note"
                :disabled="saving"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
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
          prepend-icon="tabler-plus"
          :loading="saving"
        >
          Lưu & chọn ngay
        </VBtn>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
