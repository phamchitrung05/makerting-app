<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Tổng quan" bên trong `WritingProfileDetailDialog.vue`.
  =====================================================================

  Hiển thị 5 khối thông tin có thể mở rộng/thu gọn mượt mà:
  1. Tổng quan văn phong, danh mục/thẻ và các chỉ số định lượng PHP.
  2. Quy tắc giữ giọng (Must keep), điều tránh phá giọng, dữ kiện cách ly,
  nhịp bài viết và đoạn trích neo giọng (Style Anchors).
  3. Danh sách bài viết mẫu nguồn đính kèm.
  4. Gợi ý chuyển thể theo kênh (nếu có).
  5. System Prompt DNA biên dịch sẵn kèm nút sao chép.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: styleSummaryText, mustKeepList, antiPatternsList,
  sourceSpecificItems, styleAnchorsList, bodyProgressionText,
  channelAdaptations, overviewSectionKeys, allOverviewExpanded.
  - Functions: toggleOverviewSection, toggleAllOverviewSections,
  resetCollapse (expose cho dialog cha).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `profile`, `blueprint`, `dnaData`, `overridesData`,
  `samplesList`, `metricsCards`.
  - OUTPUT: Emit `copy(text, label)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive } from 'vue'
import { readExtraFieldValue, readSectionFieldValue } from '../../utils/writingDna'

const props = defineProps({
  profile: {
    type: Object,
    required: true,
  },
  blueprint: {
    type: Object,
    default: null,
  },
  dnaData: {
    type: Object,
    default: null,
  },
  overridesData: {
    type: Object,
    default: null,
  },
  samplesList: {
    type: Array,
    default: () => [],
  },
  metricsCards: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['copy'])

const expandedOverviewSections = reactive({
  overview: false,
  guardrails: false,
  samples: false,
  channels: false,
  prompt: false,
})

const styleSummaryText = computed(() => {
  if (props.profile?.description)
    return props.profile.description

  const extraSpec = props.blueprint?.extra_fields?.style_summary || {}
  const fromDna = readExtraFieldValue(props.dnaData, 'style_summary', extraSpec, props.overridesData)

  return fromDna || 'Chưa có mô tả cho hồ sơ này.'
})

const mustKeepList = computed(() => {
  const spec = props.blueprint?.sections?.guardrails_anchors?.fields?.must_keep || { type: 'tags' }
  const val = readSectionFieldValue(props.dnaData, 'guardrails_anchors', 'must_keep', spec, props.overridesData)

  return Array.isArray(val) ? val : []
})

const antiPatternsList = computed(() => {
  const spec = props.blueprint?.sections?.guardrails_anchors?.fields?.anti_patterns || { type: 'tags' }
  const val = readSectionFieldValue(props.dnaData, 'guardrails_anchors', 'anti_patterns', spec, props.overridesData)

  return Array.isArray(val) ? val : []
})

const sourceSpecificItems = computed(() => {
  const spec = props.blueprint?.sections?.guardrails_anchors?.fields?.source_specific_items || { type: 'tags' }
  const val = readSectionFieldValue(props.dnaData, 'guardrails_anchors', 'source_specific_items', spec, props.overridesData)

  return Array.isArray(val) ? val : []
})

const styleAnchorsList = computed(() => {
  const spec = props.blueprint?.sections?.guardrails_anchors?.fields?.style_anchors || { type: 'object_list' }
  const val = readSectionFieldValue(props.dnaData, 'guardrails_anchors', 'style_anchors', spec, props.overridesData)

  return Array.isArray(val) ? val.filter(item => item?.excerpt) : []
})

const bodyProgressionText = computed(() => {
  const spec = props.blueprint?.sections?.discourse_structure?.fields?.body_progression || { type: 'textarea', supports_state: true }
  const val = readSectionFieldValue(props.dnaData, 'discourse_structure', 'body_progression', spec, props.overridesData)

  return typeof val === 'string' ? val.trim() : ''
})

const channelAdaptations = computed(() => {
  const spec = props.blueprint?.extra_fields?.channel_adaptations || {}
  const val = readExtraFieldValue(props.dnaData, 'channel_adaptations', spec, props.overridesData)

  return Array.isArray(val) ? val : []
})

const overviewSectionKeys = computed(() => {
  const keys = ['overview', 'guardrails', 'samples']
  if (channelAdaptations.value.length)
    keys.push('channels')
  if (props.profile?.compiled_system_prompt)
    keys.push('prompt')

  return keys
})

const allOverviewExpanded = computed(() => {
  const keys = overviewSectionKeys.value

  return keys.length > 0 && keys.every(key => Boolean(expandedOverviewSections[key]))
})

/**
 * CHỨC NĂNG: Đóng/mở một mục trong Tab Tổng quan.
 */
function toggleOverviewSection(key) {
  expandedOverviewSections[key] = !expandedOverviewSections[key]
}

/**
 * CHỨC NĂNG: Đóng hoặc mở toàn bộ các mục trong Tab Tổng quan.
 */
function toggleAllOverviewSections() {
  const next = !allOverviewExpanded.value
  for (const key of overviewSectionKeys.value)
    expandedOverviewSections[key] = next
}

/**
 * CHỨC NĂNG: Đặt lại trạng thái thu gọn mặc định khi đổi hồ sơ hoặc đóng dialog.
 */
function resetCollapse() {
  for (const key of Object.keys(expandedOverviewSections))
    expandedOverviewSections[key] = false
}

defineExpose({ resetCollapse })
</script>

<template>
  <div>
    <VAlert
      v-if="profile.status === 'failed' && profile.last_error_message"
      type="error"
      variant="tonal"
      class="mb-5"
    >
      <div class="text-body-2 font-weight-medium mb-1">
        Lần giải mã gần nhất thất bại
      </div>
      <div class="text-body-2">
        {{ profile.last_error_message }}
      </div>
    </VAlert>

    <div class="d-flex align-center justify-space-between gap-2 mb-4">
      <span class="text-caption text-medium-emphasis">
        Bấm vào từng mục để mở rộng hoặc thu gọn nội dung chi tiết
      </span>
      <VBtn
        size="x-small"
        variant="tonal"
        color="primary"
        :prepend-icon="allOverviewExpanded ? 'tabler-chevron-up' : 'tabler-chevron-down'"
        @click="toggleAllOverviewSections"
      >
        {{ allOverviewExpanded ? 'Thu gọn tất cả' : 'Mở rộng tất cả' }}
      </VBtn>
    </div>

    <!-- 1. Tổng quan văn phong, phân loại & thông số định lượng -->
    <div class="border rounded pa-4 mb-4">
      <div
        class="d-flex align-center justify-space-between gap-3 cursor-pointer"
        @click="toggleOverviewSection('overview')"
      >
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="text-subtitle-1 font-weight-medium">
            Tổng quan văn phong
          </span>
          <VChip
            v-if="metricsCards.length"
            size="x-small"
            variant="tonal"
            color="secondary"
          >
            {{ metricsCards.length }} chỉ số PHP
          </VChip>
        </div>

        <VBtn
          size="small"
          variant="text"
          color="secondary"
          :aria-expanded="Boolean(expandedOverviewSections.overview)"
          @click.stop="toggleOverviewSection('overview')"
        >
          {{ expandedOverviewSections.overview ? 'Thu gọn' : 'Mở rộng' }}
          <VIcon
            icon="tabler-chevron-down"
            size="16"
            class="ms-1 collapse-chevron"
            :class="{ 'is-rotated': expandedOverviewSections.overview }"
          />
        </VBtn>
      </div>

      <div
        class="smooth-collapse"
        :class="{ 'is-open': expandedOverviewSections.overview }"
      >
        <div class="smooth-collapse__inner">
          <div class="pt-4 mt-3 border-t">
            <div class="text-body-1 mb-3">
              {{ styleSummaryText }}
            </div>

            <div
              v-if="profile.categories?.length || profile.tags?.length"
              class="d-flex flex-wrap gap-2"
            >
              <VChip
                v-for="cat in (profile.categories || [])"
                :key="`cat-${cat.id}`"
                size="small"
                variant="tonal"
                color="secondary"
                prepend-icon="tabler-folder"
              >
                {{ cat.name }}
              </VChip>
              <VChip
                v-for="tag in (profile.tags || [])"
                :key="`tag-${tag.id}`"
                size="small"
                variant="tonal"
                color="secondary"
              >
                #{{ tag.name }}
              </VChip>
            </div>

            <template v-if="metricsCards.length">
              <VDivider class="my-4" />
              <div class="text-caption text-medium-emphasis font-weight-medium mb-2">
                Thông số định lượng bài mẫu (PHP)
              </div>
              <VRow dense>
                <VCol
                  v-for="m in metricsCards"
                  :key="m.key"
                  cols="6"
                  sm="4"
                  md="2"
                >
                  <div class="border rounded pa-2 h-100">
                    <div class="text-caption text-medium-emphasis text-truncate">
                      {{ m.label }}
                    </div>
                    <div class="text-body-2 font-weight-semibold">
                      {{ m.value }}
                    </div>
                  </div>
                </VCol>
              </VRow>
            </template>
          </div>
        </div>
      </div>
    </div>

    <!-- 2. Quy tắc giữ giọng & Chống rò rỉ -->
    <div class="border rounded pa-4 mb-4">
      <div
        class="d-flex align-center justify-space-between gap-3 cursor-pointer"
        @click="toggleOverviewSection('guardrails')"
      >
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="text-subtitle-1 font-weight-medium">
            Quy tắc giữ giọng &amp; Chống rò rỉ dữ kiện
          </span>
          <VChip
            size="x-small"
            variant="tonal"
            color="info"
          >
            {{ mustKeepList.length }} giữ • {{ antiPatternsList.length + sourceSpecificItems.length }} tránh/cách ly
          </VChip>
        </div>

        <VBtn
          size="small"
          variant="text"
          color="secondary"
          :aria-expanded="Boolean(expandedOverviewSections.guardrails)"
          @click.stop="toggleOverviewSection('guardrails')"
        >
          {{ expandedOverviewSections.guardrails ? 'Thu gọn' : 'Mở rộng' }}
          <VIcon
            icon="tabler-chevron-down"
            size="16"
            class="ms-1 collapse-chevron"
            :class="{ 'is-rotated': expandedOverviewSections.guardrails }"
          />
        </VBtn>
      </div>

      <div
        class="smooth-collapse"
        :class="{ 'is-open': expandedOverviewSections.guardrails }"
      >
        <div class="smooth-collapse__inner">
          <div class="pt-4 mt-3 border-t">
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <div class="text-caption text-info font-weight-medium mb-2">
                  Quy tắc NÊN giữ (Must keep)
                </div>
                <div
                  v-if="mustKeepList.length"
                  class="d-flex flex-wrap gap-2 mb-3"
                >
                  <VChip
                    v-for="rule in mustKeepList"
                    :key="`keep-${rule}`"
                    size="small"
                    color="info"
                    variant="tonal"
                    class="wrap-chip"
                  >
                    {{ rule }}
                  </VChip>
                </div>
                <div
                  v-else
                  class="text-body-2 text-medium-emphasis mb-3"
                >
                  Chưa thiết lập quy tắc giữ giọng.
                </div>
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <div class="text-caption text-error font-weight-medium mb-2">
                  Điều TRÁNH phá giọng &amp; Dữ kiện cần cách ly
                </div>
                <div
                  v-if="antiPatternsList.length || sourceSpecificItems.length"
                  class="d-flex flex-wrap gap-2 mb-3"
                >
                  <VChip
                    v-for="anti in antiPatternsList"
                    :key="`anti-${anti}`"
                    size="small"
                    color="error"
                    variant="tonal"
                    class="wrap-chip"
                  >
                    {{ anti }}
                  </VChip>
                  <VChip
                    v-for="srcItem in sourceSpecificItems"
                    :key="`src-${srcItem}`"
                    size="small"
                    color="warning"
                    variant="tonal"
                    class="wrap-chip"
                  >
                    Cách ly: {{ srcItem }}
                  </VChip>
                </div>
                <div
                  v-else
                  class="text-body-2 text-medium-emphasis mb-3"
                >
                  Chưa thiết lập quy tắc loại trừ hoặc dữ kiện cách ly.
                </div>
              </VCol>
            </VRow>

            <template v-if="bodyProgressionText || styleAnchorsList.length">
              <VDivider class="my-3" />
              <VRow>
                <VCol
                  cols="12"
                  md="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Công thức triển khai nhịp bài viết
                  </div>
                  <div class="text-body-2">
                    {{ bodyProgressionText || 'Chưa có mô tả nhịp bài viết.' }}
                  </div>
                </VCol>

                <VCol
                  cols="12"
                  md="6"
                >
                  <div class="text-caption text-medium-emphasis mb-1">
                    Đoạn trích neo giọng (Style Anchors)
                  </div>
                  <div
                    v-if="styleAnchorsList.length"
                    class="d-flex flex-column gap-2"
                  >
                    <div
                      v-for="(anchor, aIdx) in styleAnchorsList"
                      :key="aIdx"
                      class="text-body-2"
                    >
                      <span class="font-weight-medium text-primary">[{{ anchor.role || 'Neo' }}]</span>
                      “{{ anchor.excerpt }}”
                    </div>
                  </div>
                  <div
                    v-else
                    class="text-body-2 text-medium-emphasis"
                  >
                    Chưa có câu neo giọng.
                  </div>
                </VCol>
              </VRow>
            </template>
          </div>
        </div>
      </div>
    </div>

    <!-- 3. Bài viết mẫu nguồn -->
    <div class="border rounded pa-4 mb-4">
      <div
        class="d-flex align-center justify-space-between gap-3 cursor-pointer"
        @click="toggleOverviewSection('samples')"
      >
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="text-subtitle-1 font-weight-medium">
            Bài viết mẫu nguồn
          </span>
          <VChip
            size="x-small"
            variant="tonal"
            color="info"
          >
            {{ samplesList.length }} mẫu
          </VChip>
        </div>

        <VBtn
          size="small"
          variant="text"
          color="secondary"
          :aria-expanded="Boolean(expandedOverviewSections.samples)"
          @click.stop="toggleOverviewSection('samples')"
        >
          {{ expandedOverviewSections.samples ? 'Thu gọn' : 'Mở rộng' }}
          <VIcon
            icon="tabler-chevron-down"
            size="16"
            class="ms-1 collapse-chevron"
            :class="{ 'is-rotated': expandedOverviewSections.samples }"
          />
        </VBtn>
      </div>

      <div
        class="smooth-collapse"
        :class="{ 'is-open': expandedOverviewSections.samples }"
      >
        <div class="smooth-collapse__inner">
          <div class="pt-4 mt-3 border-t">
            <div
              v-if="samplesList.length"
              class="d-flex flex-column gap-2"
            >
              <div
                v-for="(sample, idx) in samplesList"
                :key="sample.id || idx"
                class="border rounded pa-3"
              >
                <div class="d-flex justify-space-between align-center mb-1">
                  <span class="text-caption font-weight-semibold">
                    #{{ idx + 1 }} {{ sample.source_label || sample.source_type }}
                  </span>
                  <VChip
                    size="x-small"
                    variant="tonal"
                    color="info"
                  >
                    {{ sample.word_count || 0 }} từ
                  </VChip>
                </div>
                <div class="text-caption text-medium-emphasis sample-preview">
                  {{ sample.raw_content }}
                </div>
              </div>
            </div>
            <div
              v-else
              class="text-body-2 text-medium-emphasis"
            >
              Chưa có bài viết mẫu đính kèm.
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- 4. Gợi ý chuyển thể theo kênh -->
    <div
      v-if="channelAdaptations.length"
      class="border rounded pa-4 mb-4"
    >
      <div
        class="d-flex align-center justify-space-between gap-3 cursor-pointer"
        @click="toggleOverviewSection('channels')"
      >
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="text-subtitle-1 font-weight-medium">
            Gợi ý chuyển thể theo kênh
          </span>
          <VChip
            size="x-small"
            variant="tonal"
            color="secondary"
          >
            {{ channelAdaptations.length }} kênh
          </VChip>
        </div>

        <VBtn
          size="small"
          variant="text"
          color="secondary"
          :aria-expanded="Boolean(expandedOverviewSections.channels)"
          @click.stop="toggleOverviewSection('channels')"
        >
          {{ expandedOverviewSections.channels ? 'Thu gọn' : 'Mở rộng' }}
          <VIcon
            icon="tabler-chevron-down"
            size="16"
            class="ms-1 collapse-chevron"
            :class="{ 'is-rotated': expandedOverviewSections.channels }"
          />
        </VBtn>
      </div>

      <div
        class="smooth-collapse"
        :class="{ 'is-open': expandedOverviewSections.channels }"
      >
        <div class="smooth-collapse__inner">
          <div class="pt-4 mt-3 border-t">
            <VRow>
              <VCol
                v-for="(ch, cIdx) in channelAdaptations"
                :key="cIdx"
                cols="12"
                md="6"
              >
                <div class="border rounded pa-3 h-100">
                  <div class="text-body-2 font-weight-medium mb-1">
                    {{ ch.platform || 'Kênh tổng hợp' }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ ch.format }}
                  </div>
                </div>
              </VCol>
            </VRow>
          </div>
        </div>
      </div>
    </div>

    <!-- 5. System Prompt biên dịch sẵn -->
    <div
      v-if="profile.compiled_system_prompt"
      class="border rounded pa-4"
    >
      <div
        class="d-flex align-center justify-space-between gap-3 cursor-pointer"
        @click="toggleOverviewSection('prompt')"
      >
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="text-subtitle-1 font-weight-medium">
            System Prompt DNA biên dịch sẵn
          </span>
          <VChip
            size="x-small"
            variant="tonal"
            color="secondary"
          >
            {{ profile.compiled_system_prompt.length }} ký tự
          </VChip>
        </div>

        <div class="d-flex align-center gap-2">
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-copy"
            @click.stop="emit('copy', profile.compiled_system_prompt, 'System Prompt DNA')"
          >
            Sao chép
          </VBtn>
          <VBtn
            size="small"
            variant="text"
            color="secondary"
            :aria-expanded="Boolean(expandedOverviewSections.prompt)"
            @click.stop="toggleOverviewSection('prompt')"
          >
            {{ expandedOverviewSections.prompt ? 'Thu gọn' : 'Mở rộng' }}
            <VIcon
              icon="tabler-chevron-down"
              size="16"
              class="ms-1 collapse-chevron"
              :class="{ 'is-rotated': expandedOverviewSections.prompt }"
            />
          </VBtn>
        </div>
      </div>

      <div
        class="smooth-collapse"
        :class="{ 'is-open': expandedOverviewSections.prompt }"
      >
        <div class="smooth-collapse__inner">
          <div class="pt-4 mt-3 border-t">
            <div class="text-body-2 prompt-block">
              {{ profile.compiled_system_prompt }}
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.smooth-collapse {
  display: grid;
  grid-template-rows: 0fr;
  opacity: 0;
  transition:
    grid-template-rows 220ms cubic-bezier(0.4, 0, 0.2, 1),
    opacity 180ms ease;
}

.smooth-collapse.is-open {
  grid-template-rows: 1fr;
  opacity: 1;
}

.smooth-collapse__inner {
  min-block-size: 0;
  overflow: hidden;
}

.collapse-chevron {
  transition: transform 200ms cubic-bezier(0.4, 0, 0.2, 1);
}

.collapse-chevron.is-rotated {
  transform: rotate(180deg);
}

.prompt-block {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.sample-preview {
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.wrap-chip {
  block-size: auto !important;
  max-inline-size: 100%;
  padding-block: 6px;
  white-space: normal;
}

.wrap-chip :deep(.v-chip__content) {
  line-height: 1.35;
  overflow-wrap: anywhere;
  white-space: normal;
}
</style>
