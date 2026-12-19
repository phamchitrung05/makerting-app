<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh công cụ Bảng dữ liệu chuẩn Core (`CoreTableToolbar`).
  =====================================================================
  Gồm:
  - Ô Tìm kiếm (`Q Tìm kiếm`).
  - Nút Bộ lọc (`tabler-filter`) kèm Badge số lượng đang lọc -> mở menu dọc
    có nút `Đặt lại`, các field lọc động (Select, Remote Search Select, Date...)
    và nút `Áp dụng bộ lọc`.
  - Nút Cột hiển thị (`tabler-columns-3`) -> mở menu tick bật/tắt cột & `Mặc định`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { reactive, ref, watch } from 'vue'
import { coreTableApi } from '../services/tableApi'

const props = defineProps({
  search: { type: String, default: '' },
  searchPlaceholder: { type: String, default: 'Tìm kiếm' },
  filters: { type: Object, default: () => ({}) },
  filterSchemas: { type: Array, default: () => [] },
  activeFilterCount: { type: Number, default: 0 },
  columns: { type: Array, default: () => [] },
  visibleColumnKeys: { type: Array, default: () => [] },
})

const emit = defineEmits([
  'update:search',
  'applyFilters',
  'resetFilters',
  'toggleColumn',
  'resetColumns',
])

defineOptions({ name: 'CoreTableToolbar' })

const filterMenuOpen = ref(false)
const columnMenuOpen = ref(false)
const draftFilters = ref({})

const remoteOptions = reactive({})
const remoteLoading = reactive({})
const remoteTimers = {}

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
</script>

<template>
  <div class="d-flex flex-wrap align-center justify-end gap-3 pa-4">
    <slot name="prepend" />

    <!-- Ô tìm kiếm -->
    <AppTextField
      :model-value="search"
      :placeholder="searchPlaceholder"
      prepend-inner-icon="tabler-search"
      clearable
      density="compact"
      style="max-inline-size: 300px; min-inline-size: 220px;"
      @update:model-value="val => emit('update:search', val ?? '')"
    />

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
</template>
