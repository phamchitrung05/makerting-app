<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối tiến trình sản xuất 3 bước có hiệu ứng phát sáng (`OrderWorkflowStepper`).
  =====================================================================

  Tách từ `OrderWorkflowStatusDialog` để giữ hộp thoại điều phối workflow gọn nhẹ.
  Hiển thị 3 bước (`Đơn mới` -> `Đang xử lý` -> `Hoàn thành`) cùng trạng thái hủy
  hoặc nhập kho ký gửi tương ứng.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - currentStepIndex / isCompleted / isCancelled / isConsignment: tính trạng thái sáng của từng bước.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `order` (Object).
  - OUTPUT: Render thanh tiến trình sản xuất 3 bước.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import OrderStatusChip from './OrderStatusChip.vue'

defineOptions({ name: 'OrderWorkflowStepper' })

const props = defineProps({
  order: { type: Object, required: true },
})

const PRODUCTION_STEPS = [
  { key: 'pending', label: 'Đơn mới' },
  { key: 'processing', label: 'Đang xử lý' },
  { key: 'completed', label: 'Hoàn thành' },
]

const isDraft = computed(() => props.order?.status === 'draft')
const isCompleted = computed(() => props.order?.status === 'completed')
const isCancelled = computed(() => props.order?.status === 'cancelled')
const isConsignment = computed(() => props.order?.order_type === 'consignment')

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
</script>

<template>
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

      <OrderStatusChip
        v-if="isDraft"
        color="secondary"
        size="small"
        icon="tabler-file-pencil"
        label="Đơn nháp"
      />
      <OrderStatusChip
        v-else-if="isCancelled"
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
</style>
