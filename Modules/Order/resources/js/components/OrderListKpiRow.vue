<!--
  =====================================================================
  CHỨC NĂNG FILE: Hàng thẻ KPI đếm đơn hàng theo trạng thái cho `OrderList`.
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (presentational component thuần nhận `cards` & `activeKey`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `cards`, `activeKey`.
  - OUTPUT: Emit `'select'` kèm khóa trạng thái khi người dùng bấm thẻ KPI.
  =====================================================================
-->
<script setup>
const props = defineProps({
  cards: { type: Array, required: true },
  activeKey: { type: String, default: 'all' },
})

const emit = defineEmits(['select'])

defineOptions({ name: 'OrderListKpiRow' })
</script>

<template>
  <VRow class="mb-6">
    <VCol
      v-for="card in props.cards"
      :key="card.key"
      cols="12"
      sm="6"
      md="3"
    >
      <VCard
        class="cursor-pointer"
        :class="{ 'border-primary': props.activeKey === card.key }"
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
