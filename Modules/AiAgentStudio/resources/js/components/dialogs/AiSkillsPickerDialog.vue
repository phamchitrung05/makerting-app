<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn danh sách Skills đính kèm cho AI Agent
  (`AiSkillsPickerDialog.vue`).
  =====================================================================

  Mô phỏng đồng bộ chuẩn Dialog 3 vùng (`AppDialogLayout`) của
  `AiQueryEntitiesPickerDialog.vue`:
  - Header cố định kèm icon, tiêu đề và mô tả nạp Skill (`LoadSkill`).
  - Thanh tìm kiếm, bộ lọc trạng thái chọn và nút chọn/bỏ chọn đứng yên.
  - Vùng danh sách card Skill cuộn độc lập bằng `PerfectScrollbar`.
  - Footer cố định dùng `VCardActions` hiển thị số lượng đã chọn và nút `Hủy` / `Áp dụng`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - filteredSkills / unselectedCount / allVisibleSelected: lọc nhanh theo từ khóa & trạng thái.
  - isChecked / toggleSkill / selectAllVisible / clearAll: thao tác trên `draftSelected`.
  - requestClose / resetAfterLeave / handleConfirm: quản lý lifecycle không giật animation.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, props `skills` (Array), `selected` (Array<string>).
  - OUTPUT: emit `'confirm'` kèm mảng mã `skill.code` đã chọn.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { evaluateSkillReadinessClient, getMappingModeMeta, getReadinessMeta } from '../../utils/aiSkillMeta'

const props = defineProps({
  skills: {
    type: Array,
    default: () => [],
  },
  selected: {
    type: Array,
    default: () => [],
  },
  agentTools: {
    type: Array,
    default: () => [],
  },
  agentEntities: {
    type: Array,
    default: () => [],
  },
  readinessMap: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['confirm'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'AiSkillsPickerDialog' })

const searchQuery = shallowRef('')
const filterMode = shallowRef('all')
const draftSelected = ref([])
const scrollbarRef = ref(null)

const filteredSkills = computed(() => {
  const kw = searchQuery.value.trim().toLowerCase()
  const selectedSet = new Set(draftSelected.value)

  return (props.skills || []).filter(item => {
    if (filterMode.value === 'selected' && !selectedSet.has(item.code))
      return false

    if (filterMode.value === 'unselected' && selectedSet.has(item.code))
      return false

    if (!kw)
      return true

    const haystack = [
      item.name,
      item.code,
      item.module_scope,
      item.description,
    ]
      .filter(Boolean)
      .join(' ')
      .toLowerCase()

    return haystack.includes(kw)
  })
})

const unselectedCount = computed(() => {
  const selectedSet = new Set(draftSelected.value)

  return (props.skills || []).filter(item => !selectedSet.has(item.code)).length
})

const skillReadinessByCode = computed(() => {
  const map = {}

  for (const item of (props.skills || [])) {
    const client = evaluateSkillReadinessClient(item, props.agentTools, props.agentEntities)
    const server = props.readinessMap?.[item.code]

    const status = client.status !== 'ready'
      ? client.status
      : (server?.status || client.status)

    map[item.code] = {
      status,
      mappingMode: item.mapping_mode || client.mappingMode,
      missingRequiredTools: client.missingRequiredTools,
      missingOptionalTools: client.missingOptionalTools,
      missingResources: client.missingResources,
      blockedBranches: client.blockedBranches,
    }
  }

  return map
})

function formatMissingLine(readiness) {
  if (!readiness)
    return ''

  const parts = []
  if (readiness.missingRequiredTools?.length)
    parts.push(`Thiếu bắt buộc: ${readiness.missingRequiredTools.join(', ')}`)
  if (readiness.missingOptionalTools?.length)
    parts.push(`Thiếu tùy chọn: ${readiness.missingOptionalTools.join(', ')}`)
  if (readiness.missingResources?.length)
    parts.push(`Thiếu data: ${readiness.missingResources.map(r => `${r.resource}:${r.operation}`).join(', ')}`)
  if (readiness.blockedBranches?.length)
    parts.push(`Nhánh ĐK thiếu: ${readiness.blockedBranches.map(b => b.tool).join(', ')}`)

  return parts.join(' · ')
}

const allVisibleSelected = computed(() => (
  filteredSkills.value.length > 0
  && filteredSkills.value.every(item => draftSelected.value.includes(item.code))
))

/**
 * CHỨC NĂNG: Cập nhật lại kích thước thanh cuộn sau khi lọc hoặc đổi dữ liệu.
 */
function refreshScrollbar() {
  nextTick(() => {
    scrollbarRef.value?.update?.()
  })
}

/**
 * CHỨC NĂNG: Kiểm tra 1 skill đã nằm trong danh sách chọn tạm hay chưa.
 */
function isChecked(skillCode) {
  return draftSelected.value.includes(skillCode)
}

/**
 * CHỨC NĂNG: Bật/tắt 1 skill trong danh sách tạm.
 */
function toggleSkill(skillCode) {
  const idx = draftSelected.value.indexOf(skillCode)
  if (idx === -1)
    draftSelected.value.push(skillCode)
  else
    draftSelected.value.splice(idx, 1)
}

/**
 * CHỨC NĂNG: Chọn toàn bộ các skill đang hiển thị theo bộ lọc hiện tại.
 */
function selectAllVisible() {
  const next = new Set(draftSelected.value)
  for (const item of filteredSkills.value)
    next.add(item.code)

  draftSelected.value = Array.from(next)
}

/**
 * CHỨC NĂNG: Bỏ chọn toàn bộ skill tạm.
 */
function clearAll() {
  draftSelected.value = []
}

/**
 * CHỨC NĂNG: Đóng hộp thoại mà không áp dụng thay đổi tạm.
 */
function requestClose() {
  isOpen.value = false
}

/**
 * CHỨC NĂNG: Dọn dẹp state sau khi animation đóng dialog hoàn tất.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  searchQuery.value = ''
  filterMode.value = 'all'
  draftSelected.value = []
}

/**
 * CHỨC NĂNG: Xác nhận danh sách skill đã chọn và đóng dialog.
 */
function handleConfirm() {
  emit('confirm', [...draftSelected.value])
  isOpen.value = false
}

watch(isOpen, open => {
  if (open) {
    draftSelected.value = Array.isArray(props.selected) ? [...props.selected] : []
    refreshScrollbar()
  }
})

watch([searchQuery, filterMode, filteredSkills], () => {
  if (isOpen.value)
    refreshScrollbar()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="980"
    max-width="95vw"
    height="82dvh"
    max-height="82dvh"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      height="100%"
      :body-scroll="false"
      close-label="Đóng hộp thoại chọn Skills"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="info"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                icon="tabler-book-2"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle class="text-h5 font-weight-semibold">
            Chọn Skills đính kèm
          </VCardTitle>
          <VCardSubtitle>
            Gắn các bộ hướng dẫn chuyên môn từ kho <code>ai_agent_skills</code> để Agent nạp khi cần xử lý tác vụ.
          </VCardSubtitle>
        </VCardItem>
      </template>

      <div class="skill-picker-body">
        <!-- Thanh tìm kiếm & bộ lọc đứng yên -->
        <div class="flex-shrink-0 px-6 py-4 d-flex flex-column gap-3">
          <div class="d-flex flex-wrap align-center gap-3">
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm theo tên, mã skill, phạm vi hoặc mô tả..."
              prepend-inner-icon="tabler-search"
              clearable
              density="compact"
              hide-details
              class="flex-grow-1"
              style="min-inline-size: 240px;"
            />

            <div class="d-flex align-center gap-2 flex-wrap">
              <VBtn
                size="small"
                variant="tonal"
                color="info"
                prepend-icon="tabler-checks"
                :disabled="!filteredSkills.length || allVisibleSelected"
                @click="selectAllVisible"
              >
                Chọn tất cả
              </VBtn>
              <VBtn
                size="small"
                variant="text"
                color="error"
                :disabled="!draftSelected.length"
                @click="clearAll"
              >
                Bỏ chọn hết
              </VBtn>
            </div>
          </div>

          <div class="d-flex flex-wrap gap-2">
            <VChip
              size="small"
              :color="filterMode === 'all' ? 'info' : 'secondary'"
              :variant="filterMode === 'all' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'all'"
            >
              Tất cả ({{ skills.length }})
            </VChip>
            <VChip
              size="small"
              :color="filterMode === 'selected' ? 'info' : 'secondary'"
              :variant="filterMode === 'selected' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'selected'"
            >
              Đã chọn ({{ draftSelected.length }})
            </VChip>
            <VChip
              size="small"
              :color="filterMode === 'unselected' ? 'info' : 'secondary'"
              :variant="filterMode === 'unselected' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'unselected'"
            >
              Chưa chọn ({{ unselectedCount }})
            </VChip>
          </div>
        </div>

        <VDivider />

        <!-- Vùng danh sách cuộn độc lập -->
        <PerfectScrollbar
          ref="scrollbarRef"
          :options="{ wheelPropagation: false, suppressScrollX: true }"
          class="skill-picker-scroll flex-grow-1"
        >
          <div class="pa-6">
            <VRow v-if="filteredSkills.length">
              <VCol
                v-for="skill in filteredSkills"
                :key="skill.code"
                cols="12"
                md="6"
              >
                <div
                  class="pa-4 rounded-lg border cursor-pointer h-100 skill-picker-card"
                  :class="isChecked(skill.code) ? 'border-info skill-picker-card--selected' : 'border-opacity-50'"
                  @click="toggleSkill(skill.code)"
                >
                  <div class="d-flex align-start gap-2">
                    <VCheckboxBtn
                      :model-value="isChecked(skill.code)"
                      color="info"
                      density="compact"
                      class="flex-shrink-0"
                      @click.stop="toggleSkill(skill.code)"
                    />

                    <div class="skill-picker-card__content">
                      <div class="d-flex align-center gap-2 flex-wrap">
                        <span class="text-body-1 font-weight-semibold text-high-emphasis">
                          {{ skill.name }}
                        </span>
                        <VChip
                          size="x-small"
                          color="info"
                          variant="tonal"
                          label
                        >
                          {{ skill.code }}
                        </VChip>
                        <VChip
                          v-if="skill.module_scope"
                          size="x-small"
                          color="secondary"
                          variant="tonal"
                          label
                        >
                          {{ skill.module_scope }}
                        </VChip>
                        <VChip
                          size="x-small"
                          :color="skill.is_system ? 'primary' : 'success'"
                          variant="tonal"
                          label
                        >
                          {{ skill.is_system ? 'Hệ thống' : 'Tùy chỉnh' }}
                        </VChip>
                        <VChip
                          size="x-small"
                          :color="getReadinessMeta(skillReadinessByCode[skill.code]?.status).color"
                          :prepend-icon="getReadinessMeta(skillReadinessByCode[skill.code]?.status).icon"
                          variant="tonal"
                          label
                        >
                          {{ getReadinessMeta(skillReadinessByCode[skill.code]?.status).label }}
                        </VChip>
                        <VChip
                          size="x-small"
                          :color="getMappingModeMeta(skillReadinessByCode[skill.code]?.mappingMode).color"
                          variant="outlined"
                          label
                        >
                          {{ getMappingModeMeta(skillReadinessByCode[skill.code]?.mappingMode).shortLabel }}
                        </VChip>
                      </div>

                      <div
                        v-if="skill.description"
                        class="text-body-2 text-medium-emphasis mt-1"
                      >
                        {{ skill.description }}
                      </div>

                      <div
                        v-if="formatMissingLine(skillReadinessByCode[skill.code])"
                        class="text-caption mt-2"
                        :class="skillReadinessByCode[skill.code]?.status === 'blocked' ? 'text-error' : 'text-warning'"
                      >
                        {{ formatMissingLine(skillReadinessByCode[skill.code]) }}
                      </div>
                    </div>
                  </div>
                </div>
              </VCol>
            </VRow>

            <div
              v-else
              class="d-flex flex-column align-center justify-center py-12 text-center text-medium-emphasis"
            >
              <VIcon
                icon="tabler-book-off"
                size="40"
                class="mb-3 text-disabled"
              />
              <div class="text-body-1 font-weight-medium">
                {{ skills.length ? 'Không tìm thấy Skill phù hợp' : 'Chưa có Skill nào đang kích hoạt' }}
              </div>
              <div
                v-if="skills.length"
                class="text-body-2 mt-1"
              >
                Thử đổi từ khóa tìm kiếm hoặc chọn lại bộ lọc trạng thái phía trên.
              </div>
            </div>
          </div>
        </PerfectScrollbar>
      </div>

      <template #footer>
        <VCardActions class="justify-space-between w-100">
          <div class="text-body-2 text-medium-emphasis">
            Đã chọn <strong class="text-info">{{ draftSelected.length }}</strong> / {{ skills.length }} Skills
          </div>

          <div class="d-flex align-center gap-3">
            <VBtn
              variant="tonal"
              color="secondary"
              @click="requestClose"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="info"
              prepend-icon="tabler-check"
              @click="handleConfirm"
            >
              Áp dụng
            </VBtn>
          </div>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.skill-picker-body {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.skill-picker-scroll {
  min-block-size: 0;
  inline-size: 100%;
}

.skill-picker-card {
  transition: border-color 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
}

.skill-picker-card:hover {
  border-color: rgba(var(--v-theme-info), 0.5) !important;
}

.skill-picker-card--selected {
  background-color: rgba(var(--v-theme-info), 0.05);
}

.skill-picker-card__content {
  flex: 1 1 auto;
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
</style>
