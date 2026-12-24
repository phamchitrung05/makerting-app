<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh công cụ Bảng dữ liệu chuẩn Core (`CoreTableToolbar`).
  =====================================================================
  Gồm:
  - Nút Thao tác hàng loạt (`tabler-list-check`) kèm Badge số dòng đang chọn -> chỉ hiện
  khi chọn ít nhất 1 dòng, mở context menu chứa các hàm bulk của module.
  - Ô Tìm kiếm (`Q Tìm kiếm`).
  - Nút Bộ lọc (`tabler-filter`) kèm Badge số lượng đang lọc -> mở menu dọc
  có nút `Đặt lại`, các field lọc động (Select, Remote Search Select, Date...)
  và nút `Áp dụng bộ lọc`.
  - Nút Cột hiển thị (`tabler-columns-3`) -> mở menu tick bật/tắt cột & `Mặc định`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, shallowRef, watch } from 'vue'
import { coreTableApi } from '../services/tableApi'
import CoreBulkConfirmDialog from './dialogs/CoreBulkConfirmDialog.vue'

const props = defineProps({
  search: { type: String, default: '' },
  searchPlaceholder: { type: String, default: 'Tìm kiếm' },
  searchMinWidth: { type: String, default: '220px' },
  searchMaxWidth: { type: String, default: '300px' },
  searchDensity: { type: String, default: 'compact' },
  filters: { type: Object, default: () => ({}) },
  filterSchemas: { type: Array, default: () => [] },
  activeFilterCount: { type: Number, default: 0 },
  columns: { type: Array, default: () => [] },
  visibleColumnKeys: { type: Array, default: () => [] },
  selectedIds: { type: Array, default: () => [] },
  bulkActions: { type: Array, default: () => [] },
  bulkRunning: { type: Boolean, default: false },
  bulkExecute: { type: Function, default: null },
})

const emit = defineEmits([
  'update:search',
  'applyFilters',
  'resetFilters',
  'toggleColumn',
  'resetColumns',
  'clearSelection',
  'bulkClientAction',
  'bulkAction',
  'bulkCompleted',
])

defineOptions({ name: 'CoreTableToolbar' })

const filterMenuOpen = shallowRef(false)
const bulkMenuOpen = shallowRef(false)
const columnMenuOpen = shallowRef(false)
const draftFilters = ref({})

const remoteOptions = reactive({})
const remoteLoading = reactive({})
const remoteTimers = {}

const confirmDialogOpen = shallowRef(false)
const activeBulkAction = ref(null)

const snackbarOpen = shallowRef(false)
const snackbarColor = shallowRef('success')
const snackbarText = shallowRef('')

const normalizedSelectedIds = computed(() => {
  if (!Array.isArray(props.selectedIds))
    return []

  const seen = new Set()
  const out = []

  for (const raw of props.selectedIds) {
    const num = Number(raw && typeof raw === 'object' ? raw.id : raw)
    if (!Number.isInteger(num) || num <= 0 || seen.has(num))
      continue

    seen.add(num)
    out.push(num)
  }

  return out
})

const selectedCount = computed(() => normalizedSelectedIds.value.length)

const showBulkMenu = computed(() => selectedCount.value > 0 && props.bulkActions.length > 0)

watch(showBulkMenu, visible => {
  if (!visible)
    bulkMenuOpen.value = false
})

watch(filterMenuOpen, isOpen => {
  if (isOpen)
    draftFilters.value = { ...(props.filters || {}) }
})

function remoteOptionsFor(schema) {
  return remoteOptions[schema.key] || []
}

async function fetchRemoteOptions(schema, keyword = '') {
  if (!schema?.lookup_url)
    return

  remoteLoading[schema.key] = true

  try {
    const selectedVal = draftFilters.value?.[schema.key]

    const params = {
      search: String(keyword || '').trim(),
      limit: 20,
    }

    if (!params.search && selectedVal)
      params.ids = String(selectedVal)

    const res = await coreTableApi.lookupFilterOptions(schema.lookup_url, params)
    const rows = Array.isArray(res?.items) ? res.items : (Array.isArray(res) ? res : [])

    remoteOptions[schema.key] = rows
  } catch {
    // Giữ lại danh sách đang có nếu lỗi mạng tạm thời.
  } finally {
    remoteLoading[schema.key] = false
  }
}

function onRemoteMenuToggle(schema, isOpen) {
  if (isOpen && (!remoteOptions[schema.key] || !remoteOptions[schema.key].length))
    fetchRemoteOptions(schema, '')
}

function onRemoteSearch(schema, keyword) {
  clearTimeout(remoteTimers[schema.key])
  remoteTimers[schema.key] = setTimeout(() => {
    fetchRemoteOptions(schema, keyword)
  }, 250)
}

function handleApplyFilters() {
  emit('applyFilters', { ...draftFilters.value })
}

function handleResetFilters() {
  draftFilters.value = {}
  emit('resetFilters')
}

function isColumnChecked(col) {
  if (col.locked)
    return true

  return (props.visibleColumnKeys || []).includes(col.key)
}

function showBulkFeedback(outcome) {
  const errors = Array.isArray(outcome?.result?.errors) ? outcome.result.errors : []
  let text = outcome?.message || 'Đã hoàn tất thao tác hàng loạt.'

  if (errors.length > 0) {
    const preview = errors
      .slice(0, 2)
      .map(err => `#${err.id}: ${err.reason}`)
      .join(' • ')

    const suffix = errors.length > 2 ? ` (+${errors.length - 2} mục khác)` : ''

    text = `${text} ${preview}${suffix}`
  }

  snackbarColor.value = outcome?.color || (outcome?.ok ? 'success' : 'error')
  snackbarText.value = text
  snackbarOpen.value = true
}

async function runServerAction(action, payload = {}) {
  if (typeof props.bulkExecute === 'function') {
    const outcome = await props.bulkExecute(action, payload)

    confirmDialogOpen.value = false
    activeBulkAction.value = null
    showBulkFeedback(outcome)
    emit('bulkCompleted', outcome)

    return
  }

  confirmDialogOpen.value = false
  activeBulkAction.value = null
  emit('bulkAction', action, normalizedSelectedIds.value, payload)
}

function handleBulkButtonClick(action) {
  if (!action || props.bulkRunning)
    return

  bulkMenuOpen.value = false

  if (action.mode === 'client') {
    emit('bulkClientAction', action, normalizedSelectedIds.value)

    return
  }

  const hasConfirm = Boolean(action.confirm)
  const hasFields = Array.isArray(action.fields) && action.fields.length > 0
  if (hasConfirm || hasFields) {
    activeBulkAction.value = action
    confirmDialogOpen.value = true

    return
  }

  runServerAction(action, {})
}

function handleClearSelectionFromMenu() {
  bulkMenuOpen.value = false
  emit('clearSelection')
}

function handleBulkConfirm(payload) {
  if (!activeBulkAction.value)
    return

  runServerAction(activeBulkAction.value, payload)
}
</script>

<template>
  <div>
    <!-- Thanh công cụ tìm kiếm / bulk / lọc / cột hiển thị -->
    <div class="d-flex flex-wrap align-center justify-end gap-3 pa-4">
      <slot name="prepend" />

      <!-- Ô tìm kiếm -->
      <AppTextField
        :model-value="search"
        :placeholder="searchPlaceholder"
        prepend-inner-icon="tabler-search"
        clearable
        :density="searchDensity"
        :style="{
          flex: '1 1 auto',
          minInlineSize: searchMinWidth,
          maxInlineSize: searchMaxWidth,
        }"
        @update:model-value="val => emit('update:search', val ?? '')"
      />

      <!-- Nút Bulk Actions + Context Menu (chỉ hiện khi có dòng được chọn) -->
      <VMenu
        v-if="showBulkMenu"
        v-model="bulkMenuOpen"
        location="bottom end"
        offset="8"
      >
        <template #activator="{ props: bulkProps }">
          <VBadge
            :content="selectedCount"
            color="primary"
            location="top end"
            offset-x="4"
            offset-y="4"
          >
            <VBtn
              v-bind="bulkProps"
              icon="tabler-list-check"
              variant="tonal"
              color="primary"
              size="small"
              :loading="bulkRunning"
              :disabled="bulkRunning"
              title="Thao tác hàng loạt"
            />
          </VBadge>
        </template>

        <VCard
          width="260"
          elevation="8"
          rounded="lg"
        >
          <div class="d-flex align-center justify-space-between px-4 pt-3 pb-2">
            <div>
              <div class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                Thao tác hàng loạt
              </div>
              <div class="text-caption text-medium-emphasis">
                Đã chọn {{ selectedCount }} dòng
              </div>
            </div>
            <VBtn
              variant="text"
              color="error"
              size="small"
              density="compact"
              :disabled="bulkRunning"
              @click="handleClearSelectionFromMenu"
            >
              Bỏ chọn
            </VBtn>
          </div>

          <VDivider />

          <VList
            density="compact"
            class="py-1"
          >
            <VListItem
              v-for="action in bulkActions"
              :key="action.key"
              :disabled="bulkRunning"
              @click="handleBulkButtonClick(action)"
            >
              <template #prepend>
                <VIcon
                  :icon="action.icon || 'tabler-bolt'"
                  :color="action.color || 'primary'"
                  size="18"
                />
              </template>
              <VListItemTitle class="text-body-2 font-weight-medium">
                {{ action.label }}
              </VListItemTitle>
            </VListItem>
          </VList>
        </VCard>
      </VMenu>

      <!-- Nút Bộ lọc + Popover Context Menu -->
      <VMenu
        v-model="filterMenuOpen"
        :close-on-content-click="false"
        location="bottom end"
        offset="8"
      >
        <template #activator="{ props: menuProps }">
          <VBadge
            :content="activeFilterCount"
            color="primary"
            location="top end"
            offset-x="4"
            offset-y="4"
          >
            <VBtn
              v-bind="menuProps"
              icon="tabler-filter"
              variant="tonal"
              color="secondary"
              size="small"
              title="Bộ lọc"
            />
          </VBadge>
        </template>

        <VCard
          width="320"
          elevation="8"
          rounded="lg"
        >
          <div class="d-flex align-center justify-space-between px-4 pt-3 pb-2">
            <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
              Bộ lọc
            </span>
            <VBtn
              variant="text"
              color="error"
              size="small"
              density="compact"
              @click="handleResetFilters"
            >
              Đặt lại
            </VBtn>
          </div>

          <VDivider />

          <VCardText
            class="d-flex flex-column gap-3 pa-4"
            style="max-block-size: 68vh; overflow-y: auto;"
          >
            <template v-if="filterSchemas.length">
              <template
                v-for="field in filterSchemas"
                :key="field.key"
              >
                <AppSelect
                  v-if="field.type === 'select' || field.type === 'boolean'"
                  v-model="draftFilters[field.key]"
                  :label="field.label"
                  :placeholder="field.placeholder || 'Tất cả'"
                  :items="field.options || []"
                  item-title="title"
                  item-value="value"
                  clearable
                  density="compact"
                  hide-details="auto"
                />

                <AppAutocomplete
                  v-else-if="field.type === 'remote_select'"
                  v-model="draftFilters[field.key]"
                  :label="field.label"
                  :placeholder="field.placeholder || 'Tất cả'"
                  :items="remoteOptionsFor(field)"
                  :item-title="field.item_title || 'name'"
                  :item-value="field.item_value || 'id'"
                  :loading="Boolean(remoteLoading[field.key])"
                  clearable
                  density="compact"
                  hide-details="auto"
                  no-filter
                  @update:menu="isOpen => onRemoteMenuToggle(field, isOpen)"
                  @update:search="q => onRemoteSearch(field, q)"
                />

                <AppTextField
                  v-else-if="field.type === 'date'"
                  v-model="draftFilters[field.key]"
                  :label="field.label"
                  type="date"
                  clearable
                  density="compact"
                  hide-details="auto"
                />

                <AppTextField
                  v-else
                  v-model="draftFilters[field.key]"
                  :label="field.label"
                  :type="field.type === 'number' ? 'number' : 'text'"
                  :placeholder="field.placeholder || ''"
                  clearable
                  density="compact"
                  hide-details="auto"
                />
              </template>

              <VBtn
                color="primary"
                variant="flat"
                block
                class="mt-1"
                @click="handleApplyFilters"
              >
                Áp dụng bộ lọc
              </VBtn>
            </template>

            <div
              v-else
              class="d-flex align-center justify-center gap-2 py-6 text-body-2 text-medium-emphasis"
            >
              <VProgressCircular
                indeterminate
                size="18"
                width="2"
                color="primary"
              />
              <span>Đang tải bộ lọc...</span>
            </div>
          </VCardText>
        </VCard>
      </VMenu>

      <!-- Nút Cột hiển thị + Popover Checkbox -->
      <VMenu
        v-if="columns.length"
        v-model="columnMenuOpen"
        :close-on-content-click="false"
        location="bottom end"
        offset="8"
      >
        <template #activator="{ props: colProps }">
          <VBtn
            v-bind="colProps"
            icon="tabler-columns-3"
            variant="tonal"
            color="secondary"
            size="small"
            title="Chọn cột hiển thị"
          />
        </template>

        <VCard
          width="250"
          elevation="8"
          rounded="lg"
        >
          <div class="d-flex align-center justify-space-between px-4 pt-3 pb-2">
            <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
              Cột hiển thị
            </span>
            <VBtn
              variant="text"
              color="primary"
              size="small"
              density="compact"
              @click="emit('resetColumns')"
            >
              Mặc định
            </VBtn>
          </div>

          <VDivider />

          <VCardText
            class="d-flex flex-column gap-1 pa-3"
            style="max-block-size: 60vh; overflow-y: auto;"
          >
            <VCheckbox
              v-for="col in columns"
              :key="col.key"
              :model-value="isColumnChecked(col)"
              :disabled="col.locked"
              :label="col.title || col.key"
              density="compact"
              hide-details
              color="primary"
              @update:model-value="emit('toggleColumn', col.key)"
            />
          </VCardText>
        </VCard>
      </VMenu>

      <slot name="append" />
    </div>

    <CoreBulkConfirmDialog
      v-model="confirmDialogOpen"
      :action="activeBulkAction"
      :selected-count="selectedCount"
      :loading="bulkRunning"
      @confirm="handleBulkConfirm"
    />

    <VSnackbar
      v-model="snackbarOpen"
      :color="snackbarColor"
      :timeout="5000"
      location="top end"
    >
      {{ snackbarText }}
    </VSnackbar>
  </div>
</template>
