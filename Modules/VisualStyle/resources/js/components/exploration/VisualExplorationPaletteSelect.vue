<!--
  =====================================================================
  CHỨC NĂNG FILE: Chọn bảng màu cố định hoặc để hệ thống thử theo yêu cầu.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: onMounted nạp danh sách qua store.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Mã bảng, cờ khách nêu màu → cập nhật mã qua v-model.
  =====================================================================
-->
<script setup>
import { onMounted } from 'vue'
import { useVisualExplorationStore } from '../../stores/visualExploration'
import VisualPaletteDots from '../VisualPaletteDots.vue'

defineProps({
  customerColors: Boolean,
})

const selected = defineModel({ type: Number, default: null })
const store = useVisualExplorationStore()

onMounted(() => store.loadPalettes())
</script>

<template>
  <AppAutocomplete
    v-model="selected"
    :items="store.palettes"
    :loading="store.loadingPalettes"
    :hint="customerColors ? 'Màu khách yêu cầu sẽ được ưu tiên.' : 'Để trống để hệ thống tự thử bảng màu.'"
    persistent-hint
    label="Bảng màu (tùy chọn)"
    placeholder="Tự động"
    clearable
    :no-data-text="store.paletteError || 'Không tìm thấy bảng màu phù hợp.'"
  >
    <template #item="{ props, item }">
      <VListItem
        v-bind="props"
        role="option"
      >
        <template #title>
          <div class="d-flex flex-wrap align-center gap-2">
            <VisualPaletteDots :hexes="item.raw.hexes" />
            <span class="text-truncate">{{ item.title }}</span>
          </div>
        </template>
      </VListItem>
    </template>
    <template #selection="{ item }">
      <span class="d-flex align-center gap-2 overflow-hidden">
        <VisualPaletteDots :hexes="item.raw.hexes" />
        <span class="text-truncate">{{ item.title }}</span>
      </span>
    </template>
  </AppAutocomplete>
</template>
