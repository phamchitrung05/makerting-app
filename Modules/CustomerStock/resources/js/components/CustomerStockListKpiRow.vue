<!--
  =====================================================================
  CHỨC NĂNG FILE: Hàng 4 thẻ KPI trạng thái lô hàng ký gửi (`CustomerStockListKpiRow`).
  =====================================================================

  Presentational UI tách khỏi `CustomerStockList.vue` giúp người dùng lọc nhanh
  theo trạng thái khi bấm vào từng thẻ KPI.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `kpiCards` (Array), `activeStatus` (String).
  - OUTPUT: Emit `'select'` kèm key trạng thái (`all`, `in_stock`, `partially_delivered`, `depleted`).
  =====================================================================
-->
<script setup>
defineProps({
  kpiCards: { type: Array, default: () => [] },
  activeStatus: { type: String, default: 'all' },
})

const emit = defineEmits(['select'])

defineOptions({ name: 'CustomerStockListKpiRow' })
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
      <VCard
        class="cursor-pointer"
        :class="{ 'border-primary': activeStatus === card.key }"
        @click="emit('select', card.key)"
      >
        <VCardText class="d-flex align-center justify-space-between">
          <div>
            <div class="text-body-2 text-medium-emphasis mb-1">
              {{ card.label }}
            </div>
            <h4 class="text-h4 font-weight-medium">
              {{ card.value }}
            </h4>
          </div>

          <VAvatar
            :color="card.color"
            variant="tonal"
            size="44"
            rounded="lg"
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
