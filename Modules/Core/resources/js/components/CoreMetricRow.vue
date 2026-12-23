<!--
  =====================================================================
  CHỨC NĂNG FILE: Hàng thẻ thống kê (Metric / KPI Panel) dùng chung cho toàn hệ thống (`CoreMetricRow`).
  =====================================================================

  Thiết kế đồng nhất kiểu thẻ tối giản 3 dòng:
  - Dòng 1: Nhãn chỉ số (`label`)
  - Dòng 2: Con số chính nổi bật (`value`)
  - Dòng 3: Dòng chú thích màu + icon minh họa (`caption`, `icon`, `color`)

  Component thuần presentational (không gọi API trực tiếp). Dữ liệu được truyền
  từ module sử dụng qua prop `cards` (từ `status_counts` của API danh sách,
  Pinia store, hoặc `ReportMetricProviderContract` trên Dashboard tổng).

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT :
  - `cards`: Array<{ key, label, value, caption?, icon?, color?, clickable? }>
  - `activeKey`: khóa thẻ đang được kích hoạt lọc (`string | null`).
  - `sm` / `md`: cấu hình lưới cột (mặc định 4 thẻ / hàng trên desktop).
  - OUTPUT: Emit `'select'` kèm `card.key` khi người dùng bấm vào thẻ có thể lọc.
  =====================================================================
-->
<script setup>
const props = defineProps({
  cards: { type: Array, required: true },
  activeKey: { type: String, default: null },
  sm: { type: [Number, String], default: 6 },
  md: { type: [Number, String], default: 3 },
})

const emit = defineEmits(['select'])

defineOptions({ name: 'CoreMetricRow' })

const ALLOWED_COLORS = new Set(['primary', 'secondary', 'success', 'info', 'warning', 'error'])

function normalizedColor(color) {
  return ALLOWED_COLORS.has(color) ? color : 'primary'
}

function isInteractive(card) {
  return card?.clickable !== false
}

function onCardClick(card) {
  if (!isInteractive(card))
    return

  emit('select', card.key)
}
</script>

<template>
  <VRow class="mb-6">
    <VCol
      v-for="card in props.cards"
      :key="card.key"
      cols="12"
      :sm="props.sm"
      :md="props.md"
    >
      <VCard
        class="core-metric-card h-100"
        :class="[
          isInteractive(card) ? 'cursor-pointer core-metric-card--interactive' : '',
          props.activeKey && props.activeKey === card.key ? `core-metric-card--active border-${normalizedColor(card.color)}` : '',
        ]"
        @click="onCardClick(card)"
      >
        <VCardText class="pa-5">
          <div class="text-body-2 font-weight-medium text-medium-emphasis mb-2">
            {{ card.label }}
          </div>

          <div class="text-h4 font-weight-bold text-high-emphasis mb-2 core-metric-card__value">
            {{ card.value }}
          </div>

          <div
            v-if="card.caption || card.icon"
            class="d-flex align-center gap-1 text-body-2 font-weight-medium"
            :class="`text-${normalizedColor(card.color)}`"
          >
            <span v-if="card.caption">{{ card.caption }}</span>
            <VIcon
              v-if="card.icon"
              :icon="card.icon"
              size="17"
            />
          </div>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>

<style scoped lang="scss">
.core-metric-card {
  border: 1px solid rgba(var(--v-border-color), calc(var(--v-border-opacity) * 0.7));
  border-radius: 12px;
  transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;

  &--interactive:hover {
    border-color: rgba(var(--v-theme-primary), 0.4);
    transform: translateY(-1px);
  }

  &--active {
    box-shadow: 0 2px 10px rgba(var(--v-theme-on-surface), 0.08);
  }
}

.core-metric-card__value {
  line-height: 1.2;
}
</style>
