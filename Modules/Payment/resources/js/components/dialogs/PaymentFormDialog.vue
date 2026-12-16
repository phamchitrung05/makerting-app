<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog tạo mới / cập nhật giao dịch thanh toán (`PaymentFormDialog`).
  =====================================================================

  Dùng chung trên `PaymentList`, `OrderEdit` và `CustomerEdit` để ghi nhận
  các đợt thu tiền cọc, thu theo đợt giao COD, tất toán đơn hoặc hoàn tiền,
  kèm đính kèm ảnh bill chuyển khoản (`payment.receipts`).

  CÁC HÀM/COMPUTED TRONG FILE:
  - loadOrderOptions() / loadShipmentOptions() / fillRemainingAmount().
  - handleOrderChange() / handleSubmit().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `modelValue`, `payment`, `presetOrder`, `presetCustomerId`,
            `defaultTransactionType`.
  - OUTPUT: Emit `'update:modelValue'` và `'saved'`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, watch } from 'vue'
import MediaAttachmentListField from '@modules/Media/resources/js/components/MediaAttachmentListField.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { formatPaymentMoney } from '../../data/paymentStaticData'
import { paymentApi } from '../../services/paymentApi'
import { usePaymentStore } from '../../stores/payment'

defineOptions({ name: 'PaymentFormDialog' })

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  payment: { type: Object, default: null },
  presetOrder: { type: Object, default: null },
  presetCustomerId: { type: [Number, String], default: null },
  defaultTransactionType: { type: String, default: 'payment' },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const snackbar = useSnackbar()
const store = usePaymentStore()

const formRef = ref(null)
const formId = 'payment-upsert-form'
const saving = shallowRef(false)
const loadingOrders = shallowRef(false)
const loadingShipments = shallowRef(false)
const loadingDetail = shallowRef(false)
const orderSearch = shallowRef('')
const orderOptions = ref([])
const shipmentOptions = ref([])
const errors = ref({})

const form = ref({
  order_id: null,
  customer_id: null,
  shipment_id: null,
  transaction_type: 'payment',
  method: 'bank_transfer',
  amount: 0,
  status: 'confirmed',
  reference_code: '',
  paid_at: '',
  note: '',
  receipt_media_ids: [],
})

let orderDebounce = null

const isOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const isEdit = computed(() => Boolean(props.payment?.id))

const activeOrderSummary = computed(() => {
  if (props.presetOrder && Number(props.presetOrder.id) === Number(form.value.order_id))
    return props.presetOrder

  return orderOptions.value.find(o => Number(o.id) === Number(form.value.order_id)) || null
})

/**
 * =====================================================================
 * CHỨC NĂNG: Chuyển ISO datetime sang giá trị `YYYY-MM-DDTHH:mm` cho input.
 * =====================================================================
 *
 * INPUT: iso (string|null).
 * OUTPUT: string.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function toDateTimeLocal(iso) {
  if (!iso)
    return ''

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return ''

  const pad = n => String(n).padStart(2, '0')

  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tìm nhanh đơn hàng kèm số tiền còn phải thu.
 * =====================================================================
 *
 * INPUT: q (string).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `orderOptions`.
 * =====================================================================
 */
async function loadOrderOptions(q = '') {
  loadingOrders.value = true
  try {
    const res = await paymentApi.lookupOrders({
      q,
      customer_id: props.presetCustomerId || undefined,
    })

    const rows = Array.isArray(res?.items) ? res.items : []
    if (props.presetOrder && !rows.some(o => Number(o.id) === Number(props.presetOrder.id)))
      rows.unshift(props.presetOrder)

    orderOptions.value = rows
  } catch {
    // Giữ nguyên danh sách đơn hiện có.
  } finally {
    loadingOrders.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách đợt giao hàng theo đơn hàng để liên kết thu COD.
 * =====================================================================
 *
 * INPUT: Không có (đọc `form.order_id`, `form.customer_id`).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `shipmentOptions`.
 * =====================================================================
 */
async function loadShipmentOptions() {
  if (!form.value.order_id && !form.value.customer_id) {
    shipmentOptions.value = []

    return
  }

  loadingShipments.value = true
  try {
    const res = await paymentApi.lookupShipments({
      order_id: form.value.order_id || undefined,
      customer_id: form.value.customer_id || undefined,
    })

    shipmentOptions.value = Array.isArray(res?.items) ? res.items : []
  } catch {
    shipmentOptions.value = []
  } finally {
    loadingShipments.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Xử lý khi chọn đơn hàng mới, cập nhật khách & danh sách đợt giao.
 * =====================================================================
 *
 * INPUT: orderId (number|null).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Đồng bộ `customer_id`, gợi ý `amount` còn nợ (nếu đang = 0), nạp `shipmentOptions`.
 * =====================================================================
 */
async function handleOrderChange(orderId) {
  const order = orderOptions.value.find(o => Number(o.id) === Number(orderId)) || props.presetOrder
  if (order) {
    form.value.customer_id = order.customer_id || props.presetCustomerId || null
    if (!isEdit.value && form.value.transaction_type === 'payment' && (!form.value.amount || Number(form.value.amount) <= 0)) {
      const rem = Number(order.remaining_amount ?? Math.max(0, Number(order.total_amount || 0) - Number(order.paid_amount || 0)))
      if (rem > 0)
        form.value.amount = rem
    }
  }

  form.value.shipment_id = null
  await loadShipmentOptions()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Điền nhanh toàn bộ số tiền còn nợ của đơn hàng vào ô `amount`.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Gán `form.value.amount`.
 * =====================================================================
 */
function fillRemainingAmount() {
  const o = activeOrderSummary.value
  if (!o)
    return

  const remaining = Math.max(0, Number(o.total_amount || 0) - Number(o.paid_amount || 0))
  if (remaining > 0)
    form.value.amount = remaining
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng hộp thoại an toàn khi không đang lưu.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `isOpen`.
 * =====================================================================
 */
function requestClose() {
  if (!saving.value)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Reset trạng thái lỗi sau khi hộp thoại đóng hoàn toàn.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Xóa `errors.value`.
 * =====================================================================
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  errors.value = {}
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi yêu cầu tạo/cập nhật giao dịch thanh toán lên API.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.createPayment` hoặc `store.updatePayment`, emit `'saved'`.
 * =====================================================================
 */
async function handleSubmit() {
  const check = await formRef.value?.validate()
  if (check && !check.valid)
    return

  errors.value = {}
  saving.value = true

  const payload = {
    order_id: form.value.order_id,
    customer_id: form.value.customer_id || null,
    shipment_id: form.value.shipment_id || null,
    transaction_type: form.value.transaction_type,
    method: form.value.method,
    amount: Number(form.value.amount || 0),
    status: form.value.status,
    reference_code: form.value.reference_code || null,
    paid_at: form.value.paid_at || null,
    note: form.value.note || null,
    receipt_media_ids: Array.isArray(form.value.receipt_media_ids) ? form.value.receipt_media_ids : [],
  }

  try {
    const saved = isEdit.value
      ? await store.updatePayment(props.payment.id, payload)
      : await store.createPayment(payload)

    snackbar.success(
      isEdit.value
        ? `Đã cập nhật giao dịch ${saved.payment_code}`
        : `Đã ghi nhận giao dịch ${saved.payment_code}`,
    )
    emit('saved', saved)
    isOpen.value = false
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

watch(orderSearch, val => {
  if (!isOpen.value)
    return

  clearTimeout(orderDebounce)
  orderDebounce = setTimeout(() => {
    loadOrderOptions(val || '')
  }, 250)
})

watch(isOpen, async open => {
  if (!open)
    return

  errors.value = {}
  store.fetchOptions().catch(() => null)

  if (props.payment?.id) {
    loadingDetail.value = true
    try {
      const detail = await store.fetchDetail(props.payment.id)
      const p = detail || props.payment

      form.value = {
        order_id: p.order_id || null,
        customer_id: p.customer_id || null,
        shipment_id: p.shipment_id || null,
        transaction_type: p.transaction_type || 'payment',
        method: p.method || 'bank_transfer',
        amount: Number(p.amount || 0),
        status: p.status || 'confirmed',
        reference_code: p.reference_code || '',
        paid_at: toDateTimeLocal(p.paid_at),
        note: p.note || '',
        receipt_media_ids: Array.isArray(p.receipt_media_ids) ? [...p.receipt_media_ids] : [],
      }

      if (p.order_id) {
        orderOptions.value = [
          {
            id: p.order_id,
            order_code: p.order_code,
            customer_id: p.customer_id,
            customer_name: p.customer_name,
            total_amount: p.order_total_amount,
            paid_amount: p.order_paid_amount,
            remaining_amount: Math.max(0, Number(p.order_total_amount || 0) - Number(p.order_paid_amount || 0)),
          },
        ]
      }
    } finally {
      loadingDetail.value = false
    }
  } else {
    const o = props.presetOrder
    const remaining = o
      ? Math.max(0, Number(o.total_amount || 0) - Number(o.paid_amount || 0))
      : 0

    form.value = {
      order_id: o?.id || null,
      customer_id: o?.customer_id || (props.presetCustomerId ? Number(props.presetCustomerId) : null),
      shipment_id: null,
      transaction_type: props.defaultTransactionType || 'payment',
      method: 'bank_transfer',
      amount: props.defaultTransactionType === 'refund' ? Number(o?.paid_amount || 0) : remaining,
      status: 'confirmed',
      reference_code: '',
      paid_at: toDateTimeLocal(new Date().toISOString()),
      note: '',
      receipt_media_ids: [],
    }
  }

  await Promise.all([loadOrderOptions(''), loadShipmentOptions()])
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="760"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="isEdit ? `Cập nhật giao dịch ${payment?.payment_code}` : 'Ghi nhận thanh toán / Hoàn tiền'"
      :subtitle="activeOrderSummary ? `Đơn ${activeOrderSummary.order_code} • ${activeOrderSummary.customer_name || 'Khách lẻ'}` : 'Tự động tính lại công nợ đơn hàng sau khi lưu'"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <div
          v-if="loadingDetail"
          class="d-flex justify-center py-8"
        >
          <VProgressCircular
            indeterminate
            color="primary"
          />
        </div>

        <VForm
          v-else
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VAlert
            v-if="activeOrderSummary"
            color="primary"
            variant="tonal"
            class="mb-4"
          >
            <div class="d-flex justify-space-between align-center flex-wrap gap-2 text-body-2">
              <div>
                Tổng đơn: <strong>{{ formatPaymentMoney(activeOrderSummary.total_amount) }}</strong>
                • Đã thu: <strong class="text-success">{{ formatPaymentMoney(activeOrderSummary.paid_amount) }}</strong>
                • Còn phải thu:
                <strong class="text-warning">
                  {{ formatPaymentMoney(Math.max(0, Number(activeOrderSummary.total_amount || 0) - Number(activeOrderSummary.paid_amount || 0))) }}
                </strong>
              </div>
              <VBtn
                v-if="form.transaction_type === 'payment' && !isEdit"
                size="x-small"
                variant="flat"
                color="primary"
                @click="fillRemainingAmount"
              >
                Điền phần còn nợ
              </VBtn>
            </div>
          </VAlert>

          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppAutocomplete
                v-model="form.order_id"
                v-model:search="orderSearch"
                label="Đơn hàng *"
                placeholder="Tìm mã đơn ORD- hoặc tên khách..."
                :items="orderOptions"
                item-title="order_code"
                item-value="id"
                :loading="loadingOrders"
                :disabled="saving || Boolean(presetOrder) || isEdit"
                :rules="[v => !!v || 'Vui lòng chọn đơn hàng']"
                :error-messages="errors.order_id"
                @update:model-value="handleOrderChange"
              >
                <template #item="{ props: itemProps, item }">
                  <VListItem
                    v-bind="itemProps"
                    :subtitle="`${item.raw.customer_name || 'Khách lẻ'} • Còn nợ: ${formatPaymentMoney(item.raw.remaining_amount)}`"
                  />
                </template>
              </AppAutocomplete>
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.shipment_id"
                label="Đợt giao hàng gắn kèm (tùy chọn COD)"
                :placeholder="loadingShipments ? 'Đang tải...' : (shipmentOptions.length ? 'Chọn phiếu giao hàng SHP-...' : 'Không có hoặc không gắn đợt giao')"
                :items="shipmentOptions"
                :item-title="s => `${s.shipment_code}${s.tracking_code ? ` (${s.tracking_code})` : ''}`"
                item-value="id"
                :loading="loadingShipments"
                :disabled="saving"
                :error-messages="errors.shipment_id"
                clearable
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <AppSelect
                v-model="form.transaction_type"
                label="Loại giao dịch *"
                :items="store.options.transaction_types"
                item-title="label"
                item-value="value"
                :disabled="saving"
                :error-messages="errors.transaction_type"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <AppSelect
                v-model="form.method"
                label="Phương thức *"
                :items="store.options.methods"
                item-title="label"
                item-value="value"
                :disabled="saving"
                :error-messages="errors.method"
              />
            </VCol>

            <VCol
              cols="12"
              sm="12"
              md="4"
            >
              <AppSelect
                v-model="form.status"
                label="Trạng thái đối soát"
                :items="store.options.statuses"
                item-title="label"
                item-value="value"
                :disabled="saving"
                :error-messages="errors.status"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model.number="form.amount"
                type="number"
                min="1"
                step="1000"
                label="Số tiền giao dịch (₫) *"
                :rules="[v => Number(v) > 0 || 'Số tiền phải lớn hơn 0']"
                :disabled="saving"
                :error-messages="errors.amount"
              />
              <div class="text-caption text-medium-emphasis mt-1">
                Hiển thị: <strong>{{ formatPaymentMoney(form.amount) }}</strong>
              </div>
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form.reference_code"
                label="Mã giao dịch ngân hàng / Phiếu thu"
                placeholder="VD: FT26350123456"
                :disabled="saving"
                :error-messages="errors.reference_code"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form.paid_at"
                type="datetime-local"
                label="Thời điểm thanh toán"
                :disabled="saving"
                :error-messages="errors.paid_at"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <AppTextarea
                v-model="form.note"
                label="Ghi chú thu/chi"
                rows="2"
                placeholder="VD: Đặt cọc 50%, thu COD đợt 2..."
                :disabled="saving"
                :error-messages="errors.note"
              />
            </VCol>

            <VCol cols="12">
              <MediaAttachmentListField
                v-model="form.receipt_media_ids"
                slot-name="payment.receipts"
                title="Ảnh bill chuyển khoản / Phiếu thu"
                subtitle="Đính kèm ảnh chụp chuyển khoản hoặc chứng từ kế toán"
                folder="payment"
                :disabled="saving"
                :error-messages="errors.receipt_media_ids"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="saving"
          @click="requestClose"
        >
          Hủy bỏ
        </VBtn>
        <VBtn
          type="submit"
          :form="formId"
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          :disabled="loadingDetail"
        >
          {{ isEdit ? 'Lưu thay đổi' : 'Xác nhận lưu' }}
        </VBtn>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
