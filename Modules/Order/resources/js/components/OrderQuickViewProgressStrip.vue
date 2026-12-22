<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối tiến trình xử lý 3 bước & tóm tắt Giao hàng / Thanh toán (`OrderQuickViewProgressStrip`).
  =====================================================================

  Tách từ `OrderQuickViewDialog` để giữ hộp thoại xem nhanh gọn nhẹ dưới 400 dòng.
  Hiển thị thanh stepper 3 công đoạn (Đơn mới -> Đang xử lý -> Hoàn thành)
  kèm hiệu ứng phát sáng theo công đoạn và thẻ tóm tắt Giao hàng / Thanh toán.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - currentStepIndex: xác định chỉ số công đoạn hiện tại.
  - stepSubLabel(idx): nhãn phụ trạng thái từng bước stepper.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `order`.
  - OUTPUT: Render dải tiến trình & trạng thái giao hàng / thanh toán.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import OrderStatusChip from './OrderStatusChip.vue'

defineOptions({ name: 'OrderQuickViewProgressStrip' })

const props = defineProps({
  order: { type: Object, required: true },
})

const PRODUCTION_STEPS = [
  {
    key: 'pending',
    label: 'Đơn mới',
    rgb: '255, 159, 67',
    prevRgb: '255, 159, 67',
    textClass: 'text-warning font-weight-semibold',
  },
  {
    key: 'processing',
    label: 'Đang xử lý',
    rgb: '59, 130, 246',
    prevRgb: '255, 159, 67',
    textClass: 'order-qv-step__label--blue font-weight-semibold',
  },
  {
    key: 'completed',
    label: 'Hoàn thành',
    rgb: '40, 199, 111',
    prevRgb: '59, 130, 246',
    textClass: 'text-success font-weight-semibold',
  },
]

const isCompleted = computed(() => props.order?.status === 'completed')
const isCancelled = computed(() => props.order?.status === 'cancelled')
const isConsignment = computed(() => props.order?.order_type === 'consignment')
const isDelivered = computed(() => props.order?.delivery_status === 'delivered')
const isPaid = computed(() => props.order?.payment_status === 'paid')

const currentStepIndex = computed(() => {
  const st = props.order?.status
  if (st === 'completed')
    return 2
  if (st === 'processing')
    return 1
  if (st === 'pending')
    return 0

  return -1
})

const deliveryTextClass = computed(() => {
  const color = props.order?.delivery_status_color || 'warning'
  if (color === 'secondary')
    return 'text-warning font-weight-semibold'

  return `text-${color} font-weight-semibold`
})

const paymentTextClass = computed(() => {
  const st = props.order?.payment_status
  if (st === 'paid')
    return 'text-success font-weight-semibold'
  if (st === 'partial')
    return 'text-warning font-weight-semibold'

  return 'text-error font-weight-semibold'
})

/**
 * CHỨC NĂNG: Trả về mô tả trạng thái phụ dưới từng bước stepper.
 * INPUT: idx (number). OUTPUT: string.
 */
function stepSubLabel(idx) {
  if (isCancelled.value)
    return 'Đã hủy'
  if (currentStepIndex.value > idx || (idx === 2 && isCompleted.value))
    return 'Đã hoàn thành'
  if (currentStepIndex.value === idx)
    return 'Đang thực hiện'

  return 'Chưa thực hiện'
}
</script>

<template>
  <VRow class="mb-5 flex-grow-0 flex-shrink-0">
    <VCol
      cols="12"
      md="7"
    >
      <div class="order-qv-box order-qv-card--primary pa-5 rounded-lg h-100">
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
            <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
              Tiến trình xử lý đơn hàng
            </span>
          </div>

          <OrderStatusChip
            v-if="isCancelled"
            color="error"
            muted
            size="small"
            icon="tabler-circle-x"
            label="Đã hủy"
          />
          <OrderStatusChip
            v-else-if="isConsignment && isCompleted"
            color="primary"
            size="small"
            icon="tabler-packages"
            label="Đã nhập kho ký gửi"
          />
        </div>

        <div class="order-qv-stepper">
          <div
            v-for="(step, idx) in PRODUCTION_STEPS"
            :key="step.key"
            class="order-qv-step"
            :style="{
              '--qv-orb-rgb': step.rgb,
              '--qv-prev-rgb': step.prevRgb,
            }"
          >
            <div
              v-if="idx > 0"
              class="order-qv-step__line"
              :class="{ 'order-qv-step__line--lit': currentStepIndex >= idx }"
            />

            <div class="order-qv-step__node">
              <div
                class="order-qv-step__circle"
                :class="{
                  'order-qv-step__circle--lit': currentStepIndex >= idx,
                  'order-qv-step__circle--pulse': (currentStepIndex === idx && !isCompleted) || (idx === 2 && isCompleted),
                }"
              >
                <VIcon
                  v-if="currentStepIndex >= idx"
                  icon="tabler-check"
                  size="16"
                />
                <span
                  v-else
                  class="order-qv-step__dot"
                />
              </div>
              <div
                class="text-body-2 mt-2 text-center"
                :class="currentStepIndex >= idx ? step.textClass : 'text-medium-emphasis font-weight-medium'"
              >
                {{ step.label }}
              </div>
              <div class="text-caption text-disabled text-center">
                {{ stepSubLabel(idx) }}
              </div>
            </div>
          </div>
        </div>
      </div>
    </VCol>

    <VCol
      cols="12"
      md="5"
    >
      <div class="order-qv-delivery-box pa-5 rounded-lg h-100 d-flex flex-column justify-space-between">
        <div class="d-flex align-center gap-2 mb-3">
          <VAvatar
            color="success"
            variant="tonal"
            size="30"
            rounded="md"
          >
            <VIcon
              icon="tabler-wallet"
              size="18"
            />
          </VAvatar>
          <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
            Giao hàng và thanh toán
          </span>
        </div>

        <VRow class="align-center my-auto">
          <VCol cols="6">
            <div class="d-flex align-center gap-3">
              <div
                class="order-qv-status-orb"
                :class="{ 'order-qv-status-orb--lit': isDelivered }"
                style="--qv-orb-rgb: 0, 186, 209;"
              >
                <VAvatar
                  :color="isDelivered ? 'info' : 'secondary'"
                  :variant="isDelivered ? 'flat' : 'tonal'"
                  size="44"
                >
                  <VIcon
                    icon="tabler-truck"
                    size="22"
                  />
                </VAvatar>
              </div>
              <div>
                <div class="text-body-1 font-weight-semibold text-high-emphasis">
                  Giao hàng
                </div>
                <div
                  class="text-body-2 font-weight-medium"
                  :class="isDelivered ? 'text-info font-weight-semibold' : deliveryTextClass"
                >
                  {{ props.order.delivery_status_label || 'Chưa giao' }}
                </div>
              </div>
            </div>
          </VCol>

          <VCol cols="6">
            <div class="d-flex align-center gap-3">
              <div
                class="order-qv-status-orb"
                :class="{ 'order-qv-status-orb--lit': isPaid }"
                style="--qv-orb-rgb: 115, 103, 240;"
              >
                <VAvatar
                  :color="isPaid ? 'primary' : (props.order.payment_status === 'partial' ? 'warning' : 'error')"
                  :variant="isPaid ? 'flat' : 'tonal'"
                  size="44"
                >
                  <VIcon
                    icon="tabler-credit-card"
                    size="22"
                  />
                </VAvatar>
              </div>
              <div>
                <div class="text-body-1 font-weight-semibold text-high-emphasis">
                  Thanh toán
                </div>
                <div
                  class="text-body-2 font-weight-medium"
                  :class="isPaid ? 'text-primary font-weight-semibold' : paymentTextClass"
                >
                  {{ props.order.payment_status_label || 'Chưa thanh toán' }}
                </div>
              </div>
            </div>
          </VCol>
        </VRow>
      </div>
    </VCol>
  </VRow>
</template>

<style scoped lang="scss">
.order-qv-delivery-box {
  border: 1px solid rgba(var(--v-theme-success), 0.45);
  border-block-start: 3px solid rgb(var(--v-theme-success));
  background: linear-gradient(180deg, rgba(var(--v-theme-success), 0.055) 0%, rgb(var(--v-theme-surface)) 55%);
  box-shadow: 0 2px 10px rgba(var(--v-theme-success), 0.06);
}

.order-qv-stepper {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
}

.order-qv-step {
  position: relative;
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  align-items: center;
}

.order-qv-step__line {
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
    background: linear-gradient(90deg, rgb(var(--qv-prev-rgb)), rgb(var(--qv-orb-rgb)));
    transform: scaleX(0);
    transform-origin: left center;
    transition: transform 0.45s cubic-bezier(0.22, 1, 0.36, 1);
  }

  &--lit {
    box-shadow: 0 0 10px rgba(var(--qv-orb-rgb), 0.35);

    &::after {
      transform: scaleX(1);
    }
  }
}

.order-qv-step__node {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.order-qv-step__label--blue {
  color: rgb(59, 130, 246);
}

.order-qv-step__circle {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  inline-size: 36px;
  block-size: 36px;
  border-radius: 50%;
  border: 2px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), var(--v-disabled-opacity));
  transition: transform 0.35s ease, background-color 0.3s ease, border-color 0.3s ease, box-shadow 0.35s ease;

  &--lit {
    border-color: rgb(var(--qv-orb-rgb));
    background: rgb(var(--qv-orb-rgb));
    color: #fff;
    box-shadow:
      0 0 0 4px rgba(var(--qv-orb-rgb), 0.16),
      0 0 12px rgba(var(--qv-orb-rgb), 0.4);
  }

  &--pulse {
    transform: scale(1.08);
    animation: order-qv-glow-orb 2.2s ease-in-out infinite;

    &::after {
      content: "";
      position: absolute;
      inset: -5px;
      border-radius: 50%;
      border: 2px solid rgba(var(--qv-orb-rgb), 0.6);
      pointer-events: none;
      animation: order-qv-pulse-ring 2.2s cubic-bezier(0.24, 0, 0.38, 1) infinite;
    }
  }
}

.order-qv-step__dot {
  inline-size: 8px;
  block-size: 8px;
  border-radius: 50%;
  background: currentColor;
}

.order-qv-status-orb {
  position: relative;
  display: inline-flex;
  flex-shrink: 0;
  border-radius: 50%;
  transition: transform 0.3s ease, box-shadow 0.35s ease;

  &--lit {
    transform: scale(1.06);
    animation: order-qv-glow-orb 2.4s ease-in-out infinite;

    &::after {
      content: "";
      position: absolute;
      inset: -5px;
      border-radius: 50%;
      border: 2px solid rgba(var(--qv-orb-rgb), 0.58);
      pointer-events: none;
      animation: order-qv-pulse-ring 2.4s cubic-bezier(0.24, 0, 0.38, 1) infinite;
    }
  }
}

@keyframes order-qv-pulse-ring {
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

@keyframes order-qv-glow-orb {
  0%,
  100% {
    box-shadow:
      0 0 0 4px rgba(var(--qv-orb-rgb), 0.22),
      0 0 14px rgba(var(--qv-orb-rgb), 0.45);
  }

  50% {
    box-shadow:
      0 0 0 6px rgba(var(--qv-orb-rgb), 0.32),
      0 0 22px rgba(var(--qv-orb-rgb), 0.72);
  }
}

@media (prefers-reduced-motion: reduce) {
  .order-qv-step__line::after,
  .order-qv-step__circle {
    transition: none;
  }

  .order-qv-step__circle--pulse,
  .order-qv-step__circle--pulse::after,
  .order-qv-status-orb--lit,
  .order-qv-status-orb--lit::after {
    animation: none;
  }
}
</style>
