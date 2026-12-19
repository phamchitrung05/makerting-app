<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiển thị hình ảnh đính kèm dạng ô vuông gọn trong khung
  chat (`OmniChatMessageFeed.vue`), kèm chip trạng thái AI Vision đọc ảnh.
  =====================================================================

  - Hiển thị đồng nhất dạng ô vuông `104×104px` (`cover`) cho cả 1 ảnh lẫn nhiều ảnh.
  - Gắn chip siêu gọn ở góc dưới ảnh cho biết 3 trạng thái AI Vision:
  1. `AI đã đọc` (xanh lá): đã có `aiVisionSummary`.
  2. `Bỏ qua` (xám): bị bỏ qua do chùm album outbound (`aiVisionSkipped = bulk_album`).
  3. `Chưa đọc` (vàng cam): chưa từng gửi AI Vision đọc.
  - Khi đang gọi AI Vision đọc thủ công: hiển thị chip `Đang đọc...` kèm vòng xoay.
  - Click vào ảnh phát sự kiện `preview({ messageId, image })` mở hộp thoại xem ảnh & mô tả AI.

  CÁC HÀM/COMPUTED TRONG FILE:
  - normalizedImages: chuẩn hóa danh sách ảnh (hỗ trợ cả string URL lẫn object giàu metadata).
  - isAnalyzing(img): kiểm tra ảnh hiện có đang chạy Vision thủ công hay không.
  - visionBadgeMeta(img): trả icon, nhãn và lớp màu CSS cho từng trạng thái.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `messageId` (Number|String), `images` (Array<Object|string>), `extraCount` (number), `alignEnd` (boolean), `analyzingImageKey` (string).
  - OUTPUT: Emit `preview({ messageId, image })`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  messageId: {
    type: [Number, String],
    default: null,
  },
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
  analyzingImageKey: {
    type: String,
    default: '',
  },
})

const emit = defineEmits(['preview'])

defineOptions({ name: 'OmniChatMessageImages' })

const normalizedImages = computed(() =>
  (props.images || []).map((item, idx) => {
    if (typeof item === 'string') {
      return {
        attachmentIndex: idx,
        url: item,
        name: '',
        aiVisionSummary: '',
        aiVisionModel: '',
        aiVisionAt: null,
        aiVisionSkipped: '',
        visionStatus: 'pending',
      }
    }

    const summary = String(item?.aiVisionSummary || '').trim()
    const skipped = String(item?.aiVisionSkipped || '').trim()

    return {
      attachmentIndex: item?.attachmentIndex ?? idx,
      url: item?.url || '',
      name: item?.name || '',
      aiVisionSummary: summary,
      aiVisionModel: String(item?.aiVisionModel || '').trim(),
      aiVisionAt: item?.aiVisionAt || null,
      aiVisionSkipped: skipped,
      visionStatus: item?.visionStatus || (summary ? 'analyzed' : (skipped ? 'skipped' : 'pending')),
    }
  }).filter(img => Boolean(img.url)),
)

/**
 * CHỨC NĂNG: Kiểm tra ảnh đang được gọi API AI Vision đọc thủ công hay không.
 * INPUT: Object img. OUTPUT: boolean.
 */
function isAnalyzing(img) {
  if (!props.analyzingImageKey || props.messageId === null)
    return false

  return props.analyzingImageKey === `${props.messageId}:${img.attachmentIndex}`
}

/**
 * CHỨC NĂNG: Trả về cấu hình chip (nhãn, icon, lớp màu) theo trạng thái AI Vision của ảnh.
 * INPUT: Object img. OUTPUT: { label: string, icon: string, chipClass: string }.
 */
function visionBadgeMeta(img) {
  if (isAnalyzing(img)) {
    return {
      label: 'Đang đọc...',
      icon: '',
      chipClass: 'omni-vision-chip--loading',
    }
  }

  if (img.visionStatus === 'analyzed') {
    return {
      label: 'AI đã đọc',
      icon: 'tabler-eye-check',
      chipClass: 'omni-vision-chip--analyzed',
    }
  }

  if (img.visionStatus === 'skipped') {
    return {
      label: 'Bỏ qua',
      icon: 'tabler-eye-off',
      chipClass: 'omni-vision-chip--skipped',
    }
  }

  return {
    label: 'Chưa đọc',
    icon: 'tabler-eye-question',
    chipClass: 'omni-vision-chip--pending',
  }
}

/**
 * CHỨC NĂNG: Phát sự kiện mở hộp thoại xem trước ảnh kèm metadata AI Vision.
 * INPUT: Object img. OUTPUT: void.
 */
function handlePreview(img) {
  emit('preview', {
    messageId: props.messageId,
    image: img,
  })
}
</script>

<template>
  <div
    v-if="normalizedImages.length"
    class="d-flex align-center flex-wrap gap-2"
    :class="{ 'justify-end': alignEnd }"
  >
    <button
      v-for="img in normalizedImages"
      :key="`${img.attachmentIndex}-${img.url}`"
      type="button"
      class="omni-msg-img-btn rounded-lg overflow-hidden position-relative"
      aria-label="Xem ảnh kích thước đầy đủ và trạng thái AI Vision"
      @click="handlePreview(img)"
    >
      <VImg
        :src="img.url"
        width="104"
        height="104"
        cover
      />

      <span
        class="omni-vision-chip d-inline-flex align-center gap-1"
        :class="visionBadgeMeta(img).chipClass"
      >
        <VProgressCircular
          v-if="isAnalyzing(img)"
          indeterminate
          size="10"
          width="1.8"
          color="white"
        />
        <VIcon
          v-else
          :icon="visionBadgeMeta(img).icon"
          size="11"
        />
        <span>{{ visionBadgeMeta(img).label }}</span>
      </span>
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

.omni-vision-chip {
  position: absolute;
  z-index: 2;
  border-radius: 999px;
  backdrop-filter: blur(4px);
  color: #fff;
  font-size: 10px;
  font-weight: 600;
  inset-block-end: 5px;
  inset-inline-start: 5px;
  letter-spacing: 0.01em;
  line-height: 1.25;
  max-inline-size: calc(100% - 10px);
  padding-block: 2px;
  padding-inline: 6px;
  pointer-events: none;
  white-space: nowrap;
}

.omni-vision-chip--analyzed {
  background: rgba(22, 163, 74, 88%);
}

.omni-vision-chip--skipped {
  background: rgba(71, 85, 105, 86%);
}

.omni-vision-chip--pending {
  background: rgba(217, 119, 6, 88%);
}

.omni-vision-chip--loading {
  background: rgba(var(--v-theme-primary), 92%);
}

.omni-msg-img-extra {
  block-size: 104px;
  inline-size: 104px;
}
</style>
