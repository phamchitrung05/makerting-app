<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiển thị ảnh tham chiếu Visual Style có tự động áp
  vùng cắt (`crop_rect_json`) bằng SVG `viewBox` hoặc ảnh gốc (`<img>`)
  khi chưa cắt / cắt toàn ảnh (`VisualReferenceThumb`).
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - toFiniteNumber, extractDimensions, normalizeCropRect, formatCoord: chuẩn hóa tọa độ.
  - imageUrl, resolvedAlt, cropRect, dimensions, cropBoxPixels, svgViewBox, svgStyle: dựng ảnh.
  - watcher needsProbe và imageUrl: đo kích thước còn thiếu, dừng khi đổi ảnh.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): reference, alt, fit, source → ảnh, dải màu hoặc biểu tượng.
  =====================================================================
-->
<script setup>
import { computed, shallowRef, watch } from 'vue'
import VisualPaletteSwatches from './VisualPaletteSwatches.vue'

const props = defineProps({
  reference: {
    type: Object,
    required: true,
  },
  alt: {
    type: String,
    default: '',
  },
  fit: {
    type: String,
    default: 'natural',
    validator: value => ['natural', 'cover'].includes(value),
  },
  source: {
    type: String,
    default: 'featured',
    validator: value => ['featured', 'thumb'].includes(value),
  },
})

const probedDimensions = shallowRef(null)

/**
 * =====================================================================
 * CHỨC NĂNG: Chuyển giá trị đầu vào thành số hữu hạn hoặc null nếu không hợp lệ.
 * =====================================================================
 * INPUT : val (unknown)
 * OUTPUT: number | null
 * SIDE EFFECT: Không.
 * =====================================================================
 */
function toFiniteNumber(val) {
  if (typeof val === 'number')
    return Number.isFinite(val) ? val : null

  if (typeof val === 'string' && val.trim() !== '') {
    const num = Number(val)

    return Number.isFinite(num) ? num : null
  }

  return null
}

/**
 * =====================================================================
 * CHỨC NĂNG: Trích xuất kích thước hợp lệ `{ width, height }` từ đối tượng nguồn.
 * =====================================================================
 * INPUT : source (Object | null | undefined)
 * OUTPUT: { width: number, height: number } | null
 * SIDE EFFECT: Không.
 * =====================================================================
 */
function extractDimensions(source) {
  const width = toFiniteNumber(source?.width)
  const height = toFiniteNumber(source?.height)

  if (width !== null && height !== null && width > 0 && height > 0)
    return { width, height }

  return null
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra và chuẩn hóa vùng cắt `0..1`; trả null nếu thiếu khóa,
 * không phải số, không hợp lệ hoặc là toàn ảnh.
 * =====================================================================
 * INPUT : raw (Object | null | undefined)
 * OUTPUT: { x: number, y: number, width: number, height: number } | null
 * SIDE EFFECT: Không.
 * =====================================================================
 */
function normalizeCropRect(raw) {
  if (!raw || typeof raw !== 'object')
    return null

  const x = toFiniteNumber(raw.x)
  const y = toFiniteNumber(raw.y)
  const width = toFiniteNumber(raw.width)
  const height = toFiniteNumber(raw.height)

  if (x === null || y === null || width === null || height === null)
    return null

  if (x < 0 || y < 0 || x >= 1 || y >= 1 || width <= 0 || height <= 0)
    return null

  const safeW = Math.min(width, 1 - x)
  const safeH = Math.min(height, 1 - y)

  if (safeW <= 0 || safeH <= 0)
    return null

  if (x <= 0.0001 && y <= 0.0001 && safeW >= 0.9999 && safeH >= 0.9999)
    return null

  return {
    x,
    y,
    width: safeW,
    height: safeH,
  }
}

/**
 * CHỨC NĂNG: Làm gọn tọa độ viewBox. INPUT: Số thực. OUTPUT: Số làm tròn đến bốn chữ số thập phân.
 */
function formatCoord(val) {
  return Number(val.toFixed(4))
}

const imageUrl = computed(() => {
  const media = props.reference?.media
  if (!media)
    return ''

  if (props.source === 'thumb')
    return media.thumb_url || media.url || media.featured_url || ''

  return media.featured_url || media.url || media.thumb_url || ''
})

const resolvedAlt = computed(() =>
  props.alt || props.reference?.title || props.reference?.media?.title || 'Ảnh tham chiếu',
)

const cropRect = computed(() => normalizeCropRect(props.reference?.crop_rect_json))

const knownDimensions = computed(() =>
  extractDimensions(props.reference?.media) || extractDimensions(props.reference?.python_metrics_json),
)

const needsProbe = computed(() =>
  Boolean(imageUrl.value && cropRect.value && !knownDimensions.value),
)

watch([needsProbe, imageUrl], ([shouldProbe, url], _prev, onCleanup) => {
  probedDimensions.value = null
  if (!shouldProbe || !url)
    return

  let cancelled = false
  const img = new Image()

  img.onload = () => {
    if (cancelled)
      return

    if (img.naturalWidth > 0 && img.naturalHeight > 0) {
      probedDimensions.value = {
        width: img.naturalWidth,
        height: img.naturalHeight,
      }
    }
  }

  img.onerror = () => {
    if (!cancelled)
      probedDimensions.value = null
  }

  img.src = url

  onCleanup(() => {
    cancelled = true
    img.onload = null
    img.onerror = null
  })
}, { immediate: true })

const dimensions = computed(() => knownDimensions.value || probedDimensions.value)

const showsCrop = computed(() =>
  Boolean(imageUrl.value && cropRect.value && dimensions.value),
)

const cropBoxPixels = computed(() => {
  if (!cropRect.value || !dimensions.value)
    return null

  const { width: W, height: H } = dimensions.value
  const { x, y, width, height } = cropRect.value

  return {
    vx: formatCoord(x * W),
    vy: formatCoord(y * H),
    vw: formatCoord(width * W),
    vh: formatCoord(height * H),
  }
})

const svgViewBox = computed(() => {
  const box = cropBoxPixels.value
  if (!box)
    return undefined

  return `${box.vx} ${box.vy} ${box.vw} ${box.vh}`
})

const svgStyle = computed(() => {
  if (props.fit !== 'natural' || !cropBoxPixels.value)
    return undefined

  return {
    'aspect-ratio': `${cropBoxPixels.value.vw} / ${cropBoxPixels.value.vh}`,
  }
})
</script>

<template>
  <svg
    v-if="showsCrop"
    role="img"
    :aria-label="resolvedAlt"
    :viewBox="svgViewBox"
    :preserveAspectRatio="fit === 'cover' ? 'xMidYMid slice' : 'xMidYMid meet'"
    class="visual-ref-thumb"
    :class="fit === 'cover' ? 'visual-ref-thumb--cover' : 'visual-ref-thumb--natural'"
    :style="svgStyle"
  >
    <image
      :href="imageUrl"
      x="0"
      y="0"
      :width="dimensions.width"
      :height="dimensions.height"
      preserveAspectRatio="none"
    />
  </svg>
  <img
    v-else-if="imageUrl"
    :src="imageUrl"
    :alt="resolvedAlt"
    loading="lazy"
    class="visual-ref-thumb"
    :class="fit === 'cover' ? 'visual-ref-thumb--cover' : 'visual-ref-thumb--natural'"
  >
  <VisualPaletteSwatches
    v-else-if="reference?.python_metrics_json?.palette?.length"
    :colors="reference.python_metrics_json.palette"
    :alt="alt || reference.title || 'Bảng màu'"
    :fit="fit"
  />
  <div
    v-else
    class="d-flex align-center justify-center bg-var-theme-background w-100"
    :class="fit === 'cover' ? 'h-100' : 'py-10'"
  >
    <VIcon
      icon="tabler-photo"
      :size="fit === 'cover' ? 24 : 32"
    />
  </div>
</template>

<style scoped>
.visual-ref-thumb {
  display: block;
  inline-size: 100%;
}

.visual-ref-thumb--natural {
  block-size: auto;
  object-fit: cover;
}

.visual-ref-thumb--cover {
  block-size: 100%;
  object-fit: cover;
}
</style>
