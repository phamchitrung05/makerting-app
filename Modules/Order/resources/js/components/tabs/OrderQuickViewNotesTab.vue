<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Ghi chú trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewNotesTab`).
  =====================================================================

  Hiển thị ghi chú đơn hàng, ghi chú nội bộ và lý do hủy đơn (nếu có).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `order` (Object).
  - OUTPUT: Render các thẻ ghi chú của đơn hàng.
  =====================================================================
-->
<script setup>
defineOptions({ name: 'OrderQuickViewNotesTab' })

const props = defineProps({
  order: { type: Object, required: true },
})
</script>

<template>
  <VRow>
    <VCol
      cols="12"
      md="6"
    >
      <div class="order-qv-box pa-4 rounded-lg h-100">
        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
          Ghi chú đơn hàng
        </div>
        <div class="text-body-2 text-medium-emphasis">
          {{ props.order.note || 'Không có ghi chú đơn hàng.' }}
        </div>
      </div>
    </VCol>
    <VCol
      cols="12"
      md="6"
    >
      <div class="order-qv-box pa-4 rounded-lg h-100">
        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
          Ghi chú nội bộ
        </div>
        <div class="text-body-2 text-medium-emphasis">
          {{ props.order.internal_note || 'Không có ghi chú nội bộ.' }}
        </div>
      </div>
    </VCol>
    <VCol
      v-if="props.order.cancel_reason"
      cols="12"
    >
      <div class="order-qv-box pa-4 rounded-lg">
        <div class="text-subtitle-2 font-weight-semibold text-error mb-1">
          Lý do hủy đơn hàng
        </div>
        <div class="text-body-2 text-medium-emphasis">
          {{ props.order.cancel_reason }}
        </div>
      </div>
    </VCol>
  </VRow>
</template>
