<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiển thị hình ảnh đính kèm dạng ô vuông gọn trong khung
  chat (`OmniChatMessageFeed.vue`), bấm vào để xem kích thước đầy đủ.
  =====================================================================

  - Hiển thị đồng nhất dạng ô vuông `104×104px` (`cover`) cho cả 1 ảnh lẫn nhiều ảnh, không khoảng trắng thừa xung quanh.
  - Kèm ô đếm `+N` cùng kích thước khi tin nhắn có nhiều ảnh vượt số hiển thị.
  - Click vào ảnh phát sự kiện `preview(url)` mở hộp thoại phóng to.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có logic phức tạp (component trình bày thuần Props Down / Events Up).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `images` (Array<string>), `extraCount` (number), `alignEnd` (boolean).
  - OUTPUT: Emit `preview(url)`.
  =====================================================================
-->
<script setup>
defineProps({
  images: {
    type: Array,
    default: () => [],
  },
  extraCount: {
    type: Number,
    default: 0,
  },
  alignEnd: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['preview'])
</script>

<template>
  <div
    v-if="images.length"
    class="d-flex align-center flex-wrap gap-2"
    :class="{ 'justify-end': alignEnd }"
  >
    <button
      v-for="(imgUrl, imgIdx) in images"
      :key="imgIdx"
      type="button"
      class="omni-msg-img-btn rounded-lg overflow-hidden"
      aria-label="Xem ảnh kích thước đầy đủ"
      @click="emit('preview', imgUrl)"
    >
      <VImg
        :src="imgUrl"
        width="104"
        height="104"
        cover
      />
    </button>

    <div
      v-if="extraCount > 0"
      class="omni-msg-img-extra rounded-lg border d-flex align-center justify-center bg-surface text-body-2 font-weight-medium text-high-emphasis"
    >
      +{{ extraCount }}
    </div>
  </div>
</template>

<style scoped>
.omni-msg-img-btn {
  display: block;
  padding: 0;
  border: 0;
  margin: 0;
  appearance: none;
  background: transparent;
  cursor: pointer;
  line-height: 0;
  transition: transform 0.2s ease, box-shadow 0.2s ease;
}

.omni-msg-img-btn:hover {
  box-shadow: 0 4px 12px rgba(0, 0, 0, 14%);
  transform: scale(1.02);
}

.omni-msg-img-extra {
  block-size: 104px;
  inline-size: 104px;
}
</style>
