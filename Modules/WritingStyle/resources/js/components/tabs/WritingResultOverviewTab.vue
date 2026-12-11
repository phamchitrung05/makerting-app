<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Tổng quan" bên trong `WritingProfileResultCard.vue`.
  =====================================================================

  Hiển thị góc nhìn tổng hợp kết quả giải mã DNA:
  - Cảnh báo từ AI Agent (nếu có).
  - Hàng 1: Chân dung văn phong & Biểu đồ Radar Lục Giác SVG theo theme Vuexy.
  - Hàng 2: Chỉ số phong cách, Thông số định lượng PHP & Từ khóa nổi bật.
  - Hàng 3: Ví dụ minh họa văn phong (trích dẫn neo giọng) & Quy tắc giữ giọng cốt lõi.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: displayPersonaName, displayPersonaBadge, displaySummary,
  displayPersonaTraits, radarChart, displayLinguisticMetrics,
  displayKeywords, displayExamples, currentExampleQuote, displayApplicationTips.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `dna`, `overrides`, `metrics`, `blueprintSections`,
  `blueprintExtraFields`, `profileName`, `contentTypeLabel`, `warnings`, `readonly`.
  - OUTPUT: Emit `addKeyword` khi bấm nút Thêm từ khóa.
  =====================================================================
-->
<script setup>
import { computed, ref, watch } from 'vue'
import {
  computeRadarChartData,
  formatFieldDisplay,
  readExtraFieldValue,
  readSectionFieldValue,
} from '../../utils/writingDna'

const props = defineProps({
  dna: {
    type: Object,
    required: true,
  },
  overrides: {
    type: Object,
    default: () => ({}),
  },
  metrics: {
    type: Object,
    default: null,
  },
  blueprintSections: {
    type: Object,
    default: () => ({}),
  },
  blueprintExtraFields: {
    type: Object,
    default: () => ({}),
  },
  profileName: {
    type: String,
    default: '',
  },
  contentTypeLabel: {
    type: String,
    default: '',
  },
  warnings: {
    type: Array,
    default: () => [],
  },
  readonly: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['addKeyword'])

const activeExampleId = ref('')

const displayPersonaName = computed(() => props.profileName?.trim() || 'Hồ sơ DNA văn phong')

const displayPersonaBadge = computed(() => {
  if (props.contentTypeLabel)
    return props.contentTypeLabel

  const roleSpec = props.blueprintSections?.persona_stance?.fields?.author_role
  const roleVal = readSectionFieldValue(props.dna, 'persona_stance', 'author_role', roleSpec, props.overrides)

  return roleVal ? formatFieldDisplay(roleSpec, roleVal) : 'Writing Profile'
})

const displaySummary = computed(() => {
  const extraSpec = props.blueprintExtraFields?.style_summary || {}

  return readExtraFieldValue(props.dna, 'style_summary', extraSpec, props.overrides) || 'Chưa có tóm tắt chân dung.'
})

const displayPersonaTraits = computed(() => {
  const tags = readExtraFieldValue(props.dna, 'tag_suggestions', props.blueprintExtraFields?.tag_suggestions, props.overrides)

  const attitude = readSectionFieldValue(
    props.dna,
    'tone_emotion',
    'dominant_attitude',
    props.blueprintSections?.tone_emotion?.fields?.dominant_attitude,
    props.overrides,
  )

  const list = []
  if (attitude && typeof attitude === 'string')
    list.push(attitude)
  if (Array.isArray(tags)) {
    for (const t of tags) {
      if (t && !list.includes(t))
        list.push(t)
    }
  }

  return list.slice(0, 5)
})

const radarChart = computed(() => computeRadarChartData(props.dna, props.overrides))

const displayLinguisticMetrics = computed(() => {
  const m = props.metrics
  if (!m || typeof m !== 'object')
    return []

  const pickMetric = (...keys) => {
    for (const k of keys) {
      if (m[k] !== undefined && m[k] !== null && !Number.isNaN(Number(m[k])))
        return Number(m[k])
    }

    return 0
  }

  const pctValue = raw => {
    const val = Number(raw)
    if (Number.isNaN(val))
      return '0%'

    return `${Math.round((val > 0 && val <= 1 ? val * 100 : val) * 10) / 10}%`
  }

  const shortSentencePct = m.sentence_length_distribution?.short_lt_8?.pct ?? m.short_sentence_ratio ?? 0

  return [
    { label: 'Độ dài câu trung bình', value: `${pickMetric('avg_sentence_words', 'avg_words_per_sentence')} từ`, icon: 'tabler-letter-case' },
    { label: 'Đoạn văn trung bình', value: `${pickMetric('avg_paragraph_sentences', 'avg_sentences_per_paragraph')} câu`, icon: 'tabler-align-left' },
    { label: 'Tỷ lệ câu hỏi', value: pctValue(m.question_ratio_pct ?? m.question_ratio ?? 0), icon: 'tabler-help-circle' },
    { label: 'Tỷ lệ câu cảm thán', value: pctValue(m.exclamation_ratio_pct ?? m.exclamation_ratio ?? 0), icon: 'tabler-exclamation-mark' },
    { label: 'Câu ngắn (<8 từ)', value: pctValue(shortSentencePct), icon: 'tabler-bolt' },
  ]
})

const displayKeywords = computed(() => {
  const pool = []
  const tagSug = readExtraFieldValue(props.dna, 'tag_suggestions', props.blueprintExtraFields?.tag_suggestions, props.overrides)
  const fillers = readSectionFieldValue(props.dna, 'lexicon_mechanics', 'particles_and_fillers', props.blueprintSections?.lexicon_mechanics?.fields?.particles_and_fillers, props.overrides)
  const phrases = readSectionFieldValue(props.dna, 'lexicon_mechanics', 'signature_phrases', props.blueprintSections?.lexicon_mechanics?.fields?.signature_phrases, props.overrides)
  const ngrams = Array.isArray(props.metrics?.top_ngrams) ? props.metrics.top_ngrams.map(n => (typeof n === 'string' ? n : n?.term)).filter(Boolean) : []

  for (const src of [tagSug, phrases, fillers, ngrams]) {
    if (Array.isArray(src)) {
      for (const item of src) {
        const clean = String(item || '').trim()
        if (clean && !pool.includes(clean))
          pool.push(clean)
      }
    }
  }

  return pool.slice(0, 12)
})

const displayExamples = computed(() => {
  const anchors = readSectionFieldValue(
    props.dna,
    'guardrails_anchors',
    'style_anchors',
    props.blueprintSections?.guardrails_anchors?.fields?.style_anchors || { type: 'object_list' },
    props.overrides,
  )

  const items = []
  if (Array.isArray(anchors)) {
    anchors.forEach((a, idx) => {
      if (a?.excerpt) {
        items.push({
          id: `anchor_${idx}`,
          label: a.role || `Neo giọng #${idx + 1}`,
          excerpt: a.excerpt,
        })
      }
    })
  }

  const evidences = Array.isArray(props.dna?.evidence) ? props.dna.evidence : []

  evidences.slice(0, 4).forEach((ev, idx) => {
    if (ev?.excerpt && !items.some(i => i.excerpt === ev.excerpt)) {
      items.push({
        id: ev.id || `ev_${idx}`,
        label: `Trích dẫn #${idx + 1}`,
        excerpt: ev.excerpt,
      })
    }
  })

  return items
})

watch(displayExamples, list => {
  if (list.length && !list.some(item => item.id === activeExampleId.value))
    activeExampleId.value = list[0].id
  else if (!list.length)
    activeExampleId.value = ''
}, { immediate: true })

const currentExampleQuote = computed(() => {
  return displayExamples.value.find(item => item.id === activeExampleId.value) || displayExamples.value[0] || null
})

const displayApplicationTips = computed(() => {
  const mustKeep = readSectionFieldValue(
    props.dna,
    'guardrails_anchors',
    'must_keep',
    props.blueprintSections?.guardrails_anchors?.fields?.must_keep || { type: 'tags' },
    props.overrides,
  )

  return Array.isArray(mustKeep) ? mustKeep.slice(0, 5) : []
})
</script>

<template>
  <div>
    <VAlert
      v-if="warnings.length"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-4"
    >
      <div
        v-for="(w, idx) in warnings"
        :key="idx"
        class="text-body-2"
      >
        • {{ w }}
      </div>
    </VAlert>

    <!-- Hàng 1: Chân dung văn phong & Biểu đồ Radar DNA -->
    <VRow class="mb-4">
      <VCol
        cols="12"
        md="6"
      >
        <div class="border rounded pa-4 h-100 d-flex flex-column justify-space-between">
          <div>
            <div class="d-flex align-center mb-3">
              <VIcon
                icon="tabler-user"
                color="primary"
                size="18"
                class="me-2"
              />
              <span class="text-body-1 font-weight-medium">
                Chân dung văn phong
              </span>
            </div>

            <div class="d-flex align-start gap-3 mb-4">
              <VAvatar
                color="primary"
                variant="tonal"
                size="64"
                rounded
                class="flex-shrink-0"
              >
                <VIcon
                  icon="tabler-sparkles"
                  size="30"
                />
              </VAvatar>

              <div
                class="flex-grow-1"
                style="min-inline-size: 0;"
              >
                <div class="d-flex align-center flex-wrap gap-2 mb-1">
                  <span class="text-subtitle-1 font-weight-medium">
                    {{ displayPersonaName }}
                  </span>
                  <VChip
                    size="x-small"
                    color="primary"
                    variant="tonal"
                    class="writing-wrap-chip"
                  >
                    {{ displayPersonaBadge }}
                  </VChip>
                </div>

                <p class="text-body-2 text-medium-emphasis mb-0">
                  {{ displaySummary }}
                </p>
              </div>
            </div>
          </div>

          <div
            v-if="displayPersonaTraits.length"
            class="d-flex flex-wrap gap-2"
          >
            <VChip
              v-for="trait in displayPersonaTraits"
              :key="trait"
              size="x-small"
              color="primary"
              variant="tonal"
              class="writing-wrap-chip"
            >
              {{ trait }}
            </VChip>
          </div>
        </div>
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <div class="border rounded pa-4 h-100">
          <div class="d-flex align-center mb-2">
            <VIcon
              icon="tabler-dna"
              color="primary"
              size="18"
              class="me-2"
            />
            <span class="text-body-1 font-weight-medium">
              DNA văn phong
            </span>
            <span class="text-caption text-medium-emphasis ms-1">
              (điểm từ DNA thật)
            </span>
          </div>

          <!-- Biểu đồ Radar Lục Giác dùng biến theme Vuexy -->
          <div class="d-flex justify-center align-center">
            <svg
              viewBox="0 0 320 232"
              class="radar-svg"
            >
              <polygon
                points="160,42 225,79.5 225,154.5 160,192 95,154.5 95,79.5"
                class="radar-ring-outer"
              />
              <polygon
                points="160,67 203,92 203,142 160,167 117,142 117,92"
                class="radar-ring-inner"
              />
              <polygon
                points="160,92 182,104.5 182,129.5 160,142 138,129.5 138,104.5"
                class="radar-ring-inner"
              />

              <line
                x1="160"
                y1="117"
                x2="160"
                y2="42"
                class="radar-axis"
              />
              <line
                x1="160"
                y1="117"
                x2="225"
                y2="79.5"
                class="radar-axis"
              />
              <line
                x1="160"
                y1="117"
                x2="225"
                y2="154.5"
                class="radar-axis"
              />
              <line
                x1="160"
                y1="117"
                x2="160"
                y2="192"
                class="radar-axis"
              />
              <line
                x1="160"
                y1="117"
                x2="95"
                y2="154.5"
                class="radar-axis"
              />
              <line
                x1="160"
                y1="117"
                x2="95"
                y2="79.5"
                class="radar-axis"
              />

              <polygon
                :points="radarChart.pointsString"
                class="radar-area"
              />

              <circle
                v-for="(dot, dIdx) in radarChart.dots"
                :key="dIdx"
                :cx="dot.cx"
                :cy="dot.cy"
                r="3.5"
                class="radar-dot"
              />

              <template
                v-for="(axis, aIdx) in radarChart.axes"
                :key="`lbl-${aIdx}`"
              >
                <text
                  :x="axis.x"
                  :y="axis.yLabel"
                  :text-anchor="axis.anchor"
                  class="text-caption radar-label"
                >{{ axis.label }}</text>
                <text
                  :x="axis.x"
                  :y="axis.yPct"
                  :text-anchor="axis.anchor"
                  class="text-caption font-weight-medium radar-value"
                >{{ axis.pct }}%</text>
              </template>
            </svg>
          </div>
        </div>
      </VCol>
    </VRow>

    <!-- Hàng 2: 3 cột (Chỉ số phong cách | Thông số tổng quan | Từ khóa nổi bật) -->
    <VRow class="mb-4">
      <VCol
        cols="12"
        md="4"
      >
        <div class="border rounded pa-4 h-100">
          <div class="d-flex align-center mb-3">
            <VIcon
              icon="tabler-adjustments"
              color="primary"
              size="18"
              class="me-2"
            />
            <span class="text-body-2 font-weight-medium">
              Chỉ số phong cách
            </span>
          </div>

          <div class="d-flex flex-column gap-3">
            <div
              v-for="bar in radarChart.styleBars"
              :key="bar.label"
            >
              <div class="d-flex align-center justify-space-between text-caption mb-1">
                <span class="d-inline-flex align-center text-truncate me-2">
                  <VIcon
                    :icon="bar.icon"
                    :color="bar.color"
                    size="14"
                    class="me-1 flex-shrink-0"
                  />
                  <span class="text-truncate">{{ bar.label }}</span>
                </span>
                <span class="font-weight-medium">{{ bar.percent }}%</span>
              </div>
              <VProgressLinear
                :model-value="bar.percent"
                :color="bar.color"
                height="5"
                rounded
              />
            </div>
          </div>
        </div>
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <div class="border rounded pa-4 h-100">
          <div class="d-flex align-center mb-3">
            <VIcon
              icon="tabler-chart-bar"
              color="primary"
              size="18"
              class="me-2"
            />
            <span class="text-body-2 font-weight-medium">
              Thông số tổng quan
            </span>
          </div>

          <div
            v-if="displayLinguisticMetrics.length"
            class="d-flex flex-column gap-3"
          >
            <div
              v-for="metric in displayLinguisticMetrics"
              :key="metric.label"
              class="d-flex align-center justify-space-between text-caption"
            >
              <span class="d-inline-flex align-center text-medium-emphasis text-truncate me-2">
                <VIcon
                  :icon="metric.icon"
                  color="primary"
                  size="15"
                  class="me-2 flex-shrink-0"
                />
                <span class="text-truncate">{{ metric.label }}</span>
              </span>
              <span class="font-weight-medium text-no-wrap">
                {{ metric.value }}
              </span>
            </div>
          </div>
          <div
            v-else
            class="text-caption text-medium-emphasis"
          >
            Chưa có số liệu định lượng.
          </div>
        </div>
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <div class="border rounded pa-4 h-100">
          <div class="d-flex align-center mb-3">
            <VIcon
              icon="tabler-hash"
              color="primary"
              size="18"
              class="me-2"
            />
            <span class="text-body-2 font-weight-medium">
              Từ khóa nổi bật
            </span>
          </div>

          <div class="d-flex flex-wrap gap-2">
            <VChip
              v-for="kw in displayKeywords"
              :key="kw"
              size="x-small"
              color="primary"
              variant="tonal"
              class="writing-wrap-chip"
            >
              {{ kw }}
            </VChip>

            <VChip
              v-if="!readonly"
              size="x-small"
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-plus"
              class="cursor-pointer flex-shrink-0"
              @click="emit('addKeyword')"
            >
              Thêm
            </VChip>

            <span
              v-if="!displayKeywords.length"
              class="text-caption text-medium-emphasis"
            >
              Chưa có từ khóa nổi bật.
            </span>
          </div>
        </div>
      </VCol>
    </VRow>

    <!-- Hàng 3: Ví dụ minh họa văn phong & Quy tắc giữ giọng cốt lõi -->
    <VRow>
      <VCol
        cols="12"
        md="6"
      >
        <div class="border rounded pa-4 h-100 d-flex flex-column justify-space-between">
          <div>
            <div class="d-flex align-center mb-3">
              <VIcon
                icon="tabler-quote"
                color="primary"
                size="18"
                class="me-2"
              />
              <span class="text-body-2 font-weight-medium">
                Ví dụ minh họa văn phong
              </span>
            </div>

            <div
              v-if="displayExamples.length"
              class="d-flex flex-wrap gap-2 mb-4"
            >
              <VChip
                v-for="ex in displayExamples"
                :key="ex.id"
                size="x-small"
                :color="activeExampleId === ex.id ? 'primary' : 'secondary'"
                :variant="activeExampleId === ex.id ? 'flat' : 'tonal'"
                class="cursor-pointer writing-wrap-chip"
                @click="activeExampleId = ex.id"
              >
                {{ ex.label }}
              </VChip>
            </div>
          </div>

          <div
            v-if="currentExampleQuote"
            class="quote-highlight-box rounded pa-3"
          >
            <div class="d-flex align-start gap-2">
              <VIcon
                icon="tabler-quote"
                color="primary"
                size="18"
                class="flex-shrink-0"
              />
              <p class="text-body-2 mb-0">
                “{{ currentExampleQuote.excerpt }}”
              </p>
            </div>
          </div>
          <div
            v-else
            class="text-caption text-medium-emphasis"
          >
            Chưa có câu trích nguyên văn từ bài mẫu.
          </div>
        </div>
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <div class="border rounded pa-4 h-100">
          <div class="d-flex align-center mb-3">
            <VIcon
              icon="tabler-bulb"
              color="primary"
              size="18"
              class="me-2"
            />
            <span class="text-body-2 font-weight-medium">
              Quy tắc giữ giọng cốt lõi
            </span>
          </div>

          <div
            v-if="displayApplicationTips.length"
            class="d-flex flex-column gap-3"
          >
            <div
              v-for="(tip, idx) in displayApplicationTips"
              :key="idx"
              class="d-flex align-start text-body-2"
            >
              <VIcon
                icon="tabler-circle-check"
                color="success"
                size="18"
                class="me-2 flex-shrink-0"
              />
              <span>{{ tip }}</span>
            </div>
          </div>
          <div
            v-else
            class="text-caption text-medium-emphasis"
          >
            Chưa có quy tắc giữ giọng cốt lõi.
          </div>
        </div>
      </VCol>
    </VRow>
  </div>
</template>

<style scoped>
.radar-svg {
  inline-size: 100%;
  max-inline-size: 310px;
  overflow: visible;
}

.radar-ring-outer {
  fill: rgba(var(--v-theme-primary), 0.04);
  stroke: rgba(var(--v-border-color), var(--v-border-opacity));
  stroke-width: 1;
}

.radar-ring-inner,
.radar-axis {
  fill: none;
  stroke: rgba(var(--v-border-color), var(--v-border-opacity));
  stroke-width: 1;
}

.radar-area {
  fill: rgba(var(--v-theme-primary), 0.22);
  stroke: rgb(var(--v-theme-primary));
  stroke-width: 2;
}

.radar-dot {
  fill: rgb(var(--v-theme-primary));
}

.radar-label {
  fill: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.radar-value {
  fill: rgb(var(--v-theme-primary));
}

.quote-highlight-box {
  background: rgba(var(--v-theme-primary), 0.08);
  border: 1px solid rgba(var(--v-theme-primary), 0.22);
}
</style>
