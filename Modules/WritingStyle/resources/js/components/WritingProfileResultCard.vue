<!--
  =====================================================================
  CHỨC NĂNG FILE: Card kết quả 9 Tab Thông tin văn phong (Shell gọn).
  =====================================================================

  Điều phối thanh tab (`Tổng quan` + các trục DNA động từ Blueprint + `Bằng chứng & Kênh`),
  trạng thái đang giải mã/rỗng và gắn 3 component tab chuyên biệt trong `components/tabs/`:
  - `WritingResultOverviewTab.vue`
  - `WritingResultSectionTab.vue`
  - `WritingResultEvidenceTab.vue`

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: hasRealDna, blueprintSections, blueprintExtraFields, profileTabs,
  displayConfidencePct, evidenceMap.
  - Functions: getEmptyTabHint, handleSectionFieldChange, handleSectionFieldReset, addKeyword.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : dna, overrides, metrics, blueprint, profileName, contentTypeLabel,
  warnings, analyzing, readonly.
  - OUTPUT: Emit `update:overrides` khi người dùng tinh chỉnh field DNA.
  =====================================================================
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import {
  WRITING_RESULT_DEFAULT_TABS,
  WRITING_RESULT_EMPTY_TAB_HINTS,
} from '../data/writingStyleStaticData'
import {
  buildEvidenceMap,
  writingConfidenceToPercent,
} from '../utils/writingDna'
import WritingResultEvidenceTab from './tabs/WritingResultEvidenceTab.vue'
import WritingResultOverviewTab from './tabs/WritingResultOverviewTab.vue'
import WritingResultSectionTab from './tabs/WritingResultSectionTab.vue'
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
    return WRITING_RESULT_DEFAULT_TABS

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

const displayConfidencePct = computed(() => writingConfidenceToPercent(props.dna?.confidence))

const evidenceMap = computed(() => buildEvidenceMap(props.dna))

function getEmptyTabHint(tabValue) {
  return WRITING_RESULT_EMPTY_TAB_HINTS[tabValue] || 'Bấm Chạy Agent ở cột bên trái để AI tự động trích xuất dữ liệu DNA.'
}

function cloneOverrides() {
  try {
    return JSON.parse(JSON.stringify(props.overrides || {}))
  } catch {
    return {}
  }
}

/**
 * CHỨC NĂNG: Cập nhật giá trị ghi đè (override) cho một trường DNA cụ thể.
 */
function handleSectionFieldChange(sectionKey, fieldKey, newValue) {
  if (props.readonly)
    return

  const next = cloneOverrides()
  if (!next[sectionKey] || typeof next[sectionKey] !== 'object')
    next[sectionKey] = {}

  next[sectionKey][fieldKey] = newValue
  emit('update:overrides', next)
}

/**
 * CHỨC NĂNG: Xóa giá trị ghi đè (override) để khôi phục giá trị gốc AI giải mã.
 */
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

/**
 * CHỨC NĂNG: Điều hướng nhanh sang tab Từ vựng & Dấu câu để bổ sung từ khóa.
 */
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
      <!-- Thanh Tabs khớp Backend (`Tổng quan` + 7 trục DNA + `Bằng chứng & Kênh`) -->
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

      <!-- Trạng thái rỗng trước khi chạy AI -->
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
        <VWindowItem value="overview">
          <WritingResultOverviewTab
            :dna="dna"
            :overrides="overrides"
            :metrics="metrics"
            :blueprint-sections="blueprintSections"
            :blueprint-extra-fields="blueprintExtraFields"
            :profile-name="profileName"
            :content-type-label="contentTypeLabel"
            :warnings="warnings"
            :readonly="readonly"
            @add-keyword="addKeyword"
          />
        </VWindowItem>

        <template v-if="Object.keys(blueprintSections).length">
          <VWindowItem
            v-for="(section, sectionKey) in blueprintSections"
            :key="sectionKey"
            :value="sectionKey"
          >
            <WritingResultSectionTab
              :section-key="sectionKey"
              :section="section"
              :dna="dna"
              :overrides="overrides"
              :evidence-map="evidenceMap"
              :readonly="readonly"
              @change-field="handleSectionFieldChange"
              @reset-field="handleSectionFieldReset"
            />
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

        <VWindowItem value="evidence">
          <WritingResultEvidenceTab
            :dna="dna"
            :overrides="overrides"
            :blueprint-extra-fields="blueprintExtraFields"
          />
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.ai-empty-hint {
  max-inline-size: 460px;
}
</style>
