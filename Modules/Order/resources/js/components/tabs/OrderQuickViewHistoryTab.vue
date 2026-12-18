<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Lịch sử đơn hàng trong hộp thoại Xem nhanh (`OrderQuickViewHistoryTab`).
  =====================================================================

  Hiển thị dòng thời gian các mốc sự kiện của đơn hàng, thanh toán và giao hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `events` (Array<Object>).
  - OUTPUT: Render timeline nhật ký sự kiện đơn hàng.
  =====================================================================
-->
<script setup>
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'

defineOptions({ name: 'OrderQuickViewHistoryTab' })

const props = defineProps({
  events: { type: Array, default: () => [] },
})

const { formatDateTime } = useSiteDateFormat()
</script>

<template>
  <div class="order-qv-box pa-4 rounded-lg">
    <VTimeline
      v-if="props.events.length"
      side="end"
      density="compact"
      align="start"
    >
      <VTimelineItem
        v-for="ev in props.events"
        :key="ev.id"
        :dot-color="ev.color"
        size="small"
      >
        <div class="d-flex justify-space-between align-start flex-wrap gap-2">
          <div>
            <div class="font-weight-semibold text-high-emphasis">
              {{ ev.title }}
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ ev.description }}
            </div>
          </div>
          <span class="text-caption text-disabled">
            {{ formatDateTime(ev.timestamp) }}
          </span>
        </div>
      </VTimelineItem>
    </VTimeline>
    <div
      v-else
      class="text-center py-6 text-medium-emphasis"
    >
      Chưa có nhật ký thay đổi cho đơn hàng này.
    </div>
  </div>
</template>
