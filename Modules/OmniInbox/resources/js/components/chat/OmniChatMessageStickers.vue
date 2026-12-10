<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiển thị Sticker (ảnh động WebP, Sprite chuyển động
  theo frame của Zalo hoặc ảnh tĩnh) trong bong bóng tin nhắn `OmniChatMessageFeed.vue`.
  =====================================================================

  - Ưu tiên `webpUrl` (WebP động / APNG) hoặc `url` ảnh tĩnh.
  - Nếu là sticker Zalo dạng sprite sheet (`spriteUrl` + `totalFrames > 1`)
  chưa có `webpUrl`, chạy hiệu ứng chuyển frame mượt bằng `steps(N)` và GPU.
  - Tự dự phòng về chip `Sticker` khi URL lỗi hoặc không tải được.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `stickers` (Array), `hasText` (boolean), `alignEnd` (boolean).
  - OUTPUT: Hiển thị danh sách sticker trong luồng chat.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'

defineProps({
  stickers: {
    type: Array,
    default: () => [],
  },
  hasText: {
    type: Boolean,
    default: false,
  },
  alignEnd: {
    type: Boolean,
    default: false,
  },
})

const failedKeys = ref({})
const nonStripKeys = ref({})

function stickerStateKey(sticker, idx) {
  return sticker.key || sticker.url || sticker.spriteUrl || `idx:${idx}`
}

function isFailed(sticker, idx) {
  return Boolean(failedKeys.value[stickerStateKey(sticker, idx)])
}

function markFailed(sticker, idx) {
  const key = stickerStateKey(sticker, idx)

  failedKeys.value = {
    ...failedKeys.value,
    [key]: true,
  }
}

function isSpriteSticker(sticker, idx) {
  const key = stickerStateKey(sticker, idx)
  if (nonStripKeys.value[key])
    return false

  return Boolean(
    !sticker.webpUrl
    && sticker.spriteUrl
    && Number(sticker.totalFrames || 0) > 1,
  )
}

function resolveDurationMs(sticker) {
  const frames = Math.max(2, Number(sticker.totalFrames || 2))
  const raw = Number(sticker.duration || 0)
  if (!Number.isFinite(raw) || raw <= 0)
    return frames * 120

  // Zalo trả `duration` dưới dạng độ trễ mỗi frame (vd: 100ms, 150ms); nếu > 450 coi là tổng chu kỳ ms.
  const totalMs = raw < 30
    ? raw * 1000
    : (raw <= 450 ? frames * raw : raw)

  return Math.max(400, Math.round(totalMs))
}

function spriteImgStyle(sticker) {
  const frames = Math.max(2, Number(sticker.totalFrames || 2))
  const durationMs = resolveDurationMs(sticker)

  return {
    inlineSize: `${frames * 100}%`,
    animationDuration: `${durationMs}ms`,
    animationTimingFunction: `steps(${frames})`,
  }
}

function onSpriteLoad(sticker, idx, event) {
  const img = event?.target
  if (!img || !img.naturalWidth || !img.naturalHeight)
    return

  // Nếu ảnh thực tế không phải dải sprite ngang (> 1.5x chiều cao), fallback sang ảnh tĩnh bình thường.
  if (img.naturalWidth <= img.naturalHeight * 1.5) {
    const key = stickerStateKey(sticker, idx)

    nonStripKeys.value = {
      ...nonStripKeys.value,
      [key]: true,
    }
  }
}
</script>

<template>
  <div
    v-if="stickers.length"
    class="d-flex align-center flex-wrap gap-2"
    :class="{ 'justify-end': alignEnd, 'mt-2': hasText }"
  >
    <template
      v-for="(sticker, sIdx) in stickers"
      :key="sticker.key || sIdx"
    >
      <VChip
        v-if="isFailed(sticker, sIdx)"
        size="small"
        variant="tonal"
        color="secondary"
        prepend-icon="tabler-mood-smile"
      >
        Sticker
      </VChip>

      <div
        v-else-if="isSpriteSticker(sticker, sIdx)"
        class="omni-sticker-sprite-box"
        :title="sticker.title || 'Sticker'"
      >
        <img
          :src="sticker.spriteUrl"
          :alt="sticker.title || 'Sticker'"
          loading="lazy"
          referrerpolicy="no-referrer"
          class="omni-sticker-sprite-strip"
          :style="spriteImgStyle(sticker)"
          @load="onSpriteLoad(sticker, sIdx, $event)"
          @error="markFailed(sticker, sIdx)"
        >
      </div>

      <img
        v-else
        :src="sticker.webpUrl || sticker.url"
        :alt="sticker.title || 'Sticker'"
        :title="sticker.title || 'Sticker'"
        loading="lazy"
        referrerpolicy="no-referrer"
        class="omni-sticker-img"
        @error="markFailed(sticker, sIdx)"
      >
    </template>
  </div>
</template>

<style scoped>
.omni-sticker-img {
  display: block;
  border-radius: 8px;
  block-size: auto;
  inline-size: auto;
  max-block-size: 112px;
  max-inline-size: 112px;
  object-fit: contain;
}

.omni-sticker-sprite-box {
  overflow: hidden;
  border-radius: 8px;
  block-size: 112px;
  inline-size: 112px;
}

.omni-sticker-sprite-strip {
  display: block;
  animation-iteration-count: infinite;
  animation-name: omni-sticker-strip-play;
  block-size: 100%;
  max-inline-size: none !important;
  will-change: transform;
}

@keyframes omni-sticker-strip-play {
  from {
    transform: translate3d(0, 0, 0);
  }

  to {
    transform: translate3d(-100%, 0, 0);
  }
}

@media (prefers-reduced-motion: reduce) {
  .omni-sticker-sprite-strip {
    animation: none !important;
  }
}
</style>
