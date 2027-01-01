<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiển thị dải chấm màu của bảng trong kho hoặc bản phối.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: colors lọc mã hợp lệ và bỏ trùng.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Danh sách mã màu → dải có nhãn, không phát sự kiện.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  hexes: { type: Array, default: () => [] },
})

const colors = computed(() => [...new Set(props.hexes.filter(hex => /^#[a-f\d]{6}$/i.test(hex)))])
</script>

<template>
  <span
    v-if="colors.length"
    role="img"
    :aria-label="`Bảng màu gồm ${colors.join(', ')}`"
    class="d-inline-flex flex-wrap align-center gap-1"
  >
    <span
      v-for="hex in colors"
      :key="hex"
      class="visual-palette-dot rounded-circle border"
      :title="hex"
      :style="{ backgroundColor: hex }"
    />
  </span>
</template>

<style scoped>
.visual-palette-dot {
  inline-size: 1rem;
  block-size: 1rem;
}
</style>
