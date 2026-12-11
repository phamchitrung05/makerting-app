/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi API module Media.
 * =====================================================================
 * Bọc $api (ofetch, tự unwrap BaseResponse.data) cho endpoint:
 * - GET    /v1/admin/media/assets          -> assets() dataTable + filter
 * - GET    /v1/admin/media/assets/options  -> assetOptions() dropdown nhẹ
 * - GET    /v1/admin/media/assets/folders  -> folders()
 * - GET    /v1/admin/media/assets/{id}     -> asset()
 * - POST   /v1/admin/media/assets          -> upload(file(s)) multipart
 * - PUT    /v1/admin/media/assets/{id}     -> updateAsset()
 * - DELETE /v1/admin/media/assets/{id}     -> deleteAsset()
 * - GET    /v1/admin/media/assets/{id}/stream -> streamUrl() (url thô)
 * - GET    /v1/admin/media/assets/{id}/share-link -> shareLink() (signed URL tạm 60 phút)
 * - GET    /v1/admin/media/slots           -> slots() metadata registry
 * - GET    /v1/admin/media/usages          -> usages() của model+slot
 * - POST   /v1/admin/media/usages          -> attach() gán media
 * - DELETE /v1/admin/media/usages          -> detach() gỡ media
 * - GET    /v1/admin/media/ai-image/models -> aiImageModels() danh sách model AI tạo ảnh
 * - POST   /v1/admin/media/ai-image/suggest-prompt -> suggestAiImagePrompt() AI gợi ý prompt (Step 1)
 * - POST   /v1/admin/media/ai-image/generate -> generateAiImages() dispatch job tạo ảnh (Step 2)
 * - GET    /v1/admin/media/ai-image/jobs/{jobId} -> aiImageJobStatus() polling tiến độ
 * - POST   /v1/admin/media/ai-image/save   -> saveAiImage() lưu preview vào thư viện
 *
 * upload() tự dựng FormData khi có File|Blob — còn lại dùng JSON body.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/media'
const API_BASE = import.meta.env.VITE_API_BASE_URL || '/api'

export const mediaApi = {
  /* Danh sách media phân trang + filter {kind,visibility,folder,channel_group_id,search,itemsPerPage,page,sortBy,orderBy}. */
  assets(params = {}) {
    return $api(`${BASE}/assets`, { params })
  },

  /* Options nhẹ cho dropdown — {kind,folder,channel_group_id,search}. */
  assetOptions(params = {}) {
    return $api(`${BASE}/assets/options`, { params })
  },

  /* Danh sách folder distinct đang dùng kèm metadata Google Drive. */
  folders() {
    return $api(`${BASE}/assets/folders`)
  },

  /* Tạo thư mục Media mới (tự tạo trên Google Drive nếu không nhập Folder ID riêng). */
  createFolder(payload) {
    return $api(`${BASE}/folders`, { method: 'POST', body: payload })
  },

  /* Gắn, đổi hoặc gỡ Google Drive Folder ID riêng cho một thư mục. */
  updateFolder(payload) {
    return $api(`${BASE}/folders`, { method: 'PUT', body: payload })
  },

  /* Xóa thư mục Media theo chế độ an toàn ('move_to_parent' | 'trash_assets'). */
  deleteFolder(payload) {
    return $api(`${BASE}/folders`, { method: 'DELETE', body: payload })
  },

  /* Đồng bộ ngay các tệp của một thư mục cụ thể lên Google Drive. */
  syncFolderDrive(payload) {
    return $api(`${BASE}/folders/sync-drive`, { method: 'POST', body: payload })
  },

  /* Lấy thông tin dung lượng ổ đĩa Google Drive (có cache 5 phút, truyền refresh: 1 để làm mới). */
  googleDriveQuota(params = {}) {
    return $api(`${BASE}/storage/google-drive/quota`, { params })
  },

  /* Thống kê tổng số tệp & dung lượng toàn thư viện (active + trash). */
  stats() {
    return $api(`${BASE}/assets/stats`)
  },

  /* Chuyển hàng loạt asset sang thư mục đích. */
  bulkMoveFolder(ids, folder) {
    return $api(`${BASE}/assets/bulk-folder`, { method: 'POST', body: { ids, folder } })
  },

  /* Chi tiết 1 asset (kèm usages + creator/channel_group; hỗ trợ { trashed: 1 }). */
  asset(id, params = {}) {
    return $api(`${BASE}/assets/${id}`, { params })
  },

  /*
   * CHỨC NĂNG: Upload 1 file -> MediaAsset.
   * INPUT: File|Blob, {folder,visibility,channel_group_id,title,alt_text,allowed_kinds,dedupe}.
   * OUTPUT: asset vừa tạo (hoặc cũ khi dedupe).
   */
  upload(file, options = {}) {
    const form = new FormData()

    form.append('file', file, options.file_name || file.name || 'file')
    for (const [k, v] of Object.entries(options)) {
      if (v === undefined || v === null) { continue }
      if (Array.isArray(v)) {
        // Laravel FormRequest đọc array qua key[] — gửi từng phần tử.
        v.forEach(item => form.append(`${k}[]`, item))
      } else {
        form.append(k, v)
      }
    }

    return $api(`${BASE}/assets`, { method: 'POST', body: form })
  },

  /*
   * CHỨC NĂNG: Upload nhiều file (files[]) -> mảng MediaAsset.
   * INPUT: File[]|Blob[], options.
   */
  uploadMany(files, options = {}) {
    const form = new FormData()
    for (const f of files) {
      form.append('files[]', f, f.name || 'file')
    }
    for (const [k, v] of Object.entries(options)) {
      if (v === undefined || v === null) { continue }
      if (Array.isArray(v)) {
        // Laravel FormRequest đọc array qua key[] — gửi từng phần tử.
        v.forEach(item => form.append(`${k}[]`, item))
      } else {
        form.append(k, v)
      }
    }

    return $api(`${BASE}/assets`, { method: 'POST', body: form })
  },

  /* Cập nhật metadata asset (title/alt/folder/visibility/channel_group_id). */
  updateAsset(id, payload) {
    return $api(`${BASE}/assets/${id}`, { method: 'PUT', body: payload })
  },

  /* Soft delete asset. */
  deleteAsset(id) {
    return $api(`${BASE}/assets/${id}`, { method: 'DELETE' })
  },

  /* Khôi phục asset đã soft-delete từ thùng rác. */
  restoreAsset(id) {
    return $api(`${BASE}/assets/${id}/restore`, { method: 'POST' })
  },

  /* Xóa vĩnh viễn asset (DB + file vật lý Spatie). */
  forceDeleteAsset(id) {
    return $api(`${BASE}/assets/${id}/force`, { method: 'DELETE' })
  },

  /* URL stream file vật lý (cho video private / preview) — có tiền tố /api. */
  streamUrl(id) {
    return `${API_BASE}${BASE}/assets/${id}/stream`
  },

  /* Tạo signed share URL tạm thời (TTL 60 phút) để chia sẻ asset private. */
  shareLink(id) {
    return $api(`${BASE}/assets/${id}/share-link`)
  },

  /* Metadata slot registry (kind/maxItems/visibility/label). */
  slots() {
    return $api(`${BASE}/slots`)
  },

  /* Usages của model+slot — {linkable_type,linkable_id,slot}. */
  usages(params) {
    return $api(`${BASE}/usages`, { params })
  },

  /* Gán media vào model — mode 'attach'|'replace'|'sync'. */
  attach(payload) {
    return $api(`${BASE}/usages`, { method: 'POST', body: payload })
  },

  /* Gỡ media khỏi model — {linkable_type,linkable_id,slot,media_asset_ids?,detach_all?}. */
  detach(payload) {
    return $api(`${BASE}/usages`, { method: 'DELETE', body: payload })
  },

  /* Danh sách model AI khả dụng cho capability image_generation + default_model_id. */
  aiImageModels() {
    return $api(`${BASE}/ai-image/models`)
  },

  /* Bước 1: Gửi mô tả + ảnh tham chiếu cho AI văn bản/vision gợi ý prompt tối ưu. */
  suggestAiImagePrompt(payload) {
    return $api(`${BASE}/ai-image/suggest-prompt`, { method: 'POST', body: payload })
  },

  /* Bước 2: Khởi tạo job nền tạo ảnh preview AI (HTTP 202 Accepted) -> tracker job. */
  generateAiImages(payload) {
    return $api(`${BASE}/ai-image/generate`, { method: 'POST', body: payload })
  },

  /* Polling trạng thái & kết quả preview của job tạo ảnh AI. */
  aiImageJobStatus(jobId) {
    return $api(`${BASE}/ai-image/jobs/${encodeURIComponent(jobId)}`)
  },

  /* Lưu một ảnh preview AI tạm thành MediaAsset chính thức. */
  saveAiImage(payload) {
    return $api(`${BASE}/ai-image/save`, { method: 'POST', body: payload })
  },
}
