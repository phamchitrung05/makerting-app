<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Bằng chứng & Kênh" bên trong `WritingProfileResultCard.vue`.
  =====================================================================

  Hiển thị:
  - Danh sách biến thể chuyển thể theo từng kênh (`channel_adaptations`).
  - Danh sách trích dẫn nguyên văn đã kiểm chứng từ bài mẫu nguồn (`evidence[]`).

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: displayChannelAdaptations, displayEvidenceQuotes.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `dna`, `overrides`, `blueprintExtraFields`.
  - OUTPUT: Hiển thị thuần (read-only).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { readExtraFieldValue, resolvePlatformVisual } from '../../utils/writingDna'

const props = defineProps({
  dna: {
    type: Object,
    required: true,
  },
  overrides: {
    type: Object,
    default: () => ({}),
  },
  blueprintExtraFields: {
    type: Object,
    default: () => ({}),
  },
})

const displayChannelAdaptations = computed(() => {
  const raw = readExtraFieldValue(props.dna, 'channel_adaptations', props.blueprintExtraFields?.channel_adaptations, props.overrides)
  if (!Array.isArray(raw) || raw.length === 0)
    return []

  return raw.map(item => {
    const visual = resolvePlatformVisual(item?.platform)

    return {
      platform: item?.platform || 'Kênh tổng hợp',
      format: item?.format || '',
      icon: visual.icon,
      color: visual.color,
    }
  })
})

const displayEvidenceQuotes = computed(() => {
  return Array.isArray(props.dna?.evidence) ? props.dna.evidence : []
})
</script>

<template>
  <div>
    <div class="text-subtitle-1 font-weight-medium mb-1">
      Bằng chứng nguyên văn &amp; Gợi ý theo kênh
    </div>
    <div class="text-body-2 text-medium-emphasis mb-4">
      Các biến thể chuyển thể theo nền tảng và trích dẫn nguyên văn từ bài mẫu nguồn.
    </div>

    <VRow
      v-if="displayChannelAdaptations.length"
      class="mb-4"
    >
      <VCol
        v-for="app in displayChannelAdaptations"
        :key="app.platform"
        cols="12"
        sm="6"
      >
        <div class="border rounded pa-4 h-100">
          <div class="d-flex align-center gap-2 mb-2">
            <VAvatar
              :color="app.color"
              variant="tonal"
              size="32"
              rounded
            >
              <VIcon
                :icon="app.icon"
                size="18"
              />
            </VAvatar>
            <span class="text-body-2 font-weight-medium">
              {{ app.platform }}
            </span>
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ app.format }}
          </div>
        </div>
      </VCol>
    </VRow>
    <div
      v-else
      class="border rounded pa-4 mb-4 text-caption text-medium-emphasis"
    >
      Chưa có gợi ý chuyển thể theo kênh.
    </div>

    <div class="border rounded pa-4">
      <div class="text-body-2 font-weight-medium mb-3">
        Danh sách trích dẫn nguyên văn ({{ displayEvidenceQuotes.length }})
      </div>
      <div
        v-for="ev in displayEvidenceQuotes"
        :key="ev.id"
        class="border rounded pa-3 mb-2 text-body-2"
      >
        <div class="d-flex align-center gap-2 mb-1">
          <VChip
            size="x-small"
            color="success"
            variant="tonal"
            class="flex-shrink-0"
          >
            {{ ev.id }}
          </VChip>
          <span class="text-caption text-medium-emphasis">
            Bài mẫu #{{ Number(ev.sample_index ?? 0) + 1 }}
          </span>
        </div>
        <div>“{{ ev.excerpt }}”</div>
      </div>

      <div
        v-if="!displayEvidenceQuotes.length"
        class="text-caption text-medium-emphasis"
      >
        Chưa có câu trích dẫn nguyên văn được kiểm chứng.
      </div>
    </div>
  </div>
</template>
