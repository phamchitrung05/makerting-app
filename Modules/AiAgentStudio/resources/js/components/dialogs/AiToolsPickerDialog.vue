<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn danh sách Tools được phép gọi cho AI Agent
  (`AiToolsPickerDialog.vue`).
  =====================================================================

  Mô phỏng đồng bộ chuẩn Dialog 3 vùng (`AppDialogLayout`) của
  `AiQueryEntitiesPickerDialog.vue`:
  - Header cố định kèm icon, tiêu đề và mô tả phân quyền Tool.
  - Thanh tìm kiếm, bộ lọc trạng thái chọn và nút chọn/bỏ chọn đứng yên.
  - Vùng danh sách card Tool cuộn độc lập bằng `PerfectScrollbar`.
  - Footer cố định dùng `VCardActions` hiển thị số lượng đã chọn và nút `Hủy` / `Áp dụng`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - filteredTools / unselectedCount / allVisibleSelected: lọc nhanh theo từ khóa & trạng thái.
  - isChecked / toggleTool / selectAllVisible / clearAll: thao tác trên `draftSelected`.
  - requestClose / resetAfterLeave / handleConfirm: quản lý lifecycle không giật animation.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, props `tools` (Array), `selected` (Array<string>).
  - OUTPUT: emit `'confirm'` kèm mảng mã `tool.key` đã chọn.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import {
  TOOL_TYPE_FILTER_OPTIONS,
  getImpactLevelMeta,
  getToolTypeMeta,
} from '../../utils/aiToolMeta'

const props = defineProps({
  tools: {
    type: Array,
    default: () => [],
  },
  selected: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['confirm'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'AiToolsPickerDialog' })

const searchQuery = shallowRef('')
const filterMode = shallowRef('all')
const typeFilter = shallowRef('')
const draftSelected = ref([])
const scrollbarRef = ref(null)

const filteredTools = computed(() => {
  const kw = searchQuery.value.trim().toLowerCase()
  const selectedSet = new Set(draftSelected.value)

  return (props.tools || []).filter(item => {
    if (filterMode.value === 'selected' && !selectedSet.has(item.key))
      return false

    if (filterMode.value === 'unselected' && selectedSet.has(item.key))
      return false

    if (typeFilter.value && (item.tool_type || 'unclassified') !== typeFilter.value)
      return false

    if (!kw)
      return true

    const haystack = [
      item.label,
      item.key,
      item.module,
      item.description,
      item.required_permission,
    ]
      .filter(Boolean)
      .join(' ')
      .toLowerCase()

    return haystack.includes(kw)
  })
})

const unselectedCount = computed(() => {
  const selectedSet = new Set(draftSelected.value)

  return (props.tools || []).filter(item => !selectedSet.has(item.key)).length
})

const allVisibleSelected = computed(() => (
  filteredTools.value.length > 0
  && filteredTools.value.every(item => draftSelected.value.includes(item.key))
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
 * CHỨC NĂNG: Kiểm tra 1 tool đã nằm trong danh sách chọn tạm hay chưa.
 */
function isChecked(toolKey) {
  return draftSelected.value.includes(toolKey)
}

/**
 * CHỨC NĂNG: Bật/tắt 1 tool trong danh sách tạm.
 */
function toggleTool(toolKey) {
  const idx = draftSelected.value.indexOf(toolKey)
  if (idx === -1)
    draftSelected.value.push(toolKey)
  else
    draftSelected.value.splice(idx, 1)
}

/**
 * CHỨC NĂNG: Chọn toàn bộ các tool đang hiển thị theo bộ lọc hiện tại.
 */
function selectAllVisible() {
  const next = new Set(draftSelected.value)
  for (const item of filteredTools.value)
    next.add(item.key)

  draftSelected.value = Array.from(next)
}

/**
 * CHỨC NĂNG: Bỏ chọn toàn bộ tool tạm.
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
  typeFilter.value = ''
  draftSelected.value = []
}

/**
 * CHỨC NĂNG: Xác nhận danh sách tool đã chọn và đóng dialog.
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

watch([searchQuery, filterMode, typeFilter, filteredTools], () => {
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
      close-label="Đóng hộp thoại chọn Tools"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                icon="tabler-tool"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle class="text-h5 font-weight-semibold">
            Chọn Tools được phép gọi
          </VCardTitle>
          <VCardSubtitle>
            Agent chỉ được phép thực thi các công cụ nằm trong danh sách cho phép (whitelist) bên dưới.
          </VCardSubtitle>
        </VCardItem>
      </template>

      <div class="tool-picker-body">
        <!-- Thanh tìm kiếm & bộ lọc đứng yên -->
        <div class="flex-shrink-0 px-6 py-4 d-flex flex-column gap-3">
          <div class="d-flex flex-wrap align-center gap-3">
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm theo tên, mã tool, module, quyền hoặc mô tả..."
              prepend-inner-icon="tabler-search"
              clearable
              density="compact"
              hide-details
              class="flex-grow-1"
              style="min-inline-size: 220px;"
            />

            <AppSelect
              v-model="typeFilter"
              :items="TOOL_TYPE_FILTER_OPTIONS"
              item-title="label"
              item-value="value"
              density="compact"
              hide-details
              style="inline-size: 210px;"
            />

            <div class="d-flex align-center gap-2 flex-wrap">
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-checks"
                :disabled="!filteredTools.length || allVisibleSelected"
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
              :color="filterMode === 'all' ? 'primary' : 'secondary'"
              :variant="filterMode === 'all' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'all'"
            >
              Tất cả ({{ tools.length }})
            </VChip>
            <VChip
              size="small"
              :color="filterMode === 'selected' ? 'primary' : 'secondary'"
              :variant="filterMode === 'selected' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'selected'"
            >
              Đã chọn ({{ draftSelected.length }})
            </VChip>
            <VChip
              size="small"
              :color="filterMode === 'unselected' ? 'primary' : 'secondary'"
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
          class="tool-picker-scroll flex-grow-1"
        >
          <div class="pa-6">
            <VRow v-if="filteredTools.length">
              <VCol
                v-for="tool in filteredTools"
                :key="tool.key"
                cols="12"
                md="6"
              >
                <div
                  class="pa-4 rounded-lg border cursor-pointer h-100 tool-picker-card"
                  :class="isChecked(tool.key) ? 'border-primary tool-picker-card--selected' : 'border-opacity-50'"
                  @click="toggleTool(tool.key)"
                >
                  <div class="d-flex align-start gap-2">
                    <VCheckboxBtn
                      :model-value="isChecked(tool.key)"
                      color="primary"
                      density="compact"
                      class="flex-shrink-0"
                      @click.stop="toggleTool(tool.key)"
                    />

                    <div class="tool-picker-card__content">
                      <div class="d-flex align-center gap-2 flex-wrap">
                        <span class="text-body-1 font-weight-semibold text-high-emphasis">
                          {{ tool.label }}
                        </span>
                        <VChip
                          size="x-small"
                          color="primary"
                          variant="tonal"
                          label
                        >
                          {{ tool.key }}
                        </VChip>
                        <VChip
                          v-if="tool.tool_type"
                          size="x-small"
                          :color="getToolTypeMeta(tool.tool_type).color"
                          variant="tonal"
                          label
                        >
                          {{ getToolTypeMeta(tool.tool_type).label }}
                        </VChip>
                        <VChip
                          v-if="tool.impact_level"
                          size="x-small"
                          :color="getImpactLevelMeta(tool.impact_level).color"
                          variant="outlined"
                          label
                        >
                          {{ getImpactLevelMeta(tool.impact_level).label }}
                        </VChip>
                        <VChip
                          v-if="tool.module"
                          size="x-small"
                          color="secondary"
                          variant="tonal"
                          label
                        >
                          {{ tool.module }}
                        </VChip>
                        <VChip
                          v-if="tool.required_permission"
                          size="x-small"
                          color="warning"
                          variant="tonal"
                          label
                        >
                          {{ tool.required_permission }}
                        </VChip>
                      </div>

                      <div
                        v-if="tool.description"
                        class="text-body-2 text-medium-emphasis mt-1"
                      >
                        {{ tool.description }}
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
                icon="tabler-tool-off"
                size="40"
                class="mb-3 text-disabled"
              />
              <div class="text-body-1 font-weight-medium">
                {{ tools.length ? 'Không tìm thấy Tool phù hợp' : 'Chưa có Tool nào đăng ký' }}
              </div>
              <div
                v-if="tools.length"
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
            Đã chọn <strong class="text-primary">{{ draftSelected.length }}</strong> / {{ tools.length }} Tools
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
              color="primary"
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
.tool-picker-body {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.tool-picker-scroll {
  min-block-size: 0;
  inline-size: 100%;
}

.tool-picker-card {
  transition: border-color 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
}

.tool-picker-card:hover {
  border-color: rgba(var(--v-theme-primary), 0.5) !important;
}

.tool-picker-card--selected {
  background-color: rgba(var(--v-theme-primary), 0.05);
}

.tool-picker-card__content {
  flex: 1 1 auto;
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
</style>
