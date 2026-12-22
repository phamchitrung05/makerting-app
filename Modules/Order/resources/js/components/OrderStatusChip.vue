<!--
  =====================================================================
  CHỨC NĂNG FILE: Chip trạng thái độ tương phản cao dùng chung cho module Order (`OrderStatusChip`).
  =====================================================================

  Thay thế `VChip variant="tonal"` mặc định của Vuexy (vốn bị chữ sáng trên nền
  pastel nhạt, khó đọc ở các màu `warning`, `info`, `success`, `secondary`)
  bằng bảng màu tương phản cao đạt chuẩn WCAG AA/AAA cho cả Light & Dark mode.

  CÁC PROPS:
  - color: `'primary' | 'secondary' | 'success' | 'info' | 'warning' | 'error'` (mặc định `'secondary'`).
  - size : `'x-small' | 'small' | 'default'` (mặc định `'small'`).
  - icon : tên icon Tabler tùy chọn (ví dụ `'tabler-clock'`).
  - dot  : hiển thị chấm màu nhận diện phía trước nhãn khi không dùng icon.
  - label: nhãn hiển thị (có thể truyền qua slot mặc định).
  - muted: chuyển sang tông trắng đen / xám trung tính (dùng cho đơn đã hủy).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `color`, `size`, `icon`, `dot`, `label` hoặc default slot.
  - OUTPUT: Render `<VChip>` sắc nét, dễ đọc trên cả nền sáng và nền tối.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  color: { type: String, default: 'secondary' },
  size: { type: String, default: 'small' },
  icon: { type: String, default: '' },
  dot: { type: Boolean, default: false },
  label: { type: String, default: '' },
  muted: { type: Boolean, default: false },
})

defineOptions({ name: 'OrderStatusChip' })

const VALID_TONES = new Set(['primary', 'secondary', 'success', 'info', 'warning', 'error'])

const tone = computed(() => (VALID_TONES.has(props.color) ? props.color : 'secondary'))
const iconSize = computed(() => (props.size === 'x-small' ? 12 : 14))
</script>

<template>
  <VChip
    :size="props.size"
    variant="flat"
    label
    class="order-status-chip"
    :class="[
      `order-status-chip--${tone}`,
      `order-status-chip--${props.size}`,
      { 'order-status-chip--muted': props.muted },
    ]"
  >
    <VIcon
      v-if="props.icon"
      :icon="props.icon"
      :size="iconSize"
      class="order-status-chip__icon"
    />
    <span
      v-else-if="props.dot"
      class="order-status-chip__dot"
      aria-hidden="true"
    />
    <slot>{{ props.label }}</slot>
  </VChip>
</template>

<style scoped lang="scss">
.v-chip.order-status-chip {
  --order-chip-bg: #f1f5f9;
  --order-chip-border: #cbd5e1;
  --order-chip-text: #1e293b;
  --order-chip-dot: #475569;

  background-color: var(--order-chip-bg) !important;
  border: 1px solid var(--order-chip-border) !important;
  color: var(--order-chip-text) !important;
  border-radius: 6px;
  font-weight: 600;
  letter-spacing: 0.01em;
  line-height: 1;
  vertical-align: middle;

  :deep(.v-chip__underlay) {
    display: none;
  }

  :deep(.v-chip__content) {
    align-items: center;
    gap: 5px;
    color: var(--order-chip-text) !important;
  }

  :deep(.v-icon) {
    color: var(--order-chip-dot) !important;
    block-size: auto;
    inline-size: auto;
  }
}

.v-chip.order-status-chip--x-small {
  --v-chip-height: 21px;

  font-size: 11.5px;
  padding-inline: 7px;
}

.v-chip.order-status-chip--small {
  --v-chip-height: 25px;

  font-size: 12.5px;
  padding-inline: 9px;
}

.v-chip.order-status-chip--default {
  --v-chip-height: 28px;

  font-size: 13px;
  padding-inline: 11px;
}

.order-status-chip__icon {
  flex-shrink: 0;
}

.order-status-chip__dot {
  flex-shrink: 0;
  inline-size: 6px;
  block-size: 6px;
  border-radius: 999px;
  background-color: var(--order-chip-dot);
}

/* Light mode: nền rgba opacity đồng bộ phong cách Vuexy + chữ đậm tương phản rõ */
.v-chip.order-status-chip--warning {
  --order-chip-bg: rgba(245, 158, 11, 0.14);
  --order-chip-border: rgba(245, 158, 11, 0.24);
  --order-chip-text: #92400e;
  --order-chip-dot: #d97706;
}

.v-chip.order-status-chip--info {
  --order-chip-bg: rgba(0, 186, 209, 0.14);
  --order-chip-border: rgba(0, 186, 209, 0.26);
  --order-chip-text: #075985;
  --order-chip-dot: #0284c7;
}

.v-chip.order-status-chip--success {
  --order-chip-bg: rgba(40, 199, 111, 0.14);
  --order-chip-border: rgba(40, 199, 111, 0.26);
  --order-chip-text: #166534;
  --order-chip-dot: #16a34a;
}

.v-chip.order-status-chip--error {
  --order-chip-bg: rgba(255, 76, 81, 0.13);
  --order-chip-border: rgba(255, 76, 81, 0.24);
  --order-chip-text: #991b1b;
  --order-chip-dot: #dc2626;
}

.v-chip.order-status-chip--primary {
  --order-chip-bg: rgba(var(--v-theme-primary), 0.13);
  --order-chip-border: rgba(var(--v-theme-primary), 0.24);
  --order-chip-text: #4338ca;
  --order-chip-dot: rgb(var(--v-theme-primary));
}

.v-chip.order-status-chip--secondary {
  --order-chip-bg: rgba(128, 131, 144, 0.14);
  --order-chip-border: rgba(128, 131, 144, 0.24);
  --order-chip-text: #334155;
  --order-chip-dot: #64748b;
}

/* Dark mode: nền tint trong suốt dịu mắt + viền mảnh + chữ sáng rõ nét */
:global(.v-theme--dark) .v-chip.order-status-chip--warning {
  --order-chip-bg: rgba(255, 159, 67, 0.16);
  --order-chip-border: rgba(255, 159, 67, 0.28);
  --order-chip-text: #fde68a;
  --order-chip-dot: #fbbf24;
}

:global(.v-theme--dark) .v-chip.order-status-chip--info {
  --order-chip-bg: rgba(0, 186, 209, 0.16);
  --order-chip-border: rgba(0, 186, 209, 0.28);
  --order-chip-text: #bae6fd;
  --order-chip-dot: #38bdf8;
}

:global(.v-theme--dark) .v-chip.order-status-chip--success {
  --order-chip-bg: rgba(40, 199, 111, 0.16);
  --order-chip-border: rgba(40, 199, 111, 0.28);
  --order-chip-text: #bbf7d0;
  --order-chip-dot: #4ade80;
}

:global(.v-theme--dark) .v-chip.order-status-chip--error {
  --order-chip-bg: rgba(255, 76, 81, 0.16);
  --order-chip-border: rgba(255, 76, 81, 0.28);
  --order-chip-text: #fecaca;
  --order-chip-dot: #f87171;
}

:global(.v-theme--dark) .v-chip.order-status-chip--primary {
  --order-chip-bg: rgba(var(--v-theme-primary), 0.18);
  --order-chip-border: rgba(var(--v-theme-primary), 0.32);
  --order-chip-text: #ddd6fe;
  --order-chip-dot: #a78bfa;
}

:global(.v-theme--dark) .v-chip.order-status-chip--secondary {
  --order-chip-bg: rgba(148, 163, 184, 0.16);
  --order-chip-border: rgba(148, 163, 184, 0.28);
  --order-chip-text: #e2e8f0;
  --order-chip-dot: #94a3b8;
}

/* Chế độ trắng đen cho đơn hàng đã hủy */
.v-chip.order-status-chip.order-status-chip--muted {
  --order-chip-bg: rgba(15, 23, 42, 0.06);
  --order-chip-border: rgba(15, 23, 42, 0.22);
  --order-chip-text: #475569;
  --order-chip-dot: #64748b;

  filter: grayscale(1);
}

:global(.v-theme--dark) .v-chip.order-status-chip.order-status-chip--muted {
  --order-chip-bg: rgba(255, 255, 255, 0.07);
  --order-chip-border: rgba(255, 255, 255, 0.22);
  --order-chip-text: #cbd5e1;
  --order-chip-dot: #94a3b8;
}
</style>
