<!--
  =====================================================================
  CHỨC NĂNG FILE: Hàng thẻ KPI thực thu, hoàn tiền & công nợ (`PaymentListKpiRow`).
  =====================================================================

  Presentational UI tách khỏi `PaymentList.vue` theo chuẩn `FRONTEND-FOLDER-NAMING-STANDARD`
  và thang đo Typography/Card của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `kpiCards` (Array).
  - OUTPUT: Render hàng 5 thẻ KPI responsive.
  =====================================================================
-->
<script setup>
import { formatPaymentMoney } from '../data/paymentStaticData'

defineProps({
  kpiCards: { type: Array, default: () => [] },
})

defineOptions({ name: 'PaymentListKpiRow' })

function formatMetricValue(card) {
  return card.isMoney
    ? formatPaymentMoney(card.value)
    : new Intl.NumberFormat('vi-VN').format(card.value || 0)
}
</script>

<template>
  <VRow class="mb-6">
    <VCol
      v-for="card in kpiCards"
      :key="card.key"
      cols="12"
      sm="6"
      md
    >
      <VCard>
        <VCardText class="d-flex align-center justify-space-between">
          <div>
            <div class="text-body-2 text-medium-emphasis mb-1">
              {{ card.label }}
            </div>
            <h5 class="text-h5 font-weight-medium">
              {{ formatMetricValue(card) }}
            </h5>
          </div>
          <VAvatar
            :color="card.color"
            variant="tonal"
            rounded="lg"
            size="44"
          >
            <VIcon
              :icon="card.icon"
              size="24"
            />
          </VAvatar>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
