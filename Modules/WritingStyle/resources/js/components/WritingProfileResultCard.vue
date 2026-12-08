<!--
  =====================================================================
  CHỨC NĂNG FILE: Card kết quả 9 Tab Thông tin văn phong (Writing Profile):
  nối dữ liệu thật từ Backend & hiển thị icon AI chờ giải mã khi chưa có DNA.
  =====================================================================

  - Khi chưa có dữ liệu DNA thật (`!dna`): 9 tab giữ trạng thái rỗng kèm
  icon AI để người dùng nạp mẫu và bấm Chạy Agent.
  - Khi đang chạy AI (`analyzing === true`): hiển thị trạng thái đang giải mã.
  - Khi có dữ liệu thật (`dna` từ API hoặc `AnalyzeWritingProfileJob`):
  + Tab `overview`: Chân dung thật (`style_summary`, `author_role`, `traits`),
  Radar SVG động (`computeRadarChartData`), Chỉ số phong cách thật,
  Thông số định lượng PHP thật (`metrics`), Từ khóa nổi bật thật,
  Ví dụ trích dẫn thật (`style_anchors` + `evidence`) & Quy tắc giữ giọng.
  + 7 Tab DNA (`persona_stance` .. `guardrails_anchors`): Tự động render từ
  `blueprint.sections` qua `DnaFieldRenderer.vue`, cho phép chỉnh tay
  vào `overrides_json` hoặc chỉ đọc (`readonly`).
  + Tab `evidence`: Kịch bản theo kênh (`channel_adaptations`) &
  danh sách trích dẫn nguyên văn (`evidence[]`) đã kiểm chứng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : dna, overrides, metrics, blueprint, profileName, contentTypeLabel,
  warnings, analyzing, readonly.
  - OUTPUT: Emit `update:overrides` khi người dùng tinh chỉnh field DNA.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import {
  buildEvidenceMap,
  computeRadarChartData,
  formatFieldDisplay,
  readExtraFieldValue,
  readFieldMeta,
  readSectionFieldValue,
  resolvePlatformVisual,
  writingConfidenceToPercent,
} from '../utils/writingDna'
import DnaFieldRenderer from './DnaFieldRenderer.vue'
import '../styles/writingChips.css'

const props = defineProps({
  dna: {
    type: Object,
    default: null,
  },
  overrides: {
    type: Object,
    default: () => ({}),
  },
  metrics: {
    type: Object,
    default: null,
  },
  blueprint: {
    type: Object,
    default: null,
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
  analyzing: {
    type: Boolean,
    default: false,
  },
  readonly: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:overrides'])

const snackbar = useSnackbar()

const activeProfileTab = ref('overview')
const activeExampleId = ref('')

const DEFAULT_TABS = [
  { value: 'overview', label: 'Tổng quan', icon: 'tabler-sparkles' },
  { value: 'persona_stance', label: 'Vai vế', icon: 'tabler-user-check' },
  { value: 'tone_emotion', label: 'Giọng & Cảm xúc', icon: 'tabler-adjustments-horizontal' },
  { value: 'syntax_cadence', label: 'Nhịp & Cú pháp', icon: 'tabler-wave-saw-tool' },
  { value: 'lexicon_mechanics', label: 'Từ vựng & Dấu câu', icon: 'tabler-typography' },
  { value: 'rhetoric_reasoning', label: 'Lập luận', icon: 'tabler-brain' },
  { value: 'discourse_structure', label: 'Kiến trúc bài', icon: 'tabler-layout-list' },
  { value: 'guardrails_anchors', label: 'Ranh giới & Neo giọng', icon: 'tabler-shield-check' },
  { value: 'evidence', label: 'Bằng chứng & Kênh', icon: 'tabler-quote' },
]

const EMPTY_TAB_HINTS = {
  overview: 'Nạp 1–5 bài viết mẫu bên trái và bấm Chạy Agent để AI giải mã chân dung, biểu đồ Radar và chỉ số định lượng.',
  persona_stance: 'AI sẽ phân tích vai vế giao tiếp, cách tự xưng, cách gọi độc giả và khoảng cách giao tiếp.',
  tone_emotion: 'AI sẽ chấm 5 thang lưỡng cực giọng điệu (-2..+2), năng lượng cảm xúc và điểm chạm đồng cảm.',
  syntax_cadence: 'AI sẽ giải mã nhịp câu, thói quen cú pháp tiếng Việt và nhịp ngắt đoạn đặc trưng.',
  lexicon_mechanics: 'AI sẽ trích xuất hư từ, cụm cửa miệng, từ chuyển ý và thói quen dùng dấu câu.',
  rhetoric_reasoning: 'AI sẽ phân tích mạch tư duy lập luận, cách dẫn chứng và xử lý phản biện.',
  discourse_structure: 'AI sẽ nhận diện mô thức Mở bài (Hook), Kết bài/CTA và công thức dẫn nhịp toàn bài.',
  article_architecture: 'AI sẽ giải mã cấu trúc Sapo mở bài, hệ đề mục H2/H3, độ sâu phân tích và cách kết bài viết dài.',
  social_engagement: 'AI sẽ giải mã Hook 3 dòng đầu, nhịp ngắt dòng mobile, thói quen hashtag và CTA kéo tương tác.',
  video_production_flow: 'AI sẽ giải mã Hook giữ chân 3 giây đầu, nhịp văn nói, chỉ dẫn B-roll/text và CTA cuối video.',
  sales_consultation_flow: 'AI sẽ giải mã cách mở lời chào, hỏi khai thác nhu cầu, trình bày giá trị sản phẩm và chốt bước tiếp theo.',
  objection_and_trust: 'AI sẽ phân tích cách xử lý từ chối (giá/chần chừ), bảo chứng niềm tin và nguyên tắc tư vấn viên.',
  guardrails_anchors: 'AI sẽ đúc kết quy tắc giữ giọng, điều cần tránh, dữ kiện riêng cần cách ly và câu neo giọng.',
  evidence: 'AI sẽ tổng hợp kịch bản chuyển thể theo từng kênh và danh sách trích dẫn nguyên văn đã kiểm chứng.',
}

const hasRealDna = computed(() => Boolean(props.dna && typeof props.dna === 'object' && Object.keys(props.dna).length > 0))

const blueprintSections = computed(() => {
  const sections = props.blueprint?.sections

  return (sections && typeof sections === 'object') ? sections : {}
})

const blueprintExtraFields = computed(() => {
  const extras = props.blueprint?.extra_fields

  return (extras && typeof extras === 'object') ? extras : {}
})

const profileTabs = computed(() => {
  const entries = Object.entries(blueprintSections.value)
  if (!entries.length)
    return DEFAULT_TABS

  return [
    { value: 'overview', label: 'Tổng quan', icon: 'tabler-sparkles' },
    ...entries.map(([key, sec]) => ({
      value: key,
      label: sec.tab_label || sec.label || key,
      icon: sec.icon || 'tabler-dna',
    })),
    { value: 'evidence', label: 'Bằng chứng & Kênh', icon: 'tabler-quote' },
  ]
})

watch(profileTabs, next => {
  if (!next.some(t => t.value === activeProfileTab.value))
    activeProfileTab.value = 'overview'
})

function getEmptyTabHint(tabValue) {
  return EMPTY_TAB_HINTS[tabValue] || 'Bấm Chạy Agent ở cột bên trái để AI tự động trích xuất dữ liệu DNA.'
}

// Dữ liệu Tổng quan thật từ Backend DNA + metrics
const displayPersonaName = computed(() => {
  return props.profileName?.trim() || 'Hồ sơ DNA văn phong'
})

const displayPersonaBadge = computed(() => {
  if (props.contentTypeLabel)
    return props.contentTypeLabel

  const roleSpec = blueprintSections.value?.persona_stance?.fields?.author_role
  const roleVal = readSectionFieldValue(props.dna, 'persona_stance', 'author_role', roleSpec, props.overrides)

  return roleVal ? formatFieldDisplay(roleSpec, roleVal) : 'Writing Profile'
})

const displaySummary = computed(() => {
  const extraSpec = blueprintExtraFields.value.style_summary || {}

  return readExtraFieldValue(props.dna, 'style_summary', extraSpec, props.overrides) || 'Chưa có tóm tắt chân dung.'
})

const displayConfidencePct = computed(() => {
  return writingConfidenceToPercent(props.dna?.confidence)
})

const displayPersonaTraits = computed(() => {
  const tags = readExtraFieldValue(props.dna, 'tag_suggestions', blueprintExtraFields.value.tag_suggestions, props.overrides)

  const attitude = readSectionFieldValue(
    props.dna,
    'tone_emotion',
    'dominant_attitude',
    blueprintSections.value?.tone_emotion?.fields?.dominant_attitude,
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

const radarChart = computed(() => {
  return computeRadarChartData(props.dna, props.overrides)
})

const displayLinguisticMetrics = computed(() => {
  const m = props.metrics
  if (!m || typeof m !== 'object')
    return []

  const pct = key => {
    const val = Number(m[key])
    if (Number.isNaN(val))
      return '0%'

    return `${Math.round((val <= 1 ? val * 100 : val) * 10) / 10}%`
  }

  return [
    { label: 'Độ dài câu trung bình', value: `${Number(m.avg_words_per_sentence ?? 0)} từ`, icon: 'tabler-letter-case' },
    { label: 'Đoạn văn trung bình', value: `${Number(m.avg_sentences_per_paragraph ?? 0)} câu`, icon: 'tabler-align-left' },
    { label: 'Tỷ lệ câu hỏi', value: pct('question_ratio'), icon: 'tabler-help-circle' },
    { label: 'Tỷ lệ câu cảm thán', value: pct('exclamation_ratio'), icon: 'tabler-exclamation-mark' },
    { label: 'Câu ngắn (<8 từ)', value: pct('short_sentence_ratio'), icon: 'tabler-bolt' },
  ]
})

const displayKeywords = computed(() => {
  const pool = []
  const tagSug = readExtraFieldValue(props.dna, 'tag_suggestions', blueprintExtraFields.value.tag_suggestions, props.overrides)
  const fillers = readSectionFieldValue(props.dna, 'lexicon_mechanics', 'particles_and_fillers', blueprintSections.value?.lexicon_mechanics?.fields?.particles_and_fillers, props.overrides)
  const phrases = readSectionFieldValue(props.dna, 'lexicon_mechanics', 'signature_phrases', blueprintSections.value?.lexicon_mechanics?.fields?.signature_phrases, props.overrides)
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
    blueprintSections.value?.guardrails_anchors?.fields?.style_anchors || { type: 'object_list' },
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
    blueprintSections.value?.guardrails_anchors?.fields?.must_keep || { type: 'tags' },
    props.overrides,
  )

  return Array.isArray(mustKeep) ? mustKeep.slice(0, 5) : []
})

const displayChannelAdaptations = computed(() => {
  const raw = readExtraFieldValue(props.dna, 'channel_adaptations', blueprintExtraFields.value.channel_adaptations, props.overrides)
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

const evidenceMap = computed(() => buildEvidenceMap(props.dna))

function sectionValue(sectionKey, fieldKey, spec) {
  return readSectionFieldValue(props.dna, sectionKey, fieldKey, spec, props.overrides)
}

function sectionMeta(sectionKey, fieldKey, spec) {
  return readFieldMeta(props.dna, sectionKey, fieldKey, spec, props.overrides)
}

function cloneOverrides() {
  try {
    return JSON.parse(JSON.stringify(props.overrides || {}))
  } catch {
    return {}
  }
}

function handleSectionFieldChange(sectionKey, fieldKey, newValue) {
  if (props.readonly)
    return

  const next = cloneOverrides()
  if (!next[sectionKey] || typeof next[sectionKey] !== 'object')
    next[sectionKey] = {}

  next[sectionKey][fieldKey] = newValue
  emit('update:overrides', next)
}

function handleSectionFieldReset(sectionKey, fieldKey) {
  if (props.readonly)
    return

  const next = cloneOverrides()
  if (next[sectionKey] && typeof next[sectionKey] === 'object') {
    delete next[sectionKey][fieldKey]
    if (Object.keys(next[sectionKey]).length === 0)
      delete next[sectionKey]
  }

  emit('update:overrides', next)
}

function addKeyword() {
  activeProfileTab.value = 'lexicon_mechanics'
  snackbar.info('Chuyển sang tab Từ vựng & Dấu câu để bổ sung từ khóa/cụm cửa miệng.')
}
</script>

<template>
  <VCard class="h-100">
    <VCardItem>
      <template #prepend>
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
          size="38"
        >
          <VIcon
            icon="tabler-book"
            size="20"
          />
        </VAvatar>
      </template>

      <VCardTitle class="text-subtitle-1 font-weight-medium">
        Thông tin văn phong (Writing Profile)
      </VCardTitle>
      <VCardSubtitle class="text-body-2">
        {{ hasRealDna ? 'Kết quả phân tích 7 trục DNA thật từ Backend — có thể chỉnh sửa trực tiếp từng tiêu chí.' : 'Chưa có dữ liệu phân tích DNA — nạp 1–5 bài mẫu bên trái và bấm Chạy Agent.' }}
      </VCardSubtitle>

      <template #append>
        <VChip
          size="small"
          :color="hasRealDna && !analyzing ? 'success' : 'primary'"
          variant="tonal"
          :prepend-icon="hasRealDna && !analyzing ? 'tabler-circle-check' : 'tabler-sparkles'"
          class="flex-shrink-0 writing-wrap-chip"
        >
          <template v-if="analyzing">
            Đang phân tích
          </template>
          <template v-else-if="hasRealDna">
            Tin cậy {{ displayConfidencePct }}%
          </template>
          <template v-else>
            Chờ AI giải mã
          </template>
        </VChip>
      </template>
    </VCardItem>

    <VCardText>
      <!-- Thanh 9 Tabs khớp Backend (`Tổng quan` + 7 trục DNA + `Bằng chứng & Kênh`) -->
      <VTabs
        v-model="activeProfileTab"
        show-arrows
      >
        <VTab
          v-for="tab in profileTabs"
          :key="tab.value"
          :value="tab.value"
        >
          <VIcon
            :icon="tab.icon"
            size="18"
            class="me-2"
          />
          {{ tab.label }}
        </VTab>
      </VTabs>

      <VDivider class="my-4" />

      <!-- Trạng thái đang chạy Agent -->
      <div
        v-if="analyzing"
        class="py-12 text-center"
      >
        <VProgressCircular
          indeterminate
          color="primary"
          size="48"
          class="mb-4"
        />
        <div class="text-subtitle-1 font-weight-medium mb-1">
          AI Agent đang giải mã 7 trục DNA văn phong...
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Hệ thống đang đo chỉ số định lượng, kiểm chứng bằng chứng nguyên văn và biên dịch System Prompt.
        </div>
      </div>

      <!-- Trạng thái rỗng trước khi chạy AI: 9 tab hiển thị icon AI chờ dữ liệu -->
      <VWindow
        v-else-if="!hasRealDna"
        v-model="activeProfileTab"
      >
        <VWindowItem
          v-for="tab in profileTabs"
          :key="tab.value"
          :value="tab.value"
        >
          <div class="ai-empty-state border rounded pa-10 text-center">
            <VAvatar
              color="primary"
              variant="tonal"
              size="64"
              rounded="lg"
              class="mb-4"
            >
              <VIcon
                icon="tabler-sparkles"
                size="32"
              />
            </VAvatar>

            <div class="text-subtitle-1 font-weight-medium mb-1">
              {{ tab.label }} — Chờ AI phân tích
            </div>
            <div class="text-body-2 text-medium-emphasis mx-auto ai-empty-hint">
              {{ getEmptyTabHint(tab.value) }}
            </div>
          </div>
        </VWindowItem>
      </VWindow>

      <!-- Trạng thái đã có DNA thật từ Backend -->
      <VWindow
        v-else
        v-model="activeProfileTab"
      >
        <!-- TAB 0: TỔNG QUAN -->
        <VWindowItem value="overview">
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
                    @click="addKeyword"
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
        </VWindowItem>

        <!-- 7 TAB DNA ĐỘNG TỪ BLUEPRINT -->
        <template v-if="Object.keys(blueprintSections).length">
          <VWindowItem
            v-for="(section, sectionKey) in blueprintSections"
            :key="sectionKey"
            :value="sectionKey"
          >
            <div class="text-subtitle-1 font-weight-medium mb-1">
              {{ section.label }}
            </div>
            <div
              v-if="section.description"
              class="text-body-2 text-medium-emphasis mb-4"
            >
              {{ section.description }}
            </div>

            <VRow>
              <VCol
                v-for="(spec, fieldKey) in (section.fields || {})"
                :key="fieldKey"
                cols="12"
                :md="Number(spec?.ui?.cols || 12)"
              >
                <DnaFieldRenderer
                  :field-key="fieldKey"
                  :spec="spec"
                  :model-value="sectionValue(sectionKey, fieldKey, spec)"
                  :meta="sectionMeta(sectionKey, fieldKey, spec)"
                  :evidence-map="evidenceMap"
                  :readonly="readonly"
                  @update:model-value="val => handleSectionFieldChange(sectionKey, fieldKey, val)"
                  @reset="handleSectionFieldReset(sectionKey, fieldKey)"
                />
              </VCol>
            </VRow>
          </VWindowItem>
        </template>

        <template v-else>
          <VWindowItem
            v-for="tab in profileTabs.filter(t => t.value !== 'overview' && t.value !== 'evidence')"
            :key="tab.value"
            :value="tab.value"
          >
            <div class="border rounded pa-8 text-center text-body-2 text-medium-emphasis">
              Đang nạp cấu trúc Blueprint cho trục {{ tab.label }}...
            </div>
          </VWindowItem>
        </template>

        <!-- TAB 8: BẰNG CHỨNG & KÊNH -->
        <VWindowItem value="evidence">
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
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.ai-empty-hint {
  max-inline-size: 460px;
}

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
