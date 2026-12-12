<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab `Độ dễ đọc` nằm chung trong `SeoMetaCard`
  (kèm vòng tròn điểm Độ dễ đọc & chỉ số mẫu tĩnh).
  =====================================================================

  Hiển thị vòng tròn điểm `VProgressCircular` từ `SEO_READABILITY_STATIC_SCORE`,
  các thông số thống kê nhanh và danh sách tiêu chí đánh giá độ dễ đọc tĩnh
  bên trong cùng một `VCard` của `SeoMetaCard`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: Không có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : không (đọc dữ liệu tĩnh từ `seoStaticData.js`).
  - OUTPUT: Nội dung tab phân tích độ dễ đọc chuẩn Vuexy.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import {
  SEO_READABILITY_STATIC_METRICS,
  SEO_READABILITY_STATIC_SCORE,
} from '../../data/seoStaticData'

const props = defineProps({
  readability: { type: Object, default: null },
})

defineOptions({ name: 'SeoReadabilityTab' })

const scoreInfo = computed(() => props.readability || SEO_READABILITY_STATIC_SCORE)

const metricList = computed(() => (
  Array.isArray(props.readability?.metrics) ? props.readability.metrics : SEO_READABILITY_STATIC_METRICS
))
</script>

<template>
  <div class="pa-4 rounded border bg-surface">
    <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-4">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-book"
          color="primary"
          size="20"
        />
        <span class="text-subtitle-1 font-weight-medium">
          Phân tích độ dễ đọc nội dung
        </span>
      </div>

      <VChip
        size="small"
        :color="scoreInfo.color"
        variant="tonal"
        label
      >
        {{ scoreInfo.label }}
      </VChip>
    </div>

    <VRow align="center">
      <VCol
        cols="12"
        md="4"
        class="d-flex flex-column align-center text-center"
      >
        <div class="pa-5 rounded border bg-var-theme-background w-100 d-flex flex-column align-center">
          <VProgressCircular
            :model-value="scoreInfo.score"
            :color="scoreInfo.color"
            :size="112"
            :width="10"
            bg-color="rgba(var(--v-theme-on-surface), 0.08)"
            class="mb-3"
          >
            <div class="d-flex flex-column align-center">
              <span class="text-h4 font-weight-medium text-high-emphasis">
                {{ scoreInfo.score }}
              </span>
              <span class="text-caption text-medium-emphasis">
                / 100
              </span>
            </div>
          </VProgressCircular>

          <div class="text-subtitle-1 font-weight-medium mb-1">
            Điểm độ dễ đọc
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ scoreInfo.wordCount }} từ · {{ scoreInfo.avgSentenceWords }} từ/câu · ~{{ scoreInfo.readingMinutes }} phút đọc
          </div>
        </div>
      </VCol>

      <VCol
        cols="12"
        md="8"
      >
        <div class="d-flex flex-column gap-3">
          <div
            v-for="metric in metricList"
            :key="metric.key"
            class="pa-3 rounded border d-flex align-start gap-3"
          >
            <VIcon
              :icon="metric.status === 'good' ? 'tabler-circle-check-filled' : 'tabler-alert-triangle'"
              :color="metric.status === 'good' ? 'success' : 'warning'"
              size="18"
              class="mt-1 flex-shrink-0"
            />
            <div>
              <div class="text-body-2 font-weight-medium">
                {{ metric.label }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ metric.note }}
              </div>
            </div>
          </div>
        </div>
      </VCol>
    </VRow>
  </div>
</template>
