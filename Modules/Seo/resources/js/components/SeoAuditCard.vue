<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối Đánh giá SEO kèm 2 vòng tròn điểm (`Điểm SEO`
  & `Độ dễ đọc`) và checklist chi tiết nằm chung trong `SeoMetaCard`.
  =====================================================================

  Render dạng phân vùng con `div.rounded.border` bên trong `VCardText`
  của `SeoMetaCard` (không tạo `VCard` lồng nhau) theo chuẩn Vuexy.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: Không có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `checks` (Array), `scoreMeta` (Object), `readabilityScore` (Object).
  - OUTPUT: Phân vùng đánh giá điểm tròn & checklist SEO chuẩn Vuexy.
  =====================================================================
-->
<script setup>
import { SEO_READABILITY_STATIC_SCORE } from '../data/seoStaticData'

defineProps({
  checks: { type: Array, default: () => [] },
  scoreMeta: {
    type: Object,
    default: () => ({ score: 0, passed: 0, total: 0, color: 'secondary', label: 'Chưa đánh giá' }),
  },
  readabilityScore: {
    type: Object,
    default: () => SEO_READABILITY_STATIC_SCORE,
  },
})

defineOptions({ name: 'SeoAuditCard' })
</script>

<template>
  <div class="pa-4 rounded border bg-surface">
    <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-4">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-checklist"
          color="primary"
          size="20"
        />
        <span class="text-subtitle-1 font-weight-medium">
          Đánh giá SEO &amp; Độ dễ đọc
        </span>
      </div>

      <VChip
        size="small"
        :color="scoreMeta.color"
        variant="tonal"
        label
      >
        {{ scoreMeta.passed }}/{{ scoreMeta.total }} tiêu chí
      </VChip>
    </div>

    <!-- 2 Vòng tròn điểm: Điểm SEO & Độ dễ đọc -->
    <VRow class="mb-4">
      <VCol
        cols="6"
        class="d-flex flex-column align-center text-center"
      >
        <div class="pa-4 rounded border bg-var-theme-background w-100 d-flex flex-column align-center">
          <VProgressCircular
            :model-value="scoreMeta.score"
            :color="scoreMeta.color"
            :size="88"
            :width="8"
            bg-color="rgba(var(--v-theme-on-surface), 0.08)"
            class="mb-2"
          >
            <div class="d-flex flex-column align-center">
              <span class="text-h5 font-weight-medium text-high-emphasis">
                {{ scoreMeta.score }}
              </span>
              <span class="text-caption text-medium-emphasis">
                / 100
              </span>
            </div>
          </VProgressCircular>

          <div class="text-body-2 font-weight-medium">
            Điểm SEO
          </div>
          <VChip
            size="x-small"
            :color="scoreMeta.color"
            variant="tonal"
            label
            class="mt-1"
          >
            {{ scoreMeta.label }}
          </VChip>
        </div>
      </VCol>

      <VCol
        cols="6"
        class="d-flex flex-column align-center text-center"
      >
        <div class="pa-4 rounded border bg-var-theme-background w-100 d-flex flex-column align-center">
          <VProgressCircular
            :model-value="readabilityScore.score"
            :color="readabilityScore.color"
            :size="88"
            :width="8"
            bg-color="rgba(var(--v-theme-on-surface), 0.08)"
            class="mb-2"
          >
            <div class="d-flex flex-column align-center">
              <span class="text-h5 font-weight-medium text-high-emphasis">
                {{ readabilityScore.score }}
              </span>
              <span class="text-caption text-medium-emphasis">
                / 100
              </span>
            </div>
          </VProgressCircular>

          <div class="text-body-2 font-weight-medium">
            Độ dễ đọc
          </div>
          <VChip
            size="x-small"
            :color="readabilityScore.color"
            variant="tonal"
            label
            class="mt-1"
          >
            {{ readabilityScore.label }}
          </VChip>
        </div>
      </VCol>
    </VRow>

    <VDivider class="mb-4" />

    <!-- Danh sách tiêu chí kiểm tra On-page -->
    <div class="text-body-2 font-weight-medium mb-3">
      Chi tiết kiểm tra On-page
    </div>

    <div class="d-flex flex-column gap-2">
      <div
        v-for="item in checks"
        :key="item.key"
        class="d-flex align-start gap-2 text-body-2"
      >
        <VIcon
          :icon="item.passed ? 'tabler-circle-check-filled' : 'tabler-circle-x'"
          :color="item.passed ? 'success' : 'warning'"
          size="18"
          class="mt-1 flex-shrink-0"
        />
        <span :class="item.passed ? 'text-high-emphasis' : 'text-medium-emphasis'">
          {{ item.label }}
        </span>
      </div>
    </div>
  </div>
</template>
