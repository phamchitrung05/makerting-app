<!--
  =====================================================================
  CHỨC NĂNG FILE: Hàng thẻ KPI tổng quan cho màn hình danh sách vận chuyển (`ShippingListKpiRow`).
  =====================================================================

  Hiển thị 5 chỉ số thống kê của tập phiếu giao hàng: Tổng phiếu giao,
  Chờ xuất kho, Đã xuất / Đang giao, Đã giao khách và Tổng cước vận chuyển.

  CÁC HÀM/COMPUTED TRONG FILE:
  - kpiCards: mảng cấu hình 5 thẻ KPI đọc từ `props.summaryCounts`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `summaryCounts` (Object).
  - OUTPUT: Grid thẻ VCard hiển thị chỉ số KPI Vận chuyển.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { formatShippingMoney, formatShippingQty } from '../data/shippingStaticData'

const props = defineProps({
  summaryCounts: {
    type: Object,
    default: () => ({
      all: 0,
      pending: 0,
      delivered: 0,
      total_shipping_fee: 0,
    }),
  },
})

defineOptions({ name: 'ShippingListKpiRow' })

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng phiếu giao',
    value: props.summaryCounts?.all || 0,
    icon: 'tabler-truck-delivery',
    color: 'primary',
    isMoney: false,
  },
  {
    key: 'pending',
    label: 'Chưa giao',
    value: props.summaryCounts?.pending || 0,
    icon: 'tabler-clock',
    color: 'warning',
    isMoney: false,
  },
  {
    key: 'delivered',
    label: 'Đã giao',
    value: props.summaryCounts?.delivered || 0,
    icon: 'tabler-circle-check',
    color: 'success',
    isMoney: false,
  },
  {
    key: 'fee',
    label: 'Tổng cước vận chuyển',
    value: props.summaryCounts?.total_shipping_fee || 0,
    icon: 'tabler-receipt',
    color: 'secondary',
    isMoney: true,
  },
])
</script>

<template>
  <VRow class="mb-6">
    <VCol
      v-for="card in kpiCards"
      :key="card.key"
      cols="12"
      sm="6"
      md="3"
    >
      <VCard>
        <VCardText class="d-flex align-center justify-space-between">
          <div>
            <div class="text-body-2 text-medium-emphasis">
              {{ card.label }}
            </div>
            <div class="text-h5 font-weight-medium mt-1">
              {{ card.isMoney ? formatShippingMoney(card.value) : formatShippingQty(card.value) }}
            </div>
          </div>
          <VAvatar
            :color="card.color"
            variant="tonal"
            rounded
            size="42"
          >
            <VIcon :icon="card.icon" />
          </VAvatar>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
