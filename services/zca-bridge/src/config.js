/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nạp và chuẩn hóa cấu hình môi trường cho `zca-bridge`.
 * =====================================================================
 *
 * Đọc file `.env` (nếu có) và trả về object cấu hình chuẩn cho HTTP server,
 * xác thực `X-Bridge-Secret`, ký HMAC Webhook về Laravel và giới hạn tốc độ gửi.
 *
 * CÁC HÀM EXPORT TRONG FILE:
 * - loadConfig(env): đọc và ép kiểu an toàn các biến môi trường.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : `process.env` hoặc map biến môi trường tùy chỉnh (dùng trong test).
 * - OUTPUT: Object cấu hình bất biến cho toàn bộ dịch vụ `zca-bridge`.
 * =====================================================================
 */
import 'dotenv/config'

/**
 * CHỨC NĂNG: Ép kiểu số nguyên dương kèm giá trị mặc định an toàn.
 * INPUT: raw (string|number|undefined), fallback (number), min (number).
 * OUTPUT: number.
 */
function parsePositiveInt(raw, fallback, min = 0) {
  const parsed = Number.parseInt(String(raw ?? ''), 10)
  if (Number.isNaN(parsed) || parsed < min)
    return fallback

  return parsed
}

/**
 * CHỨC NĂNG: Đọc toàn bộ biến môi trường thành object cấu hình chuẩn của `zca-bridge`.
 * INPUT: env (Record<string, string|undefined>).
 * OUTPUT: Config object.
 */
export function loadConfig(env = process.env) {
  const bridgeSecret = String(env.BRIDGE_SECRET || '').trim()
  const webhookHmacSecret = String(env.WEBHOOK_HMAC_SECRET || bridgeSecret).trim()
  const laravelBaseUrl = String(env.LARAVEL_BASE_URL || 'http://127.0.0.1:8000').trim().replace(/\/+$/, '')

  return Object.freeze({
    host: String(env.HOST || '127.0.0.1').trim(),
    port: parsePositiveInt(env.PORT, 3099, 1),
    bridgeSecret,
    webhookHmacSecret,
    laravelBaseUrl,
    sendMinDelayMs: parsePositiveInt(env.SEND_MIN_DELAY_MS, 1800, 0),
    sendMaxJitterMs: parsePositiveInt(env.SEND_MAX_JITTER_MS, 1200, 0),
    qrExpireSeconds: parsePositiveInt(env.QR_EXPIRE_SECONDS, 90, 15),
    selfListen: String(env.ZCA_SELF_LISTEN ?? 'true').toLowerCase() !== 'false',
    webhookTimeoutMs: parsePositiveInt(env.WEBHOOK_TIMEOUT_MS, 10000, 1000),
  })
}
