<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ hiển thị 1 hồ sơ Writing Profile trong lưới danh sách
  `WritingProfileList.vue`.
  =====================================================================

  Hiển thị tiêu đề, nhãn mặc định, loại nội dung, trạng thái, mô tả ngắn,
  xưng hô, thống kê mẫu/từ/độ tin cậy, danh mục/thẻ và thanh thao tác nhanh
  (Chi tiết & Thử, Chỉnh sửa, Đặt mặc định, Bật/Tắt, Xóa).

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: statusMeta, contentTypeText, selfPronouns, audiencePronouns,
  confidencePercent, samplesCount.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `item` (Object WritingProfile), `contentTypes` (Array), `busy` (Boolean).
  - OUTPUT: Emit `openDetail`, `edit`, `setDefault`, `toggleActive`, `delete`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import {
  contentTypeLabel,
  profileStatusMeta,
  writingConfidenceToPercent,
} from '../utils/writingDna'

const props = defineProps({
  item: {
    type: Object,
    required: true,
  },
  contentTypes: {
    type: Array,
    default: () => [],
  },
  busy: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['openDetail', 'edit', 'setDefault', 'toggleActive', 'delete'])

const statusMeta = computed(() => profileStatusMeta(props.item?.status))

const contentTypeText = computed(() => contentTypeLabel(props.item?.content_type, props.contentTypes))

const selfPronouns = computed(() => {
  const dna = props.item?.effective_dna_json || props.item?.dna_json
  const val = dna?.persona_stance?.self_pronouns?.value

  return Array.isArray(val) && val.length ? val.join(', ') : null
})

const audiencePronouns = computed(() => {
  const dna = props.item?.effective_dna_json || props.item?.dna_json
  const val = dna?.persona_stance?.audience_pronouns?.value

  return Array.isArray(val) && val.length ? val.join(', ') : null
})

const confidencePercent = computed(() => writingConfidenceToPercent(props.item?.dna_json?.confidence))

const samplesCount = computed(() => props.item?.samples_count ?? props.item?.samples?.length ?? 0)
</script>

<template>
  <VCard class="h-100 d-flex flex-column">
    <VCardItem>
      <template #title>
        <div class="d-flex align-center flex-wrap gap-2">
          <span
            class="text-subtitle-1 font-weight-semibold cursor-pointer text-primary"
            @click="emit('openDetail', item)"
          >
            {{ item.name }}
          </span>
          <VChip
            v-if="item.is_default"
            size="x-small"
            color="primary"
            variant="flat"
            prepend-icon="tabler-star"
          >
            Mặc định
          </VChip>
        </div>
      </template>

      <template #subtitle>
        <span>{{ contentTypeText }}</span>
      </template>

      <template #append>
        <VChip
          size="small"
          :color="statusMeta.color"
          variant="tonal"
          :prepend-icon="statusMeta.icon"
        >
          {{ statusMeta.label }}
        </VChip>
      </template>
    </VCardItem>

    <VCardText class="flex-grow-1 d-flex flex-column gap-3 pt-0">
      <div class="text-body-2 text-medium-emphasis summary-clamp">
        {{ item.dna_json?.style_summary || item.description || 'Chưa có tóm tắt văn phong.' }}
      </div>

      <!-- Xưng hô & Thống kê nhanh -->
      <div class="d-flex flex-wrap gap-2 text-caption">
        <VChip
          v-if="selfPronouns"
          size="x-small"
          variant="tonal"
          color="primary"
        >
          Xưng: {{ selfPronouns }}
        </VChip>
        <VChip
          v-if="audiencePronouns"
          size="x-small"
          variant="tonal"
          color="info"
        >
          Gọi: {{ audiencePronouns }}
        </VChip>
        <VChip
          size="x-small"
          variant="tonal"
          color="secondary"
        >
          {{ samplesCount }} mẫu • {{ item.metrics_json?.total_words || 0 }} từ
        </VChip>
        <VChip
          v-if="item.dna_json?.confidence"
          size="x-small"
          variant="tonal"
          color="success"
        >
          {{ confidencePercent }}% tin cậy
        </VChip>
      </div>

      <!-- Danh mục / Thẻ -->
      <div
        v-if="item.categories?.length || item.tags?.length"
        class="d-flex flex-wrap gap-1"
      >
        <VChip
          v-for="cat in (item.categories || []).slice(0, 2)"
          :key="`c-${cat.id}`"
          size="x-small"
          variant="outlined"
          color="primary"
        >
          {{ cat.name }}
        </VChip>
        <VChip
          v-for="tag in (item.tags || []).slice(0, 3)"
          :key="`t-${tag.id}`"
          size="x-small"
          variant="outlined"
          color="secondary"
        >
          #{{ tag.name }}
        </VChip>
      </div>
    </VCardText>

    <VDivider />

    <VCardActions class="justify-space-between px-4 py-2">
      <div class="d-flex gap-1">
        <VBtn
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-eye"
          @click="emit('openDetail', item)"
        >
          Chi tiết &amp; Thử
        </VBtn>
        <VBtn
          size="small"
          variant="text"
          color="secondary"
          icon="tabler-edit"
          title="Chỉnh sửa"
          @click="emit('edit', item.id)"
        />
      </div>

      <div class="d-flex align-center gap-1">
        <VBtn
          v-if="!item.is_default"
          size="small"
          variant="text"
          color="primary"
          icon="tabler-star"
          title="Đặt làm mặc định"
          :loading="busy"
          @click="emit('setDefault', item)"
        />
        <VBtn
          size="small"
          variant="text"
          :color="item.is_active ? 'success' : 'secondary'"
          :icon="item.is_active ? 'tabler-toggle-right' : 'tabler-toggle-left'"
          :title="item.is_active ? 'Đang bật (bấm để tắt)' : 'Đang tắt (bấm để bật)'"
          :loading="busy"
          @click="emit('toggleActive', item)"
        />
        <VBtn
          size="small"
          variant="text"
          color="error"
          icon="tabler-trash"
          title="Xóa hồ sơ"
          @click="emit('delete', item)"
        />
      </div>
    </VCardActions>
  </VCard>
</template>

<style scoped>
.summary-clamp {
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
</style>
