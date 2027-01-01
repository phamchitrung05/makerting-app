<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiện dải màu theo tỷ lệ trong khung ảnh hoặc theo chiều rộng tự nhiên.
  =====================================================================
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: Không có.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: colors, fit, alt. OUTPUT: Dải màu có nhãn cho trình đọc màn hình, không phát sự kiện.
  =====================================================================
-->
<script setup>
defineProps({
  colors: { type: Array, required: true },
  fit: { type: String, default: 'natural', validator: value => ['natural', 'cover'].includes(value) },
  alt: { type: String, default: '' },
})
</script>

<template>
  <div
    role="img"
    :aria-label="alt || 'Bảng màu'"
    class="d-flex w-100"
    :class="fit === 'cover' ? 'h-100' : 'palette-natural'"
  >
    <span
      v-for="{ hex, ratio } in colors"
      :key="hex"
      :title="hex"
      class="palette-swatch"
      :style="{ backgroundColor: hex, flexGrow: Math.max(ratio ?? (1 / colors.length), 0.01) * 100 }"
    />
  </div>
</template>

<style scoped>
.palette-natural {
  aspect-ratio: 5 / 3;
}

.palette-swatch {
  flex-basis: 0;
  min-inline-size: 5%;
}
</style>
