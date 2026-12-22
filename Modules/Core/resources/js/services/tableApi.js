/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API cấu hình Bộ lọc & Cột bảng dùng chung ở Core.
 * =====================================================================
 */
import { $api } from '@/utils/api'

export const coreTableApi = {
  /** CHỨC NĂNG: Lấy metadata `filters` & `columns` của trang list theo `scope`. */
  getSchema(scope, opts = {}) {
    return $api(`/v1/admin/core/tables/${scope}`, {
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Tra cứu option động cho filter kiểu `remote_select` (vd Khách hàng). */
  lookupFilterOptions(url, params = {}, opts = {}) {
    return $api(url, {
      params,
      signal: opts.signal,
    })
  },

  /** CHỨC NĂNG: Thực thi bulk action `mode: 'server'` theo `scope` cho danh sách ID đã chọn. */
  runBulkAction(scope, payload = {}, opts = {}) {
    return $api(`/v1/admin/core/tables/${scope}/bulk`, {
      method: 'POST',
      body: payload,
      signal: opts.signal,
    })
  },
}
