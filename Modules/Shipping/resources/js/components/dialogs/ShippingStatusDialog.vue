<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chuyển nhanh trạng thái phiếu giao hàng (`ShippingStatusDialog`).
  =====================================================================

  Cho phép nhân viên đổi trạng thái (`pending` -> `dispatched` / `shipping` /
  `delivered` hoặc `returned` / `cancelled`) kèm cập nhật hãng vận chuyển, mã
  vận đơn và ghi chú lý do; hiển thị cảnh báo trực quan khi thao tác sẽ
  trừ hoặc hoàn lại tồn kho ký gửi (`CustomerStock`).

  CÁC HÀM/COMPUTED TRONG FILE:
  - stockImpactAlert: cảnh báo tự động khi giao dịch làm trừ kho (`stock_out`)
    hoặc hoàn kho (`return_in`).
  - handleSubmit(): gọi `store.updateShipmentStatus()`, emit `'updated'`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `modelValue`, `shipment`, `statusOptions`.
  - OUTPUT: Emit `'update:modelValue'` và `'updated'`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, useId, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, fieldErrors } from '@/utils/api'
import { useShippingStore } from '../../stores/shipping'

defineOptions({ name: 'ShippingStatusDialog' })

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  shipment: { type: Object, default: null },
  statusOptions: { type: Array, default: () => [] },
})

const emit = defineEmits(['update:modelValue', 'updated'])

const snackbar = useSnackbar()
const store = useShippingStore()

const formRef = ref(null)
const formId = useId()
const saving = shallowRef(false)
const nextStatus = shallowRef('dispatched')
const carrierName = shallowRef('')
const trackingCode = shallowRef('')
const note = shallowRef('')
const errors = ref({})

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const selectableStatuses = computed(() => {
  const options = props.statusOptions?.length ? props.statusOptions : store.options.statuses
  if (props.shipment?.is_stock_deducted)
    return options.filter(opt => opt.value !== 'pending')

  return options
})

const stockImpactAlert = computed(() => {
  const shipment = props.shipment
  if (!shipment || shipment.shipment_type !== 'consignment_dispatch')
    return null

  const holding = ['dispatched', 'shipping', 'delivered']
  const restorable = ['returned', 'cancelled']

  if (!shipment.is_stock_deducted && holding.includes(nextStatus.value)) {
    return {
      color: 'info',
      icon: 'tabler-box-seam',
      text: 'Chuyển sang trạng thái này sẽ TRỪ trực tiếp số lượng các lô trong Kho hàng ký gửi (ghi sổ cái stock_out).',
    }
  }

  if (shipment.is_stock_deducted && restorable.includes(nextStatus.value)) {
    return {
      color: 'warning',
      icon: 'tabler-rotate-clockwise',
      text: 'Chuyển sang trạng thái này sẽ HOÀN LẠI toàn bộ số lượng của phiếu về Kho hàng ký gửi (ghi sổ cái return_in).',
    }
  }

  return null
})

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng dialog an toàn khi không ở trạng thái đang gửi request.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Đóng `isOpen`.
 * =====================================================================
 */
function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Reset các trường về giá trị mặc định sau khi dialog đóng hẳn.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Xóa lỗi và đặt lại biến form.
 * =====================================================================
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  errors.value = {}
  note.value = ''
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi yêu cầu đổi trạng thái phiếu giao hàng lên API.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.updateShipmentStatus()`, thông báo snackbar và emit `'updated'`.
 * =====================================================================
 */
async function handleSubmit() {
  const check = await formRef.value?.validate()
  if ((check && !check.valid) || !props.shipment?.id)
    return

  errors.value = {}
  saving.value = true

  try {
    const updated = await store.updateShipmentStatus(props.shipment.id, {
      status: nextStatus.value,
      carrier_name: carrierName.value || null,
      tracking_code: trackingCode.value || null,
      note: note.value || null,
    })

    snackbar.success(`Đã cập nhật trạng thái phiếu ${props.shipment.shipment_code}`)
    emit('updated', updated)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

watch(isOpen, open => {
  if (!open || !props.shipment)
    return

  errors.value = {}
  const current = props.shipment.status || 'pending'

  nextStatus.value = current === 'pending' ? 'dispatched' : current
  carrierName.value = props.shipment.carrier_name || ''
  trackingCode.value = props.shipment.tracking_code || ''
  note.value = props.shipment.note || ''
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="560"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Cập nhật trạng thái giao hàng"
      :subtitle="shipment ? `${shipment.shipment_code} • ${shipment.customer_name || 'Khách lẻ'}` : ''"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          v-if="shipment && (shipment.shipping_method_label || shipment.driver_name || shipment.driver_phone)"
          color="secondary"
          variant="tonal"
          icon="tabler-truck"
          class="mb-4"
        >
          <div class="text-body-2 font-weight-medium">
            {{ shipment.shipping_method_label || 'Vận chuyển' }}
          </div>
          <div
            v-if="shipment.driver_name || shipment.driver_phone"
            class="text-caption text-medium-emphasis mt-1"
          >
            Tài xế / Nhà xe: {{ [shipment.driver_name, shipment.driver_phone].filter(Boolean).join(' • ') }}
          </div>
        </VAlert>

        <VAlert
          v-if="stockImpactAlert"
          :color="stockImpactAlert.color"
          :icon="stockImpactAlert.icon"
          variant="tonal"
          class="mb-4"
        >
          {{ stockImpactAlert.text }}
        </VAlert>

        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VRow>
            <VCol cols="12">
              <AppSelect
                v-model="nextStatus"
                label="Trạng thái mới"
                :items="selectableStatuses"
                item-title="label"
                item-value="value"
                :error-messages="errors.status"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="carrierName"
                label="Đơn vị vận chuyển"
                placeholder="VD: GHN, GHTK, Chành xe..."
                :error-messages="errors.carrier_name"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="trackingCode"
                label="Mã vận đơn"
                placeholder="VD: GHN998877"
                :error-messages="errors.tracking_code"
                :disabled="saving"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="note"
                label="Ghi chú chuyển trạng thái"
                placeholder="Nhập lý do hủy / hoàn hàng hoặc ghi chú giao nhận..."
                rows="3"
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
          Đóng
        </VBtn>
        <VBtn
          type="submit"
          :form="formId"
          variant="flat"
          color="primary"
          prepend-icon="tabler-check"
          :loading="saving"
        >
          Xác nhận cập nhật
        </VBtn>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
