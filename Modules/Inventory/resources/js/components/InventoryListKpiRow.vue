<!--
  =====================================================================
  CHỨC NĂNG FILE: Hàng thẻ KPI trạng thái tồn kho (`InventoryListKpiRow`).
  =====================================================================
-->
<script setup>
defineProps({
  kpiCards: { type: Array, required: true },
  activeStatus: { type: String, default: 'all' },
})

const emit = defineEmits(['select'])

defineOptions({ name: 'InventoryListKpiRow' })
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
        :color="activeStatus === card.key ? card.color : undefined"
        :variant="activeStatus === card.key ? 'tonal' : 'elevated'"
        class="cursor-pointer"
        @click="emit('select', card.key)"
      >
        <VCardText class="d-flex align-center justify-space-between">
          <div>
            <div class="text-body-2 text-medium-emphasis">
              {{ card.label }}
            </div>
            <div class="text-h5 font-weight-medium mt-1">
              {{ card.value }}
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
