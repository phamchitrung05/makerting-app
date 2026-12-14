<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ hiển thị "Trí nhớ cuốn chiếu dài hạn (Rolling Summary)"
  bên trong cột phải Live Chat (`OmniChatContextInfoTab.vue`).
  =====================================================================

  Hiển thị trạng thái bộ nhớ dài hạn của cuộc hội thoại (áp dụng cho cả
  hội thoại khách hàng và Phòng Điều hành Center Agent):
  - Số tin cũ đã nén, mốc ID tin nhắn đã nén (`summarized_until_message_id`),
  phiên bản & thời gian cập nhật gần nhất.
  - Nội dung tóm tắt cuốn chiếu có cấu trúc (hỗ trợ thu gọn / mở rộng khi dài).
  - Nút "Nén ngay" cho phép nhân viên chủ động kích hoạt nén thủ công.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `rollingSummary` (Object|null), `refreshing` (Boolean).
  - OUTPUT: Emit `refresh`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref } from 'vue'
import { formatOmniShortTime } from '../../utils/omniChatMapper'

const props = defineProps({
  rollingSummary: {
    type: Object,
    default: null,
  },
  refreshing: {
    type: Boolean,
    default: false,
  },
  defaultExpanded: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['refresh'])

const expanded = ref(props.defaultExpanded)

const summaryText = computed(() => String(props.rollingSummary?.summary_text || '').trim())
const hasSummary = computed(() => summaryText.value.length > 0)
const compressedCount = computed(() => Number(props.rollingSummary?.summarized_messages_count || 0))
const untilMessageId = computed(() => Number(props.rollingSummary?.summarized_until_message_id || 0))
const version = computed(() => Number(props.rollingSummary?.version || 0))
const updatedAtLabel = computed(() => formatOmniShortTime(props.rollingSummary?.updated_at))
const isLongText = computed(() => summaryText.value.length > 320 || summaryText.value.split('\n').length > 6)
</script>

<template>
  <div class="pa-3 rounded-lg border omni-soft-panel">
    <div class="d-flex align-center justify-space-between gap-2 mb-2">
      <div class="d-flex align-center gap-2 min-w-0">
        <VIcon
          icon="tabler-brain"
          size="16"
          color="primary"
          class="flex-shrink-0"
        />
        <span class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">
          Trí nhớ cuốn chiếu
        </span>
      </div>

      <VBtn
        size="x-small"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-layers-intersect"
        :loading="refreshing"
        @click="emit('refresh')"
      >
        Nén ngay
      </VBtn>
    </div>

    <template v-if="hasSummary">
      <div class="d-flex flex-wrap align-center gap-1 mb-2">
        <VChip
          size="x-small"
          color="primary"
          variant="tonal"
          label
        >
          Đã nén {{ compressedCount }} tin
        </VChip>
        <VChip
          v-if="untilMessageId > 0"
          size="x-small"
          color="secondary"
          variant="tonal"
          label
        >
          Đến #{{ untilMessageId }}
        </VChip>
        <VChip
          v-if="version > 0"
          size="x-small"
          color="info"
          variant="tonal"
          label
        >
          v{{ version }}
        </VChip>
        <span
          v-if="updatedAtLabel"
          class="text-caption text-disabled ms-auto"
        >
          {{ updatedAtLabel }}
        </span>
      </div>

      <div
        class="text-caption text-medium-emphasis omni-rolling-summary-body"
        :class="{ 'omni-rolling-summary-clamped': !defaultExpanded && isLongText && !expanded }"
      >
        {{ summaryText }}
      </div>

      <div
        v-if="!defaultExpanded && isLongText"
        class="d-flex justify-end mt-1"
      >
        <VBtn
          size="x-small"
          variant="text"
          color="primary"
          @click="expanded = !expanded"
        >
          {{ expanded ? 'Thu gọn' : 'Xem thêm' }}
        </VBtn>
      </div>
    </template>

    <div
      v-else
      class="text-caption text-medium-emphasis"
    >
      Chưa có bản nén dài hạn. Hệ thống tự nén chạy nền khi hội thoại dài vượt ngưỡng (hoặc bấm <strong>Nén ngay</strong>).
    </div>
  </div>
</template>

<style scoped>
.omni-rolling-summary-body {
  white-space: pre-line;
  word-break: break-word;
  line-height: 1.45;
}

.omni-rolling-summary-clamped {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 6;
}
</style>
