<!--
  =====================================================================
  CHỨC NĂNG FILE: Card lịch sử các đợt thanh toán / hoàn tiền dùng chung (`PaymentHistoryCard`).
  =====================================================================

  Nhúng vào `OrderEdit.vue` và `CustomerEdit.vue` để hiển thị toàn bộ các
  đợt đặt cọc, thu tiền theo đợt giao, hoàn tiền kèm nút **"Ghi nhận thanh toán"**
  và **"Hoàn tiền"** ngay tại chỗ, tự động đồng bộ `paid_amount` & `payment_status`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadPayments(): gọi `paymentApi.list(...)` với `AbortController`.
  - openCreate(type) / openEdit(item) / openStatusDialog(item) / confirmDelete().
  - handleMutated(): nạp lại bảng và emit `'synced'` + `'has-payments'` lên parent.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `order`, `customerId`, `title`, `subtitle`, `canCreate`.
  - OUTPUT: Bảng lịch sử thanh toán, modal thu/hoàn tiền và emit `'synced'`, `'has-payments'`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import PaymentConfirmDialog from './dialogs/PaymentConfirmDialog.vue'
import PaymentFormDialog from './dialogs/PaymentFormDialog.vue'
import PaymentStatusDialog from './dialogs/PaymentStatusDialog.vue'
import {
  PAYMENT_METHOD_META,
  PAYMENT_STATUS_META,
  PAYMENT_TRANSACTION_TYPE_META,
  formatPaymentMoney,
} from '../data/paymentStaticData'
import { paymentApi } from '../services/paymentApi'
import { usePaymentStore } from '../stores/payment'

defineOptions({ name: 'PaymentHistoryCard' })

const props = defineProps({
  order: { type: Object, default: null },
  customerId: { type: [Number, String], default: null },
  title: { type: String, default: 'Lịch sử các đợt thanh toán' },
  subtitle: { type: String, default: 'Ghi nhận đặt cọc, thu tiền nhiều đợt và tự động cập nhật công nợ' },
  canCreate: { type: Boolean, default: true },
})

const emit = defineEmits(['synced', 'has-payments'])

const snackbar = useSnackbar()
const store = usePaymentStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const payments = ref([])
const summary = ref(null)
const loading = shallowRef(false)
const accessDenied = shallowRef(false)

const formDialog = shallowRef(false)
const statusDialog = shallowRef(false)
const deleteDialog = shallowRef(false)
const targetPayment = ref(null)
const defaultTxType = shallowRef('payment')
const actionBusy = shallowRef(false)

let controller = null

const effectiveOrderId = computed(() => props.order?.id || null)
const effectiveCustomerId = computed(() => props.customerId || props.order?.customer_id || null)

const presetOrderPayload = computed(() => {
  if (!props.order?.id)
    return null

  return {
    id: props.order.id,
    order_code: props.order.order_code,
    customer_id: props.order.customer_id,
    customer_name: props.order.customer_name,
    total_amount: Number(props.order.total_amount || 0),
    paid_amount: Number(props.order.paid_amount || 0),
    remaining_amount: Math.max(0, Number(props.order.total_amount || 0) - Number(props.order.paid_amount || 0)),
  }
})

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách giao dịch thanh toán theo đơn hàng hoặc khách hàng.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `payments`, `summary` và emit `'has-payments'`.
 * =====================================================================
 */
async function loadPayments() {
  if (!effectiveOrderId.value && !effectiveCustomerId.value) {
    payments.value = []
    summary.value = null
    emit('has-payments', false)

    return
  }

  if (controller)
    controller.abort()

  const current = new AbortController()

  controller = current
  loading.value = true
  accessDenied.value = false

  try {
    const res = await paymentApi.list(
      {
        order_id: effectiveOrderId.value || undefined,
        customer_id: effectiveOrderId.value ? undefined : effectiveCustomerId.value,
        itemsPerPage: 50,
      },
      { signal: current.signal },
    )

    payments.value = Array.isArray(res?.items) ? res.items : []
    summary.value = res?.summary_counts || null
    emit('has-payments', payments.value.length > 0)
  } catch (error) {
    if (isAbortError(error))
      return

    if (error?.status === 403)
      accessDenied.value = true

    payments.value = []
    emit('has-payments', false)
  } finally {
    if (controller === current)
      loading.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở modal ghi nhận thanh toán hoặc hoàn tiền mới.
 * =====================================================================
 *
 * INPUT: txType (`'payment'` | `'refund'`).
 * OUTPUT: void.
 * SIDE EFFECT: Thiết lập `defaultTxType` và bật `formDialog`.
 * =====================================================================
 */
function openCreate(txType = 'payment') {
  targetPayment.value = null
  defaultTxType.value = txType
  formDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở modal sửa chi tiết một giao dịch thanh toán.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetPayment` và bật `formDialog`.
 * =====================================================================
 */
function openEdit(item) {
  targetPayment.value = item
  formDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog đối soát trạng thái nhanh cho một giao dịch.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetPayment` và bật `statusDialog`.
 * =====================================================================
 */
function openStatusDialog(item) {
  targetPayment.value = item
  statusDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog xác nhận xóa giao dịch thanh toán.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetPayment` và bật `deleteDialog`.
 * =====================================================================
 */
function openDeleteDialog(item) {
  targetPayment.value = item
  deleteDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Xóa giao dịch thanh toán và thông báo đồng bộ lại dữ liệu cha.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.deletePayment()`, reload lịch sử và emit `'synced'`.
 * =====================================================================
 */
async function confirmDelete() {
  if (!targetPayment.value?.id)
    return

  actionBusy.value = true
  try {
    await store.deletePayment(targetPayment.value.id)
    snackbar.success(`Đã xóa giao dịch ${targetPayment.value.payment_code}`)
    deleteDialog.value = false
    await handleMutated()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    actionBusy.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp lại danh sách giao dịch và báo parent (`OrderEdit`/`CustomerEdit`) cập nhật công nợ.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `loadPayments()` và emit `'synced'`.
 * =====================================================================
 */
async function handleMutated() {
  await loadPayments()
  emit('synced')
}

onMounted(() => {
  ensureSiteDateFormat()
})

watch(
  () => [effectiveOrderId.value, effectiveCustomerId.value],
  () => loadPayments(),
  { immediate: true },
)

onBeforeUnmount(() => {
  if (controller)
    controller.abort()
})
</script>

<template>
  <VCard class="mt-6">
    <VCardItem>
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-cash-register"
          size="20"
          color="primary"
        />
        <span>{{ title }}</span>
      </VCardTitle>
      <VCardSubtitle>{{ subtitle }}</VCardSubtitle>

      <template #append>
        <div class="d-flex align-center gap-2 flex-wrap">
          <VChip
            v-if="summary"
            size="small"
            color="success"
            variant="tonal"
            label
          >
            Thực thu: {{ formatPaymentMoney(summary.net_collected || 0) }}
          </VChip>

          <VBtn
            v-if="canCreate && order && Number(order.paid_amount || 0) > 0"
            size="small"
            variant="tonal"
            color="warning"
            prepend-icon="tabler-arrow-up-right"
            @click="openCreate('refund')"
          >
            Hoàn tiền
          </VBtn>

          <VBtn
            v-if="canCreate"
            size="small"
            variant="flat"
            color="primary"
            prepend-icon="tabler-plus"
            @click="openCreate('payment')"
          >
            Ghi nhận thanh toán
          </VBtn>
        </div>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText
      v-if="loading"
      class="d-flex justify-center py-6"
    >
      <VProgressCircular
        indeterminate
        color="primary"
        size="28"
      />
    </VCardText>

    <VCardText v-else-if="accessDenied">
      <VAlert
        type="info"
        variant="tonal"
      >
        Tài khoản hiện tại chưa được cấp quyền <code>payment.view</code> để xem lịch sử thanh toán.
      </VAlert>
    </VCardText>

    <VCardText
      v-else-if="!payments.length"
      class="text-center py-6 text-medium-emphasis"
    >
      Chưa có giao dịch thanh toán nào được ghi nhận qua sổ thu chi.
    </VCardText>

    <VTable
      v-else
      class="text-no-wrap"
    >
      <thead>
        <tr>
          <th>Mã giao dịch</th>
          <th v-if="!order">
            Đơn hàng
          </th>
          <th>Loại & Phương thức</th>
          <th class="text-end">
            Số tiền
          </th>
          <th>Trạng thái</th>
          <th>Thời gian</th>
          <th class="text-end">
            Thao tác
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="item in payments"
          :key="item.id"
        >
          <td>
            <div class="font-weight-bold text-primary">
              {{ item.payment_code }}
            </div>
            <div
              v-if="item.reference_code"
              class="text-caption text-medium-emphasis"
            >
              Ref: {{ item.reference_code }}
            </div>
            <div
              v-if="item.shipment_code"
              class="text-caption text-info"
            >
              Đợt giao: {{ item.shipment_code }}
            </div>
          </td>
          <td v-if="!order">
            <RouterLink
              v-if="item.order_id"
              :to="{ name: 'admin-order-orders-edit-id', params: { id: item.order_id } }"
              class="font-weight-medium text-primary text-decoration-none"
            >
              {{ item.order_code || `Đơn #${item.order_id}` }}
            </RouterLink>
          </td>
          <td>
            <div class="d-flex align-center gap-2">
              <VChip
                size="x-small"
                variant="tonal"
                :color="PAYMENT_TRANSACTION_TYPE_META[item.transaction_type]?.color || item.transaction_type_color"
                label
              >
                {{ PAYMENT_TRANSACTION_TYPE_META[item.transaction_type]?.label || item.transaction_type_label }}
              </VChip>
              <span class="text-caption text-medium-emphasis">
                {{ PAYMENT_METHOD_META[item.method]?.label || item.method_label }}
              </span>
            </div>
            <div
              v-if="item.note"
              class="text-caption text-medium-emphasis text-truncate"
              style="max-width: 240px;"
            >
              {{ item.note }}
            </div>
          </td>
          <td
            class="text-end font-weight-bold"
            :class="item.transaction_type === 'refund' ? 'text-warning' : 'text-success'"
          >
            {{ item.transaction_type === 'refund' ? '-' : '+' }}{{ formatPaymentMoney(item.amount) }}
          </td>
          <td>
            <VChip
              size="small"
              variant="tonal"
              :color="PAYMENT_STATUS_META[item.status]?.color || item.status_color"
              label
            >
              {{ PAYMENT_STATUS_META[item.status]?.label || item.status_label }}
            </VChip>
          </td>
          <td>
            <span class="text-caption text-medium-emphasis">
              {{ formatDateTime(item.paid_at || item.created_at) }}
            </span>
          </td>
          <td class="text-end">
            <div class="d-flex justify-end gap-1">
              <IconBtn
                size="small"
                color="info"
                title="Đối soát trạng thái"
                @click="openStatusDialog(item)"
              >
                <VIcon icon="tabler-check" />
              </IconBtn>
              <IconBtn
                size="small"
                color="default"
                title="Sửa giao dịch"
                @click="openEdit(item)"
              >
                <VIcon icon="tabler-edit" />
              </IconBtn>
              <IconBtn
                size="small"
                color="error"
                title="Xóa giao dịch"
                @click="openDeleteDialog(item)"
              >
                <VIcon icon="tabler-trash" />
              </IconBtn>
            </div>
          </td>
        </tr>
      </tbody>
    </VTable>

    <PaymentFormDialog
      v-model="formDialog"
      :payment="targetPayment"
      :preset-order="presetOrderPayload"
      :preset-customer-id="effectiveCustomerId"
      :default-transaction-type="defaultTxType"
      @saved="handleMutated"
    />

    <PaymentStatusDialog
      v-model="statusDialog"
      :payment="targetPayment"
      @updated="handleMutated"
    />

    <PaymentConfirmDialog
      v-model="deleteDialog"
      :payment="targetPayment"
      :loading="actionBusy"
      @confirm="confirmDelete"
    />
  </VCard>
</template>
