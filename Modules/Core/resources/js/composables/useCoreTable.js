/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable dùng chung quản lý Search, Filter Popover
 * và Bật/Tắt Cột hiển thị (`localStorage`) cho mọi page List.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { coreTableApi } from '../services/tableApi'

const schemaCache = new Map()

function readSavedColumns(storageKey) {
  if (typeof window === 'undefined' || !storageKey)
    return null

  try {
    const raw = window.localStorage.getItem(storageKey)
    if (!raw)
      return null

    const parsed = JSON.parse(raw)

    return Array.isArray(parsed) ? parsed.map(String) : null
  } catch {
    return null
  }
}

function writeSavedColumns(storageKey, keys) {
  if (typeof window === 'undefined' || !storageKey)
    return

  try {
    if (!keys)
      window.localStorage.removeItem(storageKey)
    else
      window.localStorage.setItem(storageKey, JSON.stringify(keys))
  } catch {
    // Bỏ qua nếu trình duyệt chặn localStorage (chế độ ẩn danh nghiêm ngặt).
  }
}

export function useCoreTable({
  scope,
  defaultHeaders = [],
  initialFilters = {},
  storageKey = null,
}) {
  const lsKey = storageKey || `core_table_columns:${scope}`
  const cachedSchema = scope ? schemaCache.get(scope) : null

  const searchQuery = shallowRef('')
  const filters = ref({ ...initialFilters })
  const schemaFilters = ref(Array.isArray(cachedSchema?.filters) ? cachedSchema.filters : [])
  const schemaColumns = ref(Array.isArray(cachedSchema?.columns) ? cachedSchema.columns : [])
  const schemaLoading = shallowRef(false)

  const savedKeys = readSavedColumns(lsKey)
  const hasCustomColumns = shallowRef(Array.isArray(savedKeys))

  const visibleColumnKeys = ref(
    Array.isArray(savedKeys)
      ? savedKeys
      : defaultHeaders
        .filter(col => col.default_visible !== false)
        .map(col => col.key),
  )

  let schemaController = null

  const allColumns = computed(() => {
    const source = schemaColumns.value.length ? schemaColumns.value : defaultHeaders

    return source.map(col => ({
      key: col.key,
      title: col.title ?? '',
      sortable: col.sortable ?? false,
      align: col.align || 'start',
      default_visible: col.default_visible !== false,
      locked: Boolean(col.locked),
    }))
  })

  const visibleHeaders = computed(() => {
    const visibleSet = new Set(visibleColumnKeys.value)

    return allColumns.value
      .filter(col => col.locked || visibleSet.has(col.key))
      .map(col => ({
        key: col.key,
        title: col.title,
        sortable: col.sortable,
        align: col.align,
      }))
  })

  const activeFilterCount = computed(() => {
    let count = 0
    for (const val of Object.values(filters.value || {})) {
      if (val === null || val === undefined || val === '' || val === 'all')
        continue

      if (Array.isArray(val) && val.length === 0)
        continue

      count += 1
    }

    return count
  })

  async function loadSchema() {
    if (!scope)
      return

    if (schemaController)
      schemaController.abort()

    const controller = new AbortController()

    schemaController = controller
    schemaLoading.value = true
    try {
      const data = await coreTableApi.getSchema(scope, { signal: controller.signal })
      if (data && typeof data === 'object') {
        schemaCache.set(scope, {
          filters: Array.isArray(data.filters) ? data.filters : [],
          columns: Array.isArray(data.columns) ? data.columns : [],
        })

        if (Array.isArray(data.filters))
          schemaFilters.value = data.filters

        if (Array.isArray(data.columns) && data.columns.length) {
          schemaColumns.value = data.columns
          if (!hasCustomColumns.value) {
            visibleColumnKeys.value = data.columns
              .filter(col => col.locked || col.default_visible !== false)
              .map(col => col.key)
          }
        }
      }
    } catch {
      // Giữ nguyên defaultHeaders/defaultFilters fallback khi offline hoặc abort.
    } finally {
      if (schemaController === controller)
        schemaLoading.value = false
    }
  }

  function applyFilters(nextFilters = {}) {
    filters.value = { ...nextFilters }
  }

  function setFilter(key, val) {
    filters.value = {
      ...filters.value,
      [key]: val,
    }
  }

  function resetFilters() {
    searchQuery.value = ''
    filters.value = { ...initialFilters }
  }

  function buildFilterParams() {
    const out = {}
    if (String(searchQuery.value || '').trim())
      out.search = String(searchQuery.value).trim()

    for (const [key, val] of Object.entries(filters.value || {})) {
      if (val === null || val === undefined || val === '' || val === 'all')
        continue

      if (Array.isArray(val)) {
        if (val.length > 0)
          out[key] = val.join(',')

        continue
      }

      out[key] = val
    }

    return out
  }

  function toggleColumn(key) {
    const col = allColumns.value.find(c => c.key === key)
    if (!col || col.locked)
      return

    const current = new Set(visibleColumnKeys.value)
    if (current.has(key))
      current.delete(key)
    else
      current.add(key)

    const nextKeys = allColumns.value
      .filter(c => c.locked || current.has(c.key))
      .map(c => c.key)

    visibleColumnKeys.value = nextKeys
    hasCustomColumns.value = true
    writeSavedColumns(lsKey, nextKeys)
  }

  function resetColumns() {
    const defaults = allColumns.value
      .filter(col => col.locked || col.default_visible !== false)
      .map(col => col.key)

    visibleColumnKeys.value = defaults
    hasCustomColumns.value = false
    writeSavedColumns(lsKey, null)
  }

  onMounted(() => {
    loadSchema()
  })

  onBeforeUnmount(() => {
    if (schemaController)
      schemaController.abort()
  })

  return {
    searchQuery,
    filters,
    schemaFilters,
    schemaColumns,
    schemaLoading,
    allColumns,
    visibleColumnKeys,
    visibleHeaders,
    activeFilterCount,
    loadSchema,
    applyFilters,
    setFilter,
    resetFilters,
    buildFilterParams,
    toggleColumn,
    resetColumns,
  }
}
