/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable dùng chung quản lý Search, Filter Popover,
 * Bật/Tắt Cột hiển thị (`localStorage`) và Bulk Actions cho mọi page List.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { firstErrorMessage } from '@/utils/api'
import { coreTableApi } from '../services/tableApi'

const schemaCache = new Map()

/**
 * CHỨC NĂNG: Chuẩn hóa danh sách ID từ `VDataTableServer` (`number | string | { id }`)
 * sang mảng số nguyên dương không trùng.
 */
function normalizeSelectedIds(values) {
  if (!Array.isArray(values))
    return []

  const seen = new Set()
  const out = []

  for (const raw of values) {
    const num = Number(raw && typeof raw === 'object' ? raw.id : raw)
    if (!Number.isInteger(num) || num <= 0 || seen.has(num))
      continue

    seen.add(num)
    out.push(num)
  }

  return out
}

/**
 * CHỨC NĂNG: Sinh thông báo kết quả tiếng Việt từ payload `BulkActionResultDto` đã unwrap.
 */
function formatBulkOutcomeMessage(result) {
  const total = Number(result?.total_count ?? 0)
  const succeeded = Number(result?.succeeded_count ?? 0)
  const failed = Number(result?.failed_count ?? 0)

  if (failed === 0)
    return `Đã xử lý thành công ${succeeded}/${total} mục.`

  if (succeeded === 0)
    return `Không thể xử lý mục nào (${failed}/${total} mục bị bỏ qua).`

  return `Đã xử lý ${succeeded}/${total} mục (${failed} mục bị bỏ qua).`
}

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
  const bulkActions = ref(Array.isArray(cachedSchema?.bulk_actions) ? cachedSchema.bulk_actions : [])
  const selectedIds = ref([])
  const bulkRunning = shallowRef(false)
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

  /**
   * CHỨC NĂNG: Tải schema `filters`, `columns` và `bulk_actions` (đã lọc quyền) từ Core API.
   */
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
        const nextFilters = Array.isArray(data.filters) ? data.filters : []
        const nextColumns = Array.isArray(data.columns) ? data.columns : []
        const nextBulkActions = Array.isArray(data.bulk_actions) ? data.bulk_actions : []

        schemaCache.set(scope, {
          filters: nextFilters,
          columns: nextColumns,
          bulk_actions: nextBulkActions,
        })

        schemaFilters.value = nextFilters
        bulkActions.value = nextBulkActions

        if (nextColumns.length) {
          schemaColumns.value = nextColumns
          if (!hasCustomColumns.value) {
            visibleColumnKeys.value = nextColumns
              .filter(col => col.locked || col.default_visible !== false)
              .map(col => col.key)
          }
        }
      }
    } catch {
      // Giữ nguyên defaultHeaders/defaultFilters/bulkActions fallback khi offline hoặc abort.
    } finally {
      if (schemaController === controller)
        schemaLoading.value = false
    }
  }

  /** CHỨC NĂNG: Xóa toàn bộ các dòng đang chọn trên bảng. */
  function clearSelection() {
    selectedIds.value = []
  }

  /**
   * CHỨC NĂNG: Thực thi bulk action `mode: 'server'` qua API Core và trả kết quả chuẩn hóa.
   * INPUT : `action` (object metadata hoặc key chuỗi), `payload` (dữ liệu phụ từ dialog).
   * OUTPUT: `{ ok, action, result, message, color, error? }`.
   */
  async function executeBulkAction(action, payload = {}) {
    const actionKey = typeof action === 'string' ? action : action?.key
    const ids = normalizeSelectedIds(selectedIds.value)

    if (!scope || !actionKey || ids.length === 0 || bulkRunning.value) {
      return {
        ok: false,
        action: actionKey || '',
        result: null,
        message: ids.length === 0 ? 'Vui lòng chọn ít nhất một bản ghi.' : 'Đang xử lý thao tác khác.',
        color: 'warning',
      }
    }

    bulkRunning.value = true
    try {
      const result = await coreTableApi.runBulkAction(scope, {
        action: actionKey,
        ids,
        payload: payload && typeof payload === 'object' ? payload : {},
      })

      const failedCount = Number(result?.failed_count ?? 0)
      const succeededCount = Number(result?.succeeded_count ?? 0)
      const color = failedCount === 0 ? 'success' : (succeededCount > 0 ? 'warning' : 'error')

      clearSelection()

      return {
        ok: true,
        action: actionKey,
        result,
        message: formatBulkOutcomeMessage(result),
        color,
      }
    } catch (error) {
      return {
        ok: false,
        action: actionKey,
        result: null,
        message: firstErrorMessage(error),
        color: 'error',
        error,
      }
    } finally {
      bulkRunning.value = false
    }
  }

  function applyFilters(nextFilters = {}) {
    filters.value = { ...nextFilters }
    clearSelection()
  }

  function setFilter(key, val) {
    filters.value = {
      ...filters.value,
      [key]: val,
    }
    clearSelection()
  }

  function resetFilters() {
    searchQuery.value = ''
    filters.value = { ...initialFilters }
    clearSelection()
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
    bulkActions,
    selectedIds,
    bulkRunning,
    allColumns,
    visibleColumnKeys,
    visibleHeaders,
    activeFilterCount,
    loadSchema,
    clearSelection,
    executeBulkAction,
    applyFilters,
    setFilter,
    resetFilters,
    buildFilterParams,
    toggleColumn,
    resetColumns,
  }
}
