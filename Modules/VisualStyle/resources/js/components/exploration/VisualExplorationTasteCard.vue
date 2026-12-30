<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ hiển thị gu thiết kế đã nhớ của khách hàng
  (`VisualExplorationTasteCard`): loại ấn phẩm, số lần chốt và ô màu.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'

const props = defineProps({
  profile: { type: Object, default: null },
  loading: { type: Boolean, default: false },
})

const designTypes = computed(() => (Array.isArray(props.profile?.design_types) ? props.profile.design_types : []))
const hasHistory = computed(() => Boolean(props.profile && (Number(props.profile.selection_count) > 0 || designTypes.value.length > 0)))
</script>

<template>
  <VCard>
    <VCardItem
      prepend-icon="tabler-palette"
      title="Gu đã nhớ của khách"
      :subtitle="hasHistory ? `Đã chốt ${profile.selection_count || 0} lần` : undefined"
    />
    <VDivider />
    <VCardText>
      <div
        v-if="loading"
        class="d-flex align-center gap-2 text-body-2 text-medium-emphasis"
      >
        <VProgressCircular
          indeterminate
          size="18"
          width="2"
          color="primary"
        />
        <span>Đang tải gu của khách...</span>
      </div>
      <div
        v-else-if="!hasHistory"
        class="text-body-2 text-medium-emphasis"
      >
        Khách chưa chốt mẫu nào trên hệ thống.
      </div>
      <div
        v-else
        class="d-flex flex-column gap-3"
      >
        <div
          v-if="profile.summary"
          class="text-body-2"
        >
          {{ profile.summary }}
        </div>
        <div
          v-for="item in designTypes"
          :key="item.design_type || item.label"
          class="pa-3 rounded border d-flex flex-column gap-2"
        >
          <div class="d-flex align-center justify-space-between gap-2">
            <span class="text-body-2 font-weight-medium">{{ item.label || item.design_type }}</span>
            <VChip
              size="small"
              variant="tonal"
              color="primary"
            >
              {{ item.count }} lần chốt
            </VChip>
          </div>
          <div
            v-if="Array.isArray(item.palette) && item.palette.length"
            class="d-flex flex-wrap gap-1"
          >
            <span
              v-for="(hex, idx) in item.palette"
              :key="`${hex}-${idx}`"
              class="exploration-taste-swatch rounded border"
              :style="{ backgroundColor: hex }"
              :title="hex"
            />
          </div>
        </div>
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped>
.exploration-taste-swatch { display: inline-block; width: 20px; height: 20px; }
</style>
