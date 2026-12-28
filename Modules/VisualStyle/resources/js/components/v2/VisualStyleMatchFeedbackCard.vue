<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ Phản hồi Vận hành của Nhân viên cho 1 lượt tìm
  Style (`visual_matches`) — Giai đoạn 3 (Task 3.3).
  Phân biệt rõ `wrong_style` (tính sai Style) với 4 lỗi khác (sửa SĐT,
  chính tả, bố cục, đổi ý — không làm sai lệch Style gốc).
  =====================================================================
-->
<script setup>
import { shallowRef, watch } from 'vue'

const props = defineProps({
  matchId: { type: Number, required: true },
  selectedStyleId: { type: Number, default: null },
  submitting: { type: Boolean, default: false },
  savedFeedback: { type: Object, default: null },
})

const emit = defineEmits(['submitFeedback'])

const REASON_OPTIONS = [
  { value: 'wrong_style', label: 'Sai phong cách thiết kế', countsAsStyle: true, color: 'error' },
  { value: 'wrong_content', label: 'Sai nội dung / chủ thể', countsAsStyle: false, color: 'warning' },
  { value: 'text_error', label: 'Lỗi chính tả / dấu TV / SĐT', countsAsStyle: false, color: 'info' },
  { value: 'layout_error', label: 'Lỗi bố cục / tỷ lệ in', countsAsStyle: false, color: 'secondary' },
  { value: 'customer_changed_mind', label: 'Khách đổi ý / chỉ sửa chi tiết nhỏ', countsAsStyle: false, color: 'secondary' },
]

const selectedReason = shallowRef(null)
const note = shallowRef('')

watch(() => props.matchId, () => {
  selectedReason.value = null
  note.value = ''
})

function handleSubmit() {
  if (!selectedReason.value)
    return

  emit('submitFeedback', {
    matchId: props.matchId,
    feedbackReason: selectedReason.value,
    feedbackNote: note.value.trim() || null,
    selectedStyleId: props.selectedStyleId || null,
  })
}
</script>

<template>
  <VCard variant="outlined">
    <VCardItem>
      <VCardTitle class="text-subtitle-1 d-flex align-center gap-2">
        <VIcon
          icon="tabler-message-report"
          size="18"
          color="primary"
        />
        <span>Phản hồi vận hành (Audit #{{ matchId }})</span>
      </VCardTitle>
      <VCardSubtitle>
        Ghi nhận lý do đổi/từ chối để đo độ chuẩn kho Style — tuyệt đối không tự sửa Style gốc từ 1 đơn lẻ.
      </VCardSubtitle>
    </VCardItem>

    <VCardText class="d-flex flex-column gap-3">
      <div class="d-flex flex-wrap gap-2">
        <VChip
          v-for="opt in REASON_OPTIONS"
          :key="opt.value"
          size="small"
          :color="selectedReason === opt.value ? opt.color : undefined"
          :variant="selectedReason === opt.value ? 'flat' : 'tonal'"
          class="cursor-pointer"
          @click="selectedReason = opt.value"
        >
          <span>{{ opt.label }}</span>
          <span
            v-if="opt.countsAsStyle"
            class="ms-1 text-caption opacity-80"
          >(tính sai Style)</span>
        </VChip>
      </div>

      <div class="d-flex gap-2 align-center flex-wrap">
        <VTextField
          v-model="note"
          density="compact"
          hide-details
          placeholder="Ghi chú ngắn (vd: khách đổi SĐT hoặc muốn nền tối hơn)..."
          class="flex-grow-1"
        />
        <VBtn
          size="small"
          color="primary"
          prepend-icon="tabler-send"
          :disabled="!selectedReason"
          :loading="submitting"
          @click="handleSubmit"
        >
          Lưu phản hồi
        </VBtn>
      </div>

      <VAlert
        v-if="savedFeedback && savedFeedback.id === matchId"
        :color="savedFeedback.counts_as_style_rejection ? 'warning' : 'success'"
        variant="tonal"
        density="compact"
      >
        Đã lưu: <strong>{{ savedFeedback.feedback_reason_label }}</strong>
        <span v-if="!savedFeedback.counts_as_style_rejection"> — Không tính là lỗi phong cách.</span>
        <span v-else> — Đã cộng vào thống kê rà soát phong cách.</span>
      </VAlert>
    </VCardText>
  </VCard>
</template>
