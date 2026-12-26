/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tầng gọi API chuẩn cho module Imposition bọc trên `$api`.
 * =====================================================================
 *
 * CÁC HÀM TRONG FILE:
 * - getEngineHealth(): kiểm tra trạng thái kết nối Python Graphics Engine.
 * - listPresets() / createPreset() / updatePreset() / setDefaultPreset() / deletePreset():
 *   quản trị Phôi Khổ Giấy & Bon máy bế (`.pdf` / `.plt`).
 * - listProjects() / getProject() / createProject() / updateProject() / deleteProject() / linkOrder():
 *   CRUD phiên bình file và liên kết đơn hàng.
 * - analyzeItem() / updateItem() / deleteItem() / fetchItemPreviewBlob():
 *   upload & phân tích tách nền Flood-Fill, cập nhật số lượng và tải ảnh preview.
 * - previewLayout() / exportProject() / downloadExportFile():
 *   tính tọa độ bố cục + giá DC-A3, đẩy Job xuất file và tải `.pdf`/`.plt`/`.svg`.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/imposition'

/**
 * CHỨC NĂNG: Kiểm tra trạng thái hoạt động của Python Engine dùng chung (`Modules/Core`).
 * INPUT : không. OUTPUT: Promise<{ok, status, ...}>. SIDE EFFECT: gọi HTTP GET.
 */
export function getEngineHealth() {
  return $api('/v1/admin/core/python-engine/health', { method: 'GET' })
}

/**
 * CHỨC NĂNG: Lấy danh sách phôi khổ giấy (`onlyActive` tùy chọn).
 * INPUT : { onlyActive?: boolean }. OUTPUT: Promise<{items, total}>. SIDE EFFECT: gọi HTTP GET.
 */
export function listPresets({ onlyActive = false } = {}) {
  return $api(`${BASE}/presets`, {
    method: 'GET',
    query: onlyActive ? { only_active: 1 } : {},
  })
}

/**
 * CHỨC NĂNG: Tạo mới phôi khổ giấy (hỗ trợ FormData đính kèm `.pdf` bon & `.plt`).
 * INPUT : FormData | Record<string, any> payload. OUTPUT: Promise<{preset, inspect_warnings}>.
 */
export function createPreset(payload) {
  return $api(`${BASE}/presets`, {
    method: 'POST',
    body: payload,
  })
}

/**
 * CHỨC NĂNG: Cập nhật phôi khổ giấy (dùng POST với FormData để PHP nhận file multipart chuẩn).
 * INPUT : number|string presetId, FormData | Record<string, any> payload. OUTPUT: Promise<{preset, inspect_warnings}>.
 */
export function updatePreset(presetId, payload) {
  return $api(`${BASE}/presets/${presetId}`, {
    method: 'POST',
    body: payload,
  })
}

/**
 * CHỨC NĂNG: Đặt phôi khổ giấy làm mặc định của xưởng.
 * INPUT : number|string presetId. OUTPUT: Promise<Preset>.
 */
export function setDefaultPreset(presetId) {
  return $api(`${BASE}/presets/${presetId}/set-default`, { method: 'POST' })
}

/**
 * CHỨC NĂNG: Xóa phôi khổ giấy chưa bị tham chiếu.
 * INPUT : number|string presetId. OUTPUT: Promise<null>.
 */
export function deletePreset(presetId) {
  return $api(`${BASE}/presets/${presetId}`, { method: 'DELETE' })
}

/**
 * CHỨC NĂNG: Liệt kê phân trang các phiên bình file.
 * INPUT : { page?, per_page?, status?, order_id?, search? }. OUTPUT: Promise<{items, pagination}>.
 */
export function listProjects(params = {}) {
  return $api(`${BASE}/projects`, { method: 'GET', query: params })
}

/**
 * CHỨC NĂNG: Lấy chi tiết 1 phiên bình file kèm phôi giấy & danh sách mẫu tem.
 * INPUT : number|string projectId. OUTPUT: Promise<Project>.
 */
export function getProject(projectId, { view = null, signal } = {}) {
  return $api(`${BASE}/projects/${projectId}`, {
    method: 'GET',
    query: view ? { view } : undefined,
    signal,
  })
}

/**
 * CHỨC NĂNG: Khởi tạo phiên bình file mới.
 * INPUT : Record<string, any> payload. OUTPUT: Promise<Project>.
 */
export function createProject(payload = {}) {
  return $api(`${BASE}/projects`, { method: 'POST', body: payload })
}

/**
 * CHỨC NĂNG: Cập nhật thông số hình học / khổ giấy / chính sách của phiên bình.
 * INPUT : number|string projectId, Record<string, any> payload. OUTPUT: Promise<Project>.
 */
export function updateProject(projectId, payload, { signal } = {}) {
  return $api(`${BASE}/projects/${projectId}`, { method: 'PATCH', body: payload, signal })
}

/**
 * CHỨC NĂNG: Lưu chính thức bài bình vào danh sách đã lưu (`is_saved = true`).
 * INPUT : number|string projectId, Record<string, any> payload. OUTPUT: Promise<Project>.
 */
export function saveProject(projectId, payload = {}) {
  return $api(`${BASE}/projects/${projectId}/save`, { method: 'POST', body: payload })
}

/**
 * CHỨC NĂNG: Xóa phiên bình file cùng tệp tạm trên máy chủ.
 * INPUT : number|string projectId. OUTPUT: Promise<null>.
 */
export function deleteProject(projectId) {
  return $api(`${BASE}/projects/${projectId}`, { method: 'DELETE' })
}

/**
 * CHỨC NĂNG: Hủy phiên tạm chưa lưu bằng `keepalive` khi người dùng đóng tab hoặc rời trang.
 * INPUT : number|string projectId. OUTPUT: Promise<null>.
 */
export function deleteProjectKeepalive(projectId) {
  return $api(`${BASE}/projects/${projectId}`, { method: 'DELETE', keepalive: true })
}

/**
 * CHỨC NĂNG: Gắn hoặc gỡ liên kết lỏng `order_id` cho phiên bình.
 * INPUT : number|string projectId, number|null orderId. OUTPUT: Promise<Project>.
 */
export function linkOrder(projectId, orderId) {
  return $api(`${BASE}/projects/${projectId}/link-order`, {
    method: 'POST',
    body: { order_id: orderId ?? null },
  })
}

/**
 * CHỨC NĂNG: Upload ảnh mẫu mới (FormData) hoặc phân tích lại mẫu có sẵn (JSON `item_id`).
 * INPUT : number|string projectId, FormData | Record<string, any> payload.
 * OUTPUT: Promise<{item, analyzed, project}>.
 */
export function analyzeItem(projectId, payload, { signal } = {}) {
  return $api(`${BASE}/projects/${projectId}/items/analyze`, {
    method: 'POST',
    body: payload,
    signal,
  })
}

/**
 * CHỨC NĂNG: Cập nhật nhanh nhãn, số lượng hoặc thứ tự của 1 mẫu tem.
 * INPUT : number|string projectId, number|string itemId, Record<string, any> payload.
 * OUTPUT: Promise<Item>.
 */
export function updateItem(projectId, itemId, payload, { signal } = {}) {
  return $api(`${BASE}/projects/${projectId}/items/${itemId}`, {
    method: 'PATCH',
    body: payload,
    signal,
  })
}

/**
 * CHỨC NĂNG: Xóa 1 mẫu tem khỏi phiên bình.
 * INPUT : number|string projectId, number|string itemId. OUTPUT: Promise<null>.
 */
export function deleteItem(projectId, itemId) {
  return $api(`${BASE}/projects/${projectId}/items/${itemId}`, { method: 'DELETE' })
}

/**
 * CHỨC NĂNG: Tải nhị phân ảnh preview (có gắn Bearer token) để dựng Object URL cho Canvas/Sidebar.
 * INPUT : number|string projectId, number|string itemId, 'processed'|'bleed'|'original' variant.
 * OUTPUT: Promise<Blob>.
 */
export function fetchItemPreviewBlob(projectId, itemId, variant = 'processed', version = null) {
  return $api(`${BASE}/projects/${projectId}/items/${itemId}/preview`, {
    method: 'GET',
    query: version ? { variant, v: version } : { variant },
    responseType: 'blob',
  })
}

/**
 * CHỨC NĂNG: Tải ảnh PNG duyệt khách (`client_preview` bản sạch hoặc `tech_proof` bản có đường bế) về máy.
 * INPUT : number|string projectId, number|string itemId, 'client_preview'|'tech_proof' variant, string filePrefix.
 * OUTPUT: Promise<void>. SIDE EFFECT: kích hoạt tải file PNG trên trình duyệt.
 */
async function unwrapBlobError(error) {
  const raw = error?.response?._data ?? error?.data
  if (raw instanceof Blob) {
    try {
      const text = await raw.text()
      const parsed = JSON.parse(text)
      if (parsed?.message)
        return new Error(parsed.message)
    } catch {
      // Giữ lỗi gốc nếu không phải JSON
    }
  }
  return error
}

export async function downloadItemProofPng(projectId, itemId, variant = 'client_preview', filePrefix = 'proof') {
  let blob
  try {
    blob = await fetchItemPreviewBlob(projectId, itemId, variant)
  } catch (e) {
    throw await unwrapBlobError(e)
  }
  const url = URL.createObjectURL(blob)
  try {
    const link = document.createElement('a')
    link.href = url
    link.download = `${filePrefix}-${variant}.png`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
  } finally {
    setTimeout(() => URL.revokeObjectURL(url), 10000)
  }
}

/**
 * CHỨC NĂNG: Tính bố cục bình bài (`include_placements=true`) và tạm tính giá `DC-A3`.
 * INPUT : number|string projectId, Record<string, any> overrides.
 * OUTPUT: Promise<{layout, pricing, project}>.
 */
export function previewLayout(projectId, overrides = {}, { signal } = {}) {
  return $api(`${BASE}/projects/${projectId}/preview-layout`, {
    method: 'POST',
    body: overrides,
    signal,
  })
}

/**
 * CHỨC NĂNG: Đẩy yêu cầu xuất PDF đa Layer + `.PLT` + `.SVG` vào Queue `TaskCenter`.
 * INPUT : number|string projectId. OUTPUT: Promise<{task_run_id, project}>.
 */
export function exportProject(projectId) {
  return $api(`${BASE}/projects/${projectId}/export`, { method: 'POST' })
}

/**
 * CHỨC NĂNG: Tải tệp sản xuất (`pdf` | `plt` | `svg`) về máy người dùng qua Bearer token.
 * INPUT : number|string projectId, 'pdf'|'plt'|'svg' format, string fileCode.
 * OUTPUT: Promise<void>. SIDE EFFECT: kích hoạt tải file trên trình duyệt.
 */
export async function downloadExportFile(projectId, format, fileCode = 'imposition', { itemId = null, filename = null } = {}) {
  const query = itemId ? { item_id: itemId } : undefined
  const ticket = await $api(`${BASE}/projects/${projectId}/download-link/${format}`, {
    method: 'POST',
    query,
  })

  if (ticket?.url) {
    const link = document.createElement('a')
    link.href = ticket.url
    link.download = ticket.filename || filename || `${fileCode}.${format}`
    link.rel = 'noopener'
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    return
  }

  let blob
  try {
    blob = await $api(`${BASE}/projects/${projectId}/download/${format}`, {
      method: 'GET',
      query,
      responseType: 'blob',
    })
  } catch (e) {
    throw await unwrapBlobError(e)
  }

  const url = URL.createObjectURL(blob)
  try {
    const link = document.createElement('a')
    link.href = url
    link.download = filename || `${fileCode}.${format}`
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
  } finally {
    setTimeout(() => URL.revokeObjectURL(url), 10000)
  }
}

/**
 * CHỨC NĂNG: Tìm nhanh danh sách đơn hàng phục vụ hộp thoại gắn `order_id` (tùy quyền `order.view`).
 * INPUT : string search. OUTPUT: Promise<Array<any>>.
 */
export async function lookupRecentOrders(search = '') {
  const res = await $api('/v1/admin/order/orders', {
    method: 'GET',
    query: { per_page: 20, search: search || undefined },
  })

  return Array.isArray(res?.items) ? res.items : (Array.isArray(res?.data) ? res.data : [])
}
