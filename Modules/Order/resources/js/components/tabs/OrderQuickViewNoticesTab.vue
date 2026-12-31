<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Tin báo khách trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewNoticesTab`).
  =====================================================================

  Bọc `OrderCustomerNoticePanel` theo `order.id` và chuyển tiếp số lượng tin
  chờ gửi lên `OrderQuickViewDialog` để hiển thị badge trên thanh tab.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `order` (Object).
  - OUTPUT: emit `'loaded'` kèm số tin chờ gửi.
  =====================================================================
-->
<script setup>
import OrderCustomerNoticePanel from '../OrderCustomerNoticePanel.vue'

const props = defineProps({
  order: {
    type: Object,
    required: true,
  },
})

const emit = defineEmits(['loaded'])

defineOptions({ name: 'OrderQuickViewNoticesTab' })
</script>

<template>
  <div class="order-qv-box pa-4 rounded-lg">
    <OrderCustomerNoticePanel
      :order-id="props.order?.id || null"
      @loaded="count => emit('loaded', count)"
    />
  </div>
</template>
