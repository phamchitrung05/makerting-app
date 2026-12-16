<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại Phiếu cập nhật trạng thái đơn hàng tổng hợp (`OrderWorkflowStatusDialog`).
  =====================================================================

  Gom toàn bộ vòng đời xử lý đơn hàng về một popup thống nhất:
  - Tiến trình sản xuất 1 chiều: `Đơn mới` -> `Đang xử lý` -> `Hoàn thành`
  (khi hoàn thành đơn ký gửi tự nhập `CustomerStock`, đơn 1 lần mở khóa thu tiền & giao hàng).
  - Xác nhận Thanh toán toàn bộ (`PaymentService`) & Giao hàng (`ShippingService`) độc lập cho đơn giao 1 lần
  (đơn ký gửi ẩn khối thanh toán và xuất hàng vì xử lý ở module riêng).
  - Hủy đơn hàng (kèm lý do hủy, bị khóa sau khi đã `Hoàn thành`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - currentStepIndex / isCompleted / isCancelled / isConsignment / isDelivered / isPaid: trạng thái hiển thị stepper & các nút.
  - advanceProduction(nextStatus): đẩy đơn sang bước sản xuất kế tiếp.
  - handleCollectPayment(): thu hết phần tiền còn lại thông qua API workflow.
  - handleConfirmDelivery(): xác nhận đã giao đơn 1 lần.
  - handleCancelOrder(): hủy đơn hàng kèm kiểm tra lý do.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, prop `order`.
  - OUTPUT: Emit `'updated'` kèm object đơn hàng mới nhất để màn hình gọi đồng bộ lại danh sách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { ORDER_DEFAULT_OPTIONS } from '../../data/orderStaticData'
import { useOrderStore } from '../../stores/order'

const props = defineProps({
  order: { type: Object, default: null },
})

const emit = defineEmits(['updated'])

defineOptions({ name: 'OrderWorkflowStatusDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useOrderStore()
const { formatDateTime } = useSiteDateFormat()

const localOrder = ref(null)
const busyAction = shallowRef('')
const selectedMethod = shallowRef('bank_transfer')
const showCancelConfirm = shallowRef(false)
const cancelReason = shallowRef('')

const PRODUCTION_STEPS = [
  { key: 'pending', label: 'Đơn mới' },
  { key: 'processing', label: 'Đang xử lý' },
  { key: 'completed', label: 'Hoàn thành' },
]

watch(
  () => [isOpen.value, props.order],
  ([open, nextOrder]) => {
    if (!open) {
      showCancelConfirm.value = false
      cancelReason.value = ''

      return
    }

    localOrder.value = nextOrder ? { ...nextOrder } : null
    selectedMethod.value = ['bank_transfer', 'cash'].includes(nextOrder?.payment_method)
      ? nextOrder.payment_method
      : 'bank_transfer'
    showCancelConfirm.value = false
    cancelReason.value = ''
  },
  { immediate: true },
)

const activeOrder = computed(() => localOrder.value || props.order)
const isBusy = computed(() => busyAction.value !== '')
const isCompleted = computed(() => activeOrder.value?.status === 'completed')
const isCancelled = computed(() => activeOrder.value?.status === 'cancelled')
const isConsignment = computed(() => activeOrder.value?.order_type === 'consignment')
const isPaid = computed(() => activeOrder.value?.payment_status === 'paid' || Number(activeOrder.value?.remaining_amount || 0) <= 0)
const isDelivered = computed(() => activeOrder.value?.delivery_status === 'delivered')

const currentStepIndex = computed(() => {
  const st = activeOrder.value?.status
  if (st === 'completed')
    return 2
  if (st === 'processing')
    return 1
  if (st === 'pending')
    return 0

  return -1
})

const paymentMethodItems = computed(() => {
  const allowed = new Set(['bank_transfer', 'cash'])

  const raw = Array.isArray(store.options?.payment_methods) && store.options.payment_methods.length
    ? store.options.payment_methods
    : ORDER_DEFAULT_OPTIONS.payment_methods

  const filtered = raw.filter(m => allowed.has(m?.value))

  return filtered.length ? filtered : ORDER_DEFAULT_OPTIONS.payment_methods
})

/**
 * CHỨC NĂNG: Định dạng tiền không có khoảng trắng (vd `45.000đ`).
 */
function formatCompactMoney(value) {
  const num = Number(value || 0)

  return `${new Intl.NumberFormat('vi-VN').format(Number.isFinite(num) ? num : 0)}đ`
}

/**
 * CHỨC NĂNG: Đóng popup nếu không có tác vụ đang chạy.
 */
function requestClose() {
  if (!isBusy.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Đẩy tiến trình sản xuất sang bước kế tiếp (`pending -> processing -> completed`).
 */
async function advanceProduction(nextStatus) {
  if (!activeOrder.value?.id || isBusy.value)
    return

  busyAction.value = 'production'
  try {
    const updated = await store.updateOrderStatus(activeOrder.value.id, { status: nextStatus })

    localOrder.value = updated
    emit('updated', updated)

    if (nextStatus === 'completed' && updated?.order_type === 'consignment')
      snackbar.success('Đơn ký gửi đã hoàn thành và tự động nhập vào Kho ký gửi.')
    else if (nextStatus === 'completed')
      snackbar.success('Đã hoàn thành sản xuất. Đã mở thu tiền và giao hàng.')
    else
      snackbar.success('Đã chuyển đơn hàng sang trạng thái Đang xử lý.')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    busyAction.value = ''
  }
}

/**
 * CHỨC NĂNG: Xác nhận thu toàn bộ phần tiền còn thiếu qua `OrderWorkflowController`.
 */
async function handleCollectPayment() {
  if (!activeOrder.value?.id || isBusy.value)
    return

  busyAction.value = 'payment'
  try {
    const updated = await store.collectWorkflowPayment(activeOrder.value.id, {
      payment_method: selectedMethod.value || 'bank_transfer',
    })

    localOrder.value = updated
    emit('updated', updated)
    snackbar.success('Đã xác nhận thu toàn bộ tiền đơn hàng.')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    busyAction.value = ''
  }
}

/**
 * CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần (`one_time`).
 */
async function handleConfirmDelivery() {
  if (!activeOrder.value?.id || isBusy.value)
    return

  busyAction.value = 'delivery'
  try {
    const updated = await store.confirmWorkflowDelivery(activeOrder.value.id)

    localOrder.value = updated
    emit('updated', updated)
    snackbar.success('Đã xác nhận giao hàng cho đơn hàng.')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    busyAction.value = ''
  }
}

/**
 * CHỨC NĂNG: Hủy đơn hàng kèm kiểm tra toàn vẹn kho ký gửi từ backend.
 */
async function handleCancelOrder() {
  if (!activeOrder.value?.id || isBusy.value)
    return

  busyAction.value = 'cancel'
  try {
    const updated = await store.updateOrderStatus(activeOrder.value.id, {
      status: 'cancelled',
      cancel_reason: cancelReason.value.trim() || null,
    })

    localOrder.value = updated
    showCancelConfirm.value = false
    emit('updated', updated)
    snackbar.success('Đã hủy đơn hàng.')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    busyAction.value = ''
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="640"
    scrollable
    :persistent="isBusy"
  >
    <AppDialogLayout
      close-label="Đóng phiếu trạng thái đơn hàng"
      :close-disabled="isBusy"
      hide-footer
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <VCardTitle>Cập nhật trạng thái đơn hàng</VCardTitle>
        </VCardItem>
      </template>

      <VCardText v-if="activeOrder">
        <!-- 1. Thông tin tổng quan đơn hàng -->
        <div class="order-wf-box d-flex flex-wrap justify-space-between align-center gap-3 pa-4 rounded-lg mb-4">
          <div>
            <div class="text-subtitle-1 font-weight-semibold text-high-emphasis">
              Đơn hàng #{{ activeOrder.order_code }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ activeOrder.customer_name }} • {{ formatDateTime(activeOrder.created_at) }}
            </div>
          </div>

          <VChip
            color="primary"
            variant="outlined"
            label
            class="font-weight-semibold"
          >
            {{ formatCompactMoney(activeOrder.total_amount) }}
          </VChip>
        </div>

        <!-- 2. Tiến trình sản xuất 3 bước -->
        <div
          class="order-wf-box pa-4 rounded-lg"
          :class="isCancelled || (isConsignment && isCompleted) ? 'mb-0' : 'mb-4'"
        >
          <div class="d-flex justify-space-between align-center gap-2 mb-4">
            <div class="d-flex align-center gap-2">
              <VAvatar
                color="primary"
                variant="tonal"
                size="30"
                rounded="md"
              >
                <VIcon
                  icon="tabler-list-check"
                  size="18"
                />
              </VAvatar>
              <span class="text-subtitle-1 font-weight-medium text-high-emphasis">
                Tiến trình sản xuất hiện tại
              </span>
            </div>

            <VChip
              v-if="isCancelled"
              color="error"
              variant="tonal"
              size="small"
              label
            >
              Đã hủy
            </VChip>
            <VChip
              v-else-if="isConsignment && isCompleted"
              color="primary"
              variant="tonal"
              size="small"
              label
            >
              Đã nhập kho ký gửi
            </VChip>
          </div>

          <div class="order-wf-stepper">
            <div
              v-for="(step, idx) in PRODUCTION_STEPS"
              :key="step.key"
              class="order-wf-step"
            >
              <div
                v-if="idx > 0"
                class="order-wf-step__line"
                :class="{
                  'order-wf-step__line--done': currentStepIndex >= idx,
                  'order-wf-step__line--active': currentStepIndex === idx && !isCompleted,
                }"
              />

              <div class="order-wf-step__node">
                <div
                  class="order-wf-step__circle"
                  :class="{
                    'order-wf-step__circle--active': currentStepIndex === idx && !isCompleted,
                    'order-wf-step__circle--done': currentStepIndex > idx || isCompleted,
                    'order-wf-step__circle--final': idx === 2 && isCompleted,
                  }"
                >
                  <VIcon
                    v-if="currentStepIndex >= idx"
                    :key="`check-${idx}-${currentStepIndex}`"
                    icon="tabler-check"
                    size="16"
                    class="order-wf-step__icon"
                  />
                  <span
                    v-else
                    class="order-wf-step__dot"
                  />
                </div>
                <div
                  class="text-body-2 mt-2 text-center order-wf-step__label"
                  :class="currentStepIndex === idx && !isCompleted ? 'text-primary font-weight-semibold' : (currentStepIndex > idx || isCompleted ? 'text-success font-weight-semibold' : 'text-medium-emphasis')"
                >
                  {{ step.label }}
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- 3. Hành động tiến bước sản xuất -->
        <VBtn
          v-if="activeOrder.status === 'pending'"
          block
          size="large"
          color="primary"
          variant="flat"
          class="mb-4"
          :loading="busyAction === 'production'"
          :disabled="isBusy"
          @click="advanceProduction('processing')"
        >
          Bắt đầu xử lý
        </VBtn>

        <VBtn
          v-else-if="activeOrder.status === 'processing'"
          block
          size="large"
          color="primary"
          variant="flat"
          class="mb-4"
          :loading="busyAction === 'production'"
          :disabled="isBusy"
          @click="advanceProduction('completed')"
        >
          Hoàn thành sản xuất
        </VBtn>

        <!-- 4. Hai khối xác nhận độc lập: Thanh toán & Giao hàng (chỉ hiện với đơn giao 1 lần; đơn ký gửi xử lý ở module riêng) -->
        <div
          v-if="!isConsignment"
          class="order-wf-box pa-4 rounded-lg mb-3"
        >
          <VRow>
            <!-- Thanh toán -->
            <VCol
              cols="12"
              sm="6"
            >
              <div class="text-subtitle-1 font-weight-medium text-high-emphasis mb-1">
                Thanh toán
              </div>
              <div
                class="text-body-2 mb-3"
                :class="isPaid ? 'text-success font-weight-medium' : 'text-medium-emphasis'"
              >
                <template v-if="isPaid">
                  Đã thanh toán đủ ({{ formatCompactMoney(activeOrder.paid_amount) }})
                </template>
                <template v-else>
                  Còn lại: {{ formatCompactMoney(activeOrder.remaining_amount) }}
                </template>
              </div>

              <VBtn
                v-if="isPaid"
                block
                color="success"
                variant="tonal"
                prepend-icon="tabler-check"
                disabled
              >
                Đã thu toàn bộ
              </VBtn>
              <template v-else-if="isCompleted">
                <AppSelect
                  v-model="selectedMethod"
                  :items="paymentMethodItems"
                  item-title="label"
                  item-value="value"
                  class="mb-2"
                  :disabled="isBusy"
                />
                <VBtn
                  block
                  color="primary"
                  variant="flat"
                  :loading="busyAction === 'payment'"
                  :disabled="isBusy"
                  @click="handleCollectPayment"
                >
                  Xác nhận đã thu toàn bộ
                </VBtn>
              </template>
              <VBtn
                v-else
                block
                color="secondary"
                variant="tonal"
                disabled
              >
                Xác nhận đã thu toàn bộ
              </VBtn>
            </VCol>

            <!-- Giao hàng -->
            <VCol
              cols="12"
              sm="6"
            >
              <div class="text-subtitle-1 font-weight-medium text-high-emphasis mb-1">
                Giao hàng
              </div>
              <div
                class="text-body-2 mb-3"
                :class="isDelivered ? 'text-success font-weight-medium' : 'text-medium-emphasis'"
              >
                {{ isDelivered ? 'Đã giao hàng đến khách hàng.' : 'Xác nhận đơn đã giao đến khách hàng.' }}
              </div>

              <VBtn
                v-if="isDelivered"
                block
                color="success"
                variant="tonal"
                prepend-icon="tabler-check"
                disabled
              >
                Đã giao hàng
              </VBtn>
              <VBtn
                v-else-if="isCompleted"
                block
                color="primary"
                variant="flat"
                :loading="busyAction === 'delivery'"
                :disabled="isBusy"
                @click="handleConfirmDelivery"
              >
                Xác nhận đã giao
              </VBtn>
              <VBtn
                v-else
                block
                color="secondary"
                variant="tonal"
                disabled
              >
                Xác nhận đã giao
              </VBtn>
            </VCol>
          </VRow>
        </div>

        <div
          v-if="!isConsignment && !isCompleted && !isCancelled"
          class="text-body-2 font-weight-medium text-medium-emphasis mb-4"
        >
          Hoàn thành sản xuất để mở chức năng thu tiền và giao hàng.
        </div>

        <!-- 5. Khu vực hủy đơn hàng (chỉ hiện khi chưa Hoàn thành & chưa Hủy) -->
        <div
          v-if="!isCompleted && !isCancelled"
          class="order-wf-danger pa-4 rounded-lg"
        >
          <div
            v-if="!showCancelConfirm"
            class="d-flex justify-space-between align-center gap-3 flex-wrap"
          >
            <VBtn
              color="error"
              variant="outlined"
              :disabled="isBusy"
              @click="showCancelConfirm = true"
            >
              Hủy đơn hàng
            </VBtn>
            <span class="text-caption text-medium-emphasis">
              Đơn đã hủy không thể tiếp tục xử lý.
            </span>
          </div>

          <div v-else>
            <AppTextField
              v-model="cancelReason"
              label="Lý do hủy đơn (tùy chọn)"
              placeholder="Ví dụ: Khách đổi quy cách in hoặc hủy lịch..."
              maxlength="255"
              class="mb-3"
              :disabled="isBusy"
            />
            <div class="d-flex gap-2 justify-end">
              <VBtn
                variant="tonal"
                color="secondary"
                :disabled="isBusy"
                @click="showCancelConfirm = false"
              >
                Quay lại
              </VBtn>
              <VBtn
                color="error"
                variant="flat"
                :loading="busyAction === 'cancel'"
                :disabled="isBusy"
                @click="handleCancelOrder"
              >
                Xác nhận hủy đơn
              </VBtn>
            </div>
          </div>
        </div>
      </VCardText>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped lang="scss">
.order-wf-box {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
}

.order-wf-stepper {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
}

.order-wf-step {
  position: relative;
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  align-items: center;
}

.order-wf-step__line {
  position: absolute;
  inset-block-start: 17px;
  inset-inline-start: -50%;
  inline-size: 100%;
  block-size: 3px;
  border-radius: 999px;
  background: rgba(var(--v-border-color), var(--v-border-opacity));
  overflow: hidden;

  &::after {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: rgb(var(--v-theme-success));
    transform: scaleX(0);
    transform-origin: left center;
    transition: transform 0.45s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.35s ease;
  }

  &--done {
    box-shadow: 0 0 10px rgba(var(--v-theme-success), 0.35);

    &::after {
      transform: scaleX(1);
    }
  }

  &--active {
    box-shadow: 0 0 10px rgba(var(--v-theme-primary), 0.4);

    &::after {
      background: linear-gradient(90deg, rgb(var(--v-theme-success)), rgb(var(--v-theme-primary)));
      transform: scaleX(1);
    }
  }
}

.order-wf-step__node {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.order-wf-step__circle {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  inline-size: 38px;
  block-size: 38px;
  border-radius: 50%;
  border: 2px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), var(--v-disabled-opacity));
  transition:
    transform 0.35s cubic-bezier(0.34, 1.56, 0.64, 1),
    background-color 0.3s ease,
    border-color 0.3s ease,
    box-shadow 0.35s ease,
    color 0.3s ease;

  &--active {
    border-color: rgb(var(--v-theme-primary));
    background: rgb(var(--v-theme-primary));
    color: rgb(var(--v-theme-on-primary));
    transform: scale(1.08);
    animation: order-wf-glow-primary 2.2s ease-in-out infinite;

    &::after {
      content: "";
      position: absolute;
      inset: -5px;
      border-radius: 50%;
      border: 2px solid rgba(var(--v-theme-primary), 0.6);
      pointer-events: none;
      animation: order-wf-pulse-ring 2.2s cubic-bezier(0.24, 0, 0.38, 1) infinite;
    }
  }

  &--done {
    border-color: rgb(var(--v-theme-success));
    background: rgb(var(--v-theme-success));
    color: rgb(var(--v-theme-on-success));
    box-shadow:
      0 0 0 4px rgba(var(--v-theme-success), 0.14),
      0 0 12px rgba(var(--v-theme-success), 0.35);
  }

  &--final {
    transform: scale(1.08);
    animation: order-wf-glow-success 2.4s ease-in-out infinite;

    &::after {
      content: "";
      position: absolute;
      inset: -5px;
      border-radius: 50%;
      border: 2px solid rgba(var(--v-theme-success), 0.55);
      pointer-events: none;
      animation: order-wf-pulse-ring 2.4s cubic-bezier(0.24, 0, 0.38, 1) infinite;
    }
  }
}

.order-wf-step__icon {
  animation: order-wf-icon-pop 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
}

.order-wf-step__label {
  transition: color 0.3s ease;
}

.order-wf-step__dot {
  inline-size: 8px;
  block-size: 8px;
  border-radius: 50%;
  background: currentColor;
}

@keyframes order-wf-pulse-ring {
  0% {
    opacity: 0.85;
    transform: scale(0.92);
  }

  70%,
  100% {
    opacity: 0;
    transform: scale(1.38);
  }
}

@keyframes order-wf-glow-primary {
  0%,
  100% {
    box-shadow:
      0 0 0 4px rgba(var(--v-theme-primary), 0.2),
      0 0 14px rgba(var(--v-theme-primary), 0.45);
  }

  50% {
    box-shadow:
      0 0 0 6px rgba(var(--v-theme-primary), 0.3),
      0 0 22px rgba(var(--v-theme-primary), 0.72);
  }
}

@keyframes order-wf-glow-success {
  0%,
  100% {
    box-shadow:
      0 0 0 4px rgba(var(--v-theme-success), 0.2),
      0 0 14px rgba(var(--v-theme-success), 0.45);
  }

  50% {
    box-shadow:
      0 0 0 6px rgba(var(--v-theme-success), 0.3),
      0 0 22px rgba(var(--v-theme-success), 0.72);
  }
}

@keyframes order-wf-icon-pop {
  0% {
    opacity: 0;
    transform: scale(0.5);
  }

  100% {
    opacity: 1;
    transform: scale(1);
  }
}

@media (prefers-reduced-motion: reduce) {
  .order-wf-step__line::after,
  .order-wf-step__circle,
  .order-wf-step__label {
    transition: none;
  }

  .order-wf-step__circle--active,
  .order-wf-step__circle--final,
  .order-wf-step__circle--active::after,
  .order-wf-step__circle--final::after,
  .order-wf-step__icon {
    animation: none;
  }
}

.order-wf-danger {
  border: 1px solid rgba(var(--v-theme-error), 0.35);
  background: rgba(var(--v-theme-error), 0.06);
}
</style>
