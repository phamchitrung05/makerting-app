/*
 * =====================================================================
 * CHỨC NĂNG FILE: Service gọi REST API module WritingStyle.
 * =====================================================================
 *
 * Bọc `$api` (ofetch, tự gắn Bearer token và bóc `BaseResponse.data`)
 * cho 11 endpoints tại `/api/v1/admin/writing-style`:
 * - GET    /options                      -> options()
 * - GET    /profiles                     -> list()
 * - POST   /profiles                     -> create()
 * - GET    /profiles/{id}                -> show()
 * - PUT    /profiles/{id}                -> update()
 * - DELETE /profiles/{id}                -> remove()
 * - POST   /samples/extract              -> extractSample()
 * - POST   /profiles/analyze             -> analyze()
 * - GET    /profiles/analyses/{taskRun}  -> analysisStatus()
 * - POST   /profiles/{id}/dna-lab        -> runDnaLab()
 * - GET    /profiles/dna-lab/{taskRun}   -> dnaLabStatus()
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : payload/params/id + AbortSignal tùy chọn cho polling.
 * - OUTPUT: Promise trả trực tiếp phần `data` của BaseResponse.
 * =====================================================================
 */
import { $api } from '@/utils/api'

const BASE = '/v1/admin/writing-style'

export const writingStyleApi = {
  /* Lấy dna_blueprint, enums, sample_limits, lab_defaults và danh sách text_models. */
  options() {
    return $api(`${BASE}/options`)
  },

  /* Danh sách Writing Profile phân trang kèm bộ lọc & status_counts KPI. */
  list(params = {}, opts = {}) {
    return $api(`${BASE}/profiles`, {
      params,
      signal: opts.signal,
    })
  },

  /* Chi tiết 1 Writing Profile (kèm samples, categories, tags, effective_dna_json). */
  show(id, opts = {}) {
    return $api(`${BASE}/profiles/${id}`, {
      signal: opts.signal,
    })
  },

  /* Lưu hồ sơ Writing Profile mới (kèm samples, dna_json, overrides_json, taxonomy). */
  create(payload) {
    return $api(`${BASE}/profiles`, {
      method: 'POST',
      body: payload,
    })
  },

  /* Cập nhật hồ sơ, overrides_json và tự biên dịch lại compiled_system_prompt. */
  update(id, payload) {
    return $api(`${BASE}/profiles/${id}`, {
      method: 'PUT',
      body: payload,
    })
  },

  /* Xóa mềm hồ sơ Writing Profile. */
  remove(id) {
    return $api(`${BASE}/profiles/${id}`, {
      method: 'DELETE',
    })
  },

  /* Trích xuất văn bản sạch từ URL công khai (chống SSRF) hoặc tệp (.docx/.txt/.md). */
  extractSample(payload) {
    return $api(`${BASE}/samples/extract`, {
      method: 'POST',
      body: payload,
    })
  },

  /* Đẩy job giải mã 7 DNA văn phong lên queue ai-agent (202 Accepted). */
  analyze(payload) {
    return $api(`${BASE}/profiles/analyze`, {
      method: 'POST',
      body: payload,
    })
  },

  /* Poll tiến độ & kết quả giải mã 7 DNA từ SystemTaskRun. */
  analysisStatus(taskRunId, opts = {}) {
    return $api(`${BASE}/profiles/analyses/${taskRunId}`, {
      signal: opts.signal,
    })
  },

  /* Chạy Phòng thử Văn phong viết thử theo Brief qua writing_style.writer (202 Accepted). */
  runDnaLab(profileId, payload) {
    return $api(`${BASE}/profiles/${profileId}/dna-lab`, {
      method: 'POST',
      body: payload,
    })
  },

  /* Poll trạng thái, bài viết thử & trace gọi tool của Phòng thử Văn phong. */
  dnaLabStatus(taskRunId, opts = {}) {
    return $api(`${BASE}/profiles/dna-lab/${taskRunId}`, {
      signal: opts.signal,
    })
  },
}
