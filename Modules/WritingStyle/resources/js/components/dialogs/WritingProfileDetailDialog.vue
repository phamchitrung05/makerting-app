<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem chi tiết hồ sơ Writing Profile & Phòng thử DNA (Shell gọn).
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout` và chuẩn thư mục
  `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
  - Rộng `max-width="1440"`, `width="95vw"`, `:body-scroll="false"`, Header/Footer cố định.
  - Cột trái (`md="3"`): Biểu tượng văn phong + 7 Trục DNA (cuộn riêng).
  - Cột phải (`md="9"`): 2 Tab `WritingProfileInfoTab` & `WritingProfileLabTab`
  kết hợp composable `useWritingProfileLab`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadFullProfile(): Gọi API chi tiết để bổ sung samples & prompt đầy đủ.
  - toggleDnaSection() / toggleAllDnaSections() / resetDnaCollapseState().
  - requestClose() / resetAfterLeave() / handleEdit().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `profileItem` (Object).
  - OUTPUT: Emit `update:modelValue`, `edit(profile)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useWritingProfileLab } from '../../composables/useWritingProfileLab'
import {
  WRITING_EMBLEM_BY_TYPE,
  WRITING_FALLBACK_DNA_SECTIONS,
} from '../../data/writingStyleStaticData'
import { useWritingStyleStore } from '../../stores/writingStyle'
import {
  contentTypeLabel,
  formatFieldDisplay,
  formatMetricsCards,
  profileStatusMeta,
  readSectionFieldValue,
  writingConfidenceToPercent,
} from '../../utils/writingDna'
import WritingProfileInfoTab from '../tabs/WritingProfileInfoTab.vue'
import WritingProfileLabTab from '../tabs/WritingProfileLabTab.vue'

const props = defineProps({
  profileItem: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['edit'])

const isOpen = defineModel({ type: Boolean, default: false })

const store = useWritingStyleStore()

const activeTab = ref('info') // 'info' | 'lab'
const loadingDetail = ref(false)
const detailedProfile = ref(null)
const infoTabRef = ref(null)

const expandedDnaSections = reactive({})

const currentProfile = computed(() => detailedProfile.value || props.profileItem || null)

const writingStyleEmblem = computed(() => {
  const type = String(currentProfile.value?.content_type || '')

  return WRITING_EMBLEM_BY_TYPE[type] || { icon: 'tabler-feather', color: 'primary' }
})

const statusMeta = computed(() => profileStatusMeta(currentProfile.value?.status))

const blueprint = computed(() => {
  const ct = currentProfile.value?.content_type

  return (ct && store.options?.blueprints_by_content_type?.[ct]) || store.options?.dna_blueprint || null
})

const contentTypes = computed(() => (Array.isArray(store.options?.content_types) ? store.options.content_types : []))

const dnaData = computed(() => currentProfile.value?.dna_json || null)

const overridesData = computed(() => currentProfile.value?.overrides_json || null)

const hasRealDna = computed(() => Boolean(dnaData.value && typeof dnaData.value === 'object' && Object.keys(dnaData.value).length > 0))

const samplesList = computed(() => (Array.isArray(currentProfile.value?.samples) ? currentProfile.value.samples : []))

const metricsCards = computed(() => formatMetricsCards(currentProfile.value?.metrics_json))

const confidencePct = computed(() => writingConfidenceToPercent(dnaData.value?.confidence))

const formattedUpdatedAt = computed(() => {
  const raw = currentProfile.value?.updated_at
  if (!raw)
    return 'Vừa cập nhật'

  const d = new Date(raw)
  if (Number.isNaN(d.getTime()))
    return String(raw)

  return d.toLocaleString('vi-VN', {
    hour: '2-digit',
    minute: '2-digit',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
  })
})

const analysisModelLabel = computed(() => currentProfile.value?.analysis_meta_json?.model || '')

// Cột trái: tóm tắt gọn 7 trục DNA văn phong từ dna_json + overrides_json
const dnaSidebarItems = computed(() => {
  const sections = blueprint.value?.sections && typeof blueprint.value.sections === 'object'
    ? blueprint.value.sections
    : WRITING_FALLBACK_DNA_SECTIONS

  return Object.entries(sections).map(([sectionKey, sec], idx) => {
    const fields = sec?.fields && typeof sec.fields === 'object' ? sec.fields : {}
    const entries = []

    if (hasRealDna.value) {
      if (Object.keys(fields).length) {
        for (const [fieldKey, spec] of Object.entries(fields)) {
          if (spec?.enabled === false)
            continue

          const rawObj = dnaData.value?.[sectionKey]?.[fieldKey]
          const hasOverride = overridesData.value?.[sectionKey]?.[fieldKey] !== undefined

          if (!hasOverride && spec?.supports_state && rawObj?.state === 'unknown')
            continue

          const val = readSectionFieldValue(dnaData.value, sectionKey, fieldKey, spec, overridesData.value)
          const isEmpty = val === null || val === undefined || val === '' || (Array.isArray(val) && val.length === 0)
          if (isEmpty && spec?.type !== 'bipolar_scale')
            continue

          entries.push({
            key: fieldKey,
            label: spec?.label || fieldKey,
            text: formatFieldDisplay(spec, val),
          })

          if (entries.length >= 4)
            break
        }
      } else {
        const rawSec = dnaData.value?.[sectionKey]
        if (rawSec && typeof rawSec === 'object') {
          for (const [fieldKey, rawField] of Object.entries(rawSec)) {
            const val = rawField && typeof rawField === 'object' && 'value' in rawField ? rawField.value : rawField
            if (val === null || val === undefined || val === '' || (Array.isArray(val) && !val.length))
              continue

            entries.push({
              key: fieldKey,
              label: fieldKey,
              text: Array.isArray(val) ? val.join(', ') : String(val),
            })

            if (entries.length >= 3)
              break
          }
        }
      }
    }

    return {
      key: sectionKey,
      title: sec?.label || `${idx + 1}. ${sectionKey}`,
      entries,
    }
  })
})

const allDnaExpanded = computed(() => {
  const keys = dnaSidebarItems.value.map(item => item.key)

  return keys.length > 0 && keys.every(key => Boolean(expandedDnaSections[key]))
})

const {
  labForm,
  labSubmitting,
  pendingLabRuns,
  labError,
  labWarnings,
  labResult,
  isUsable,
  platformOptions,
  textModelOptions,
  selectedModelSupportsTool,
  currentHistory,
  hasPendingLabRuns,
  latestPendingStatus,
  canRunLab,
  labBriefPreview,
  updateLabField,
  stopAllLabPolling,
  initLabDefaults,
  resetLabStateOnLeave,
  handleTriggerLab,
  selectHistoryRun,
  copyText,
} = useWritingProfileLab({
  profile: currentProfile,
  contentTypes,
  isOpen,
})

function toggleDnaSection(key) {
  expandedDnaSections[key] = !expandedDnaSections[key]
}

function toggleAllDnaSections() {
  const next = !allDnaExpanded.value
  for (const item of dnaSidebarItems.value)
    expandedDnaSections[item.key] = next
}

function resetDnaCollapseState() {
  for (const key of Object.keys(expandedDnaSections))
    delete expandedDnaSections[key]

  infoTabRef.value?.resetCollapse?.()
}

/**
 * CHỨC NĂNG: Tải đầy đủ chi tiết hồ sơ (gồm samples và compiled_system_prompt) khi mở dialog.
 */
async function loadFullProfile(id) {
  if (!id)
    return

  loadingDetail.value = true
  try {
    const data = await store.fetchProfile(id)
    if (currentProfile.value?.id === id || props.profileItem?.id === id)
      detailedProfile.value = data
  } catch {
    // Giữ nguyên dữ liệu tóm tắt từ list nếu fetch chi tiết lỗi tạm thời.
  } finally {
    loadingDetail.value = false
  }
}

watch(isOpen, open => {
  if (open) {
    if (!store.options)
      store.fetchOptions().catch(() => {})
    if (props.profileItem?.id)
      loadFullProfile(props.profileItem.id)
  }
})

watch(() => props.profileItem?.id, newId => {
  stopAllLabPolling()
  detailedProfile.value = null
  labSubmitting.value = false
  activeTab.value = 'info'
  resetDnaCollapseState()
  initLabDefaults()
  if (isOpen.value && newId)
    loadFullProfile(newId)
}, { immediate: true })

function requestClose() {
  isOpen.value = false
}

function resetAfterLeave() {
  resetLabStateOnLeave()
  activeTab.value = 'info'
  resetDnaCollapseState()
}

function handleEdit() {
  if (!currentProfile.value)
    return

  const target = currentProfile.value

  isOpen.value = false
  emit('edit', target)
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1440"
    width="95vw"
    height="calc(100dvh - 48px)"
    max-height="calc(100dvh - 48px)"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      v-if="currentProfile"
      :body-scroll="false"
      height="100%"
      close-label="Đóng chi tiết Writing Profile"
      @close="requestClose"
    >
      <!-- Header cố định chuẩn AppDialogLayout -->
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              size="44"
              rounded
            >
              <VIcon
                icon="tabler-writing"
                size="22"
              />
            </VAvatar>
          </template>

          <template #title>
            <div class="d-flex align-center flex-wrap gap-2">
              <span class="text-h5 font-weight-medium">
                {{ currentProfile.name }}
              </span>
              <VChip
                size="x-small"
                variant="tonal"
                :color="statusMeta.color"
              >
                {{ statusMeta.label }}
              </VChip>
              <VChip
                size="x-small"
                variant="tonal"
                color="secondary"
              >
                v{{ currentProfile.version || 1 }}
              </VChip>
              <VChip
                size="x-small"
                variant="tonal"
                color="primary"
              >
                {{ contentTypeLabel(currentProfile.content_type, contentTypes) }}
              </VChip>
              <VChip
                v-if="currentProfile.is_default"
                size="x-small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-star"
              >
                Mặc định
              </VChip>
            </div>
          </template>

          <template #subtitle>
            <div class="mt-1">
              <div class="text-body-2 text-medium-emphasis">
                <span v-if="currentProfile.slug">Slug: {{ currentProfile.slug }}</span>
                <span v-else>Chưa có slug</span>
                <span v-if="hasRealDna"> • Độ tin cậy {{ confidencePct }}%</span>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                Cập nhật: {{ formattedUpdatedAt }}
              </div>
            </div>
          </template>

          <template
            v-if="analysisModelLabel"
            #append
          >
            <VChip
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-cpu"
              class="me-4"
            >
              {{ analysisModelLabel }}
            </VChip>
          </template>
        </VCardItem>
      </template>

      <!-- Body chia 2 cột cuộn độc lập theo chuẩn AppDialogLayout :body-scroll="false" -->
      <VRow
        no-gutters
        class="writing-detail-body"
      >
        <!-- CỘT TRÁI (3/12): Biểu tượng văn phong + 7 Trục DNA (cuộn riêng) -->
        <VCol
          cols="12"
          md="3"
          class="pa-5 writing-detail-left"
        >
          <div class="d-flex flex-column gap-4">
            <div class="border rounded pa-6 d-flex flex-column align-center justify-center text-center style-emblem-box">
              <VAvatar
                :color="writingStyleEmblem.color"
                variant="tonal"
                size="76"
                rounded
                class="mb-3"
              >
                <VIcon
                  :icon="writingStyleEmblem.icon"
                  size="38"
                />
              </VAvatar>

              <div class="text-subtitle-1 font-weight-medium text-truncate w-100">
                {{ currentProfile.name }}
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ contentTypeLabel(currentProfile.content_type, contentTypes) }}
                <span v-if="hasRealDna"> • {{ confidencePct }}% DNA</span>
              </div>
            </div>

            <!-- 7 Trục DNA -->
            <div>
              <div class="d-flex align-center justify-space-between gap-2 mb-3">
                <div class="d-flex align-center gap-2">
                  <VIcon
                    icon="tabler-dna"
                    size="18"
                    color="primary"
                  />
                  <span class="text-subtitle-1 font-weight-medium">
                    7 Trục DNA
                  </span>
                </div>

                <VBtn
                  v-if="hasRealDna"
                  size="x-small"
                  variant="text"
                  color="primary"
                  :prepend-icon="allDnaExpanded ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                  @click="toggleAllDnaSections"
                >
                  {{ allDnaExpanded ? 'Thu gọn' : 'Mở tất cả' }}
                </VBtn>
              </div>

              <div
                v-if="hasRealDna"
                class="d-flex flex-column gap-2"
              >
                <div
                  v-for="sec in dnaSidebarItems"
                  :key="sec.key"
                  class="border rounded pa-3"
                >
                  <div
                    class="d-flex align-center justify-space-between gap-2 cursor-pointer"
                    @click="toggleDnaSection(sec.key)"
                  >
                    <div class="flex-grow-1 overflow-hidden">
                      <div class="text-body-2 font-weight-medium text-truncate">
                        {{ sec.title }}
                      </div>
                      <div
                        v-if="!expandedDnaSections[sec.key] && sec.entries.length"
                        class="text-caption text-medium-emphasis text-truncate"
                      >
                        {{ sec.entries[0].text }}
                      </div>
                    </div>

                    <VBtn
                      size="x-small"
                      icon
                      variant="text"
                      density="compact"
                      color="secondary"
                      :aria-expanded="Boolean(expandedDnaSections[sec.key])"
                      :aria-label="expandedDnaSections[sec.key] ? 'Thu gọn trục DNA' : 'Mở rộng trục DNA'"
                      @click.stop="toggleDnaSection(sec.key)"
                    >
                      <VIcon
                        icon="tabler-chevron-down"
                        size="16"
                        class="collapse-chevron"
                        :class="{ 'is-rotated': expandedDnaSections[sec.key] }"
                      />
                    </VBtn>
                  </div>

                  <div
                    class="smooth-collapse"
                    :class="{ 'is-open': expandedDnaSections[sec.key] }"
                  >
                    <div class="smooth-collapse__inner">
                      <div class="pt-3 mt-2 border-t">
                        <div
                          v-if="sec.entries.length"
                          class="d-flex flex-column gap-2"
                        >
                          <div
                            v-for="entry in sec.entries"
                            :key="entry.key"
                          >
                            <div class="text-caption text-medium-emphasis">
                              {{ entry.label }}
                            </div>
                            <div class="text-body-2 font-weight-medium">
                              {{ entry.text }}
                            </div>
                          </div>
                        </div>
                        <div
                          v-else
                          class="text-caption text-medium-emphasis"
                        >
                          Chưa đủ mẫu kết luận.
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </div>

              <div
                v-else
                class="border rounded pa-5 text-center text-medium-emphasis"
              >
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="48"
                  rounded="lg"
                  class="mb-3"
                >
                  <VIcon
                    icon="tabler-sparkles"
                    size="24"
                  />
                </VAvatar>
                <div class="text-body-2 font-weight-medium mb-1">
                  Chưa giải mã DNA
                </div>
                <div class="text-caption">
                  Hồ sơ chưa có dữ liệu phân tích 7 trục DNA từ AI Agent.
                </div>
              </div>
            </div>
          </div>
        </VCol>

        <!-- CỘT PHẢI (9/12): 2 Tab cố định + vùng nội dung cuộn riêng -->
        <VCol
          cols="12"
          md="9"
          class="writing-detail-right"
        >
          <div class="writing-detail-right__header px-6 pt-4 pb-3 border-b">
            <VProgressLinear
              v-if="loadingDetail"
              indeterminate
              color="primary"
              class="mb-3"
            />

            <VTabs v-model="activeTab">
              <VTab
                value="info"
                prepend-icon="tabler-info-circle"
              >
                Tổng quan
              </VTab>
              <VTab
                value="lab"
                prepend-icon="tabler-flask"
              >
                Phòng thử DNA
                <VChip
                  v-if="hasPendingLabRuns"
                  size="x-small"
                  color="warning"
                  variant="flat"
                  class="ms-2"
                >
                  {{ pendingLabRuns.length }}
                </VChip>
              </VTab>
            </VTabs>
          </div>

          <div class="writing-detail-right__scroll px-6 py-5">
            <VWindow
              v-model="activeTab"
              :touch="false"
            >
              <VWindowItem value="info">
                <WritingProfileInfoTab
                  ref="infoTabRef"
                  :profile="currentProfile"
                  :blueprint="blueprint"
                  :dna-data="dnaData"
                  :overrides-data="overridesData"
                  :samples-list="samplesList"
                  :metrics-cards="metricsCards"
                  @copy="copyText"
                />
              </VWindowItem>

              <VWindowItem value="lab">
                <WritingProfileLabTab
                  :profile="currentProfile"
                  :lab-form="labForm"
                  :lab-submitting="labSubmitting"
                  :pending-lab-runs="pendingLabRuns"
                  :lab-error="labError"
                  :lab-warnings="labWarnings"
                  :lab-result="labResult"
                  :is-usable="isUsable"
                  :platform-options="platformOptions"
                  :text-model-options="textModelOptions"
                  :selected-model-supports-tool="selectedModelSupportsTool"
                  :current-history="currentHistory"
                  :has-pending-lab-runs="hasPendingLabRuns"
                  :latest-pending-status="latestPendingStatus"
                  :can-run-lab="canRunLab"
                  :lab-brief-preview="labBriefPreview"
                  @update-form="updateLabField"
                  @run-lab="handleTriggerLab"
                  @select-history="selectHistoryRun"
                  @copy="copyText"
                />
              </VWindowItem>
            </VWindow>
          </div>
        </VCol>
      </VRow>

      <!-- Footer cố định chuẩn AppDialogLayout -->
      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="requestClose"
          >
            Đóng
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-pencil"
            @click="handleEdit"
          >
            Chỉnh sửa hồ sơ
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.writing-detail-body {
  align-content: flex-start;
  block-size: 100%;
  min-block-size: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
}

.writing-detail-left {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  min-inline-size: 0;
  overflow-anchor: none;
}

.writing-detail-right {
  display: flex;
  flex-direction: column;
  min-inline-size: 0;
}

.writing-detail-right__header {
  flex: 0 0 auto;
}

.writing-detail-right__scroll {
  overflow-anchor: none;
}

@media (min-width: 960px) {
  .writing-detail-body {
    flex-wrap: nowrap;
    overflow: hidden;
  }

  .writing-detail-left {
    align-self: stretch;
    block-size: 100%;
    border-block-end: none;
    border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    min-block-size: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-gutter: stable;
    scrollbar-width: thin;
  }

  .writing-detail-right {
    align-self: stretch;
    block-size: 100%;
    min-block-size: 0;
    overflow: hidden;
  }

  .writing-detail-right__scroll {
    flex: 1 1 0%;
    min-block-size: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-gutter: stable;
    scrollbar-width: thin;
  }
}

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

.style-emblem-box {
  background: radial-gradient(circle at top, rgba(var(--v-theme-primary), 0.08), transparent 72%);
}
</style>
