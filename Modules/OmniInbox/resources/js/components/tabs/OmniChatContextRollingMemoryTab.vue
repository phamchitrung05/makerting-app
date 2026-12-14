<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Trí nhớ" (Trí nhớ cuốn chiếu dài hạn) trong cột
  phải Live Chat (`OmniChatContextSidebar.vue`).
  =====================================================================

  Hiển thị thẻ `OmniChatRollingSummaryCard` ở dạng tab độc lập (dùng chung
  cho cả hội thoại khách hàng 1-1, nhóm chat và Phòng Điều hành), hỗ trợ
  cuộn `PerfectScrollbar`, xem toàn bộ nội dung nén và bấm "Nén ngay".

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : `rollingSummary` (Object|null), `refreshing` (Boolean).
  - OUTPUT: Emit `refresh`.
  - EXPOSE: `updateScroll()` để cha đồng bộ PerfectScrollbar khi chuyển tab.
  =====================================================================
-->
<script setup>
import { nextTick, ref } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import OmniChatRollingSummaryCard from '../chat/OmniChatRollingSummaryCard.vue'

defineProps({
  rollingSummary: {
    type: Object,
    default: null,
  },
  refreshing: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['refresh'])

const scrollRef = ref(null)

function updateScroll() {
  nextTick(() => {
    scrollRef.value?.ps?.update?.()
  })
}

defineExpose({ updateScroll })
</script>

<template>
  <div class="omni-rolling-memory-tab-root d-flex flex-column">
    <PerfectScrollbar
      ref="scrollRef"
      :options="{ wheelPropagation: false, suppressScrollX: true }"
      class="omni-chat-scroll-full pa-4"
    >
      <OmniChatRollingSummaryCard
        :rolling-summary="rollingSummary"
        :refreshing="refreshing"
        default-expanded
        @refresh="emit('refresh')"
      />

      <div class="text-caption text-medium-emphasis mt-3 px-1">
        Trí nhớ cuốn chiếu lưu phần tóm tắt các tin nhắn cũ ngoài cửa sổ chat gần nhất để AI (và Center Agent) vẫn nhớ ngữ cảnh dài hạn mà không bị phình token.
      </div>
    </PerfectScrollbar>
  </div>
</template>

<style scoped>
.omni-rolling-memory-tab-root {
  flex: 1 1 0%;
  block-size: 100%;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}
</style>
