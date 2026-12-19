/**
 * =====================================================================
 * CHỨC NĂNG FILE: Trình quản lý vòng đời phiên Zalo Cá nhân (`ZaloSessionManager`).
 * =====================================================================
 *
 * Quản lý tập trung toàn bộ phiên `zca-js` trong RAM theo `channelCode`,
 * bảo đảm mỗi tài khoản Zalo chỉ giữ đúng 1 WebSocket listener tại một thời điểm:
 * - Khởi tạo đăng nhập QR (`loginQR`) và cập nhật trạng thái quét (`qr_pending` -> `qr_scanned` -> `connected`).
 * - Bàn giao thông tin phiên (`cookie`, `imei`, `user_agent`) một lần duy nhất cho Laravel mã hóa lưu DB.
 * - Phục hồi phiên (`restoreSession`) từ credentials đã lưu khi khởi động lại service.
 * - Gắn `api.listener` bắt tin nhắn 1-1 (`User`) & Nhóm (`Group`), thu hồi (`undo`), cảm xúc (`reaction`),
 *   báo ngắt kết nối (`session.disconnected`) và đẩy Webhook HMAC về Laravel.
 * - Gửi tin nhắn (text/ảnh/file) qua `ChannelSendRateLimiter`, gửi typing và tra cứu SĐT (`findUser`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - startQrLogin(channelCode, options): mở phiên quét QR mới và trả ảnh QR ngay.
 * - getSessionStatus(channelCode, opts): trả trạng thái hiện tại + bàn giao credentials 1 lần.
 * - restoreSession(channelCode, credentials, options): đăng nhập lại bằng cookie đã lưu.
 * - disconnectSession(channelCode): dừng listener và hủy QR đang chờ.
 * - sendMessage(channelCode, payload): gửi tin nhắn qua hàng đợi chống spam.
 * - sendTyping(channelCode, payload): gửi trạng thái đang soạn tin.
 * - findUser(channelCode, phoneNumber): tìm tài khoản Zalo theo SĐT.
 * - listSummary() / shutdownAll(): thống kê sức khỏe và tắt an toàn toàn bộ phiên.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `channelCode`, credentials, payload gửi tin từ HTTP server `server.js`.
 * - OUTPUT: Trạng thái phiên JSON & đẩy Webhook bất đồng bộ qua `WebhookClient`.
 * =====================================================================
 */
import path from 'node:path'
import { CloseReason, LoginQRCallbackEventType, ThreadType, Zalo } from 'zca-js'
import {
  buildDisconnectedPayload,
  normalizeMessageEvent,
  normalizeReactionEvent,
  normalizeTypingEvent,
  normalizeUndoEvent,
  sanitizePhoneNumber,
} from './webhookClient.js'

const MAX_ATTACHMENT_BYTES = 15 * 1024 * 1024
const PROFILE_CACHE_TTL_MS = 30 * 60 * 1000
const DEFAULT_INBOUND_TYPING_THROTTLE_MS = 1800
const DEFAULT_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'

export class BridgeError extends Error {
  /**
   * CHỨC NĂNG: Lỗi nghiệp vụ có kèm mã HTTP và mã lỗi chuẩn cho REST API Bridge.
   * INPUT: message (string), statusCode (number), errorCode (string).
   * OUTPUT: instance BridgeError.
   */
  constructor(message, statusCode = 400, errorCode = 'bridge_error') {
    super(message)
    this.name = 'BridgeError'
    this.statusCode = statusCode
    this.errorCode = errorCode
  }
}

/**
 * CHỨC NĂNG: Chuẩn hóa chuỗi ảnh QR sang dạng Data URL PNG (`data:image/png;base64,...`).
 * INPUT: rawImage (string|null). OUTPUT: string|null.
 */
function normalizeQrDataUrl(rawImage) {
  const val = String(rawImage || '').trim()
  if (!val)
    return null

  return val.startsWith('data:') ? val : `data:image/png;base64,${val}`
}

/**
 * CHỨC NĂNG: Tạo tên tệp hợp lệ có phần mở rộng cho `AttachmentSource` của `zca-js`.
 * INPUT: url (string), explicitName (string|undefined), contentType (string|null).
 * OUTPUT: string (`name.ext`).
 */
function resolveAttachmentFilename(url, explicitName, contentType) {
  const candidate = String(explicitName || '').trim()
  if (candidate && candidate.includes('.'))
    return candidate.replace(/[^\w.-]+/g, '_')

  try {
    const pathname = new URL(url).pathname
    const base = path.basename(pathname)
    if (base && base.includes('.'))
      return base.replace(/[^\w.-]+/g, '_')
  } catch {
    // Bỏ qua nếu URL không parse được basename
  }

  const mime = String(contentType || '').toLowerCase()
  const ext = mime.includes('png')
    ? 'png'
    : (mime.includes('webp')
        ? 'webp'
        : (mime.includes('gif')
            ? 'gif'
            : (mime.includes('pdf') ? 'pdf' : 'jpg')))

  return `attachment_${Date.now()}.${ext}`
}

/**
 * CHỨC NĂNG: Chuẩn hóa danh sách `@mention` gửi đi trong Nhóm Zalo theo độ dài UTF-16 của JS.
 * INPUT: text (string), rawMentions (Array|undefined), isGroup (boolean).
 * OUTPUT: Array<{ uid: string, pos: number, len: number }>.
 */
function normalizeOutgoingMentions(text, rawMentions, isGroup) {
  if (!isGroup || !text || !Array.isArray(rawMentions) || rawMentions.length === 0)
    return []

  const normalized = []
  let totalLen = 0

  for (const item of rawMentions) {
    const uid = String(item?.uid || '').trim()
    if (!uid)
      continue

    const mentionText = typeof item?.mention_text === 'string' ? item.mention_text : ''
    let pos = Number.isInteger(item?.pos) ? item.pos : -1
    let len = Number.isInteger(item?.len) ? item.len : 0

    if (mentionText) {
      if (pos < 0 || text.slice(pos, pos + mentionText.length) !== mentionText) {
        pos = text.indexOf(mentionText)
      }
      len = pos >= 0 ? mentionText.length : 0
    }

    if (pos < 0 || len <= 0 || pos + len > text.length)
      continue
    if (totalLen + len > text.length)
      break

    totalLen += len
    normalized.push({ uid, pos, len })
  }

  return normalized
}

/**
 * CHỨC NĂNG: Chuẩn hóa đối tượng `quote` gửi sang `zca-js` (`api.sendMessage({ msg, quote })`).
 * Loại bỏ các trường thiếu dữ liệu bắt buộc hoặc loại tin `zca-js` không hỗ trợ quote (`group.poll`, `webchat` phi-chuỗi).
 * INPUT: rawQuote (Object|null|undefined).
 * OUTPUT: Object|null.
 */
function normalizeOutgoingQuote(rawQuote) {
  if (!rawQuote || typeof rawQuote !== 'object')
    return null

  const uidFrom = String(rawQuote.uidFrom || '').trim()
  const msgId = String(rawQuote.msgId || '').trim()
  const cliMsgId = String(rawQuote.cliMsgId || '').trim()
  const msgType = String(rawQuote.msgType || 'webchat').trim()
  const ts = String(rawQuote.ts || '').trim()
  const content = rawQuote.content

  if (!uidFrom || !msgId || !cliMsgId || !ts)
    return null
  if (msgType === 'group.poll')
    return null
  if (msgType === 'webchat' && typeof content !== 'string')
    return null

  const ttlNum = Number(rawQuote.ttl)

  return {
    uidFrom,
    msgId,
    cliMsgId,
    msgType,
    ts,
    content: content !== undefined && content !== null ? content : '',
    ttl: Number.isFinite(ttlNum) && ttlNum >= 0 ? ttlNum : 0,
  }
}

export class ZaloSessionManager {
  /**
   * CHỨC NĂNG: Khởi tạo trình quản lý phiên Zalo với DI hỗ trợ kiểm thử độc lập.
   * INPUT: opts ({ config, webhookClient, rateLimiter, createZaloClient, fetchFn, logger }).
   * OUTPUT: instance ZaloSessionManager.
   */
  constructor({
    config,
    webhookClient,
    rateLimiter,
    createZaloClient = null,
    fetchFn = globalThis.fetch,
    logger = console,
    inboundTypingThrottleMs = DEFAULT_INBOUND_TYPING_THROTTLE_MS,
  }) {
    this.config = config
    this.webhookClient = webhookClient
    this.rateLimiter = rateLimiter
    this.createZaloClient = createZaloClient || (() => new Zalo({
      selfListen: this.config.selfListen,
      checkUpdate: false,
      logging: false,
    }))
    this.fetchFn = fetchFn
    this.logger = logger
    this.inboundTypingThrottleMs = Math.max(0, Number(inboundTypingThrottleMs) || 0)
    this.sessions = new Map()
    this.stickerDetailCache = new Map()
    this.typingKeepalives = new Map()
    this.inboundTypingThrottle = new Map()
  }

  /**
   * CHỨC NĂNG: Dừng bộ giữ nhịp `typing_on` cho 1 `thread_id` hoặc toàn bộ kênh.
   * INPUT: channelCode (string), threadId (?string). OUTPUT: void.
   */
  stopTypingKeepalive(channelCode, threadId = null) {
    const code = String(channelCode || '').trim()
    if (!code)
      return

    if (threadId !== null && String(threadId).trim() !== '') {
      const key = `${code}:${String(threadId).trim()}`
      const entry = this.typingKeepalives.get(key)
      if (entry) {
        clearInterval(entry.intervalTimer)
        clearTimeout(entry.ttlTimer)
        this.typingKeepalives.delete(key)
      }
      return
    }

    const prefix = `${code}:`
    for (const [key, entry] of this.typingKeepalives.entries()) {
      if (key.startsWith(prefix)) {
        clearInterval(entry.intervalTimer)
        clearTimeout(entry.ttlTimer)
        this.typingKeepalives.delete(key)
      }
    }
  }

  /**
   * CHỨC NĂNG: Khởi động vòng lặp giữ trạng thái đang soạn tin cho tới khi gửi tin hoặc hết TTL.
   * INPUT: channelCode (string), threadId (string), threadType (ThreadType), opts ({ intervalMs?, ttlMs? }).
   * OUTPUT: void.
   */
  startTypingKeepalive(channelCode, threadId, threadType, { intervalMs = 3500, ttlMs = 45000 } = {}) {
    const code = String(channelCode || '').trim()
    const tid = String(threadId || '').trim()
    if (!code || !tid)
      return

    this.stopTypingKeepalive(code, tid)

    const safeInterval = Math.min(15000, Math.max(50, Number(intervalMs) || 3500))
    const safeTtl = Math.min(90000, Math.max(100, Number(ttlMs) || 45000))
    const key = `${code}:${tid}`

    const intervalTimer = setInterval(() => {
      const record = this.sessions.get(code)
      if (!record || record.state !== 'connected' || !record.api) {
        this.stopTypingKeepalive(code, tid)
        return
      }

      Promise.resolve(record.api.sendTypingEvent(tid, threadType)).catch(() => {
        // Best-effort: lỗi typing tạm thời không làm gián đoạn phiên Zalo.
      })
    }, safeInterval)
    intervalTimer.unref?.()

    const ttlTimer = setTimeout(() => {
      this.stopTypingKeepalive(code, tid)
    }, safeTtl)
    ttlTimer.unref?.()

    this.typingKeepalives.set(key, { intervalTimer, ttlTimer })
  }

  /**
   * CHỨC NĂNG: Lấy hoặc khởi tạo bản ghi trạng thái phiên cho `channelCode`.
   * INPUT: channelCode (string). OUTPUT: SessionRecord.
   */
  getOrCreateRecord(channelCode) {
    const code = String(channelCode || '').trim()
    if (!code)
      throw new BridgeError('Thiếu mã kênh channelCode.', 400, 'missing_channel_code')

    let record = this.sessions.get(code)
    if (!record) {
      record = {
        channelCode: code,
        state: 'disconnected',
        api: null,
        ownUid: null,
        displayName: null,
        avatarUrl: null,
        qrBase64: null,
        qrToken: null,
        qrExpiresAt: null,
        scannedProfile: null,
        pendingCredentials: null,
        abortQr: null,
        webhookUrl: null,
        webhookSecret: null,
        lastError: null,
        connectedAt: null,
        manualStop: false,
        runtimeToken: null,
        groupInfoCache: new Map(),
        userProfileCache: new Map(),
      }
      this.sessions.set(code, record)
    }

    return record
  }

  /**
   * CHỨC NĂNG: Dừng an toàn QR đang chờ và WebSocket listener hiện tại của một kênh.
   * INPUT: record (SessionRecord). OUTPUT: void.
   */
  stopRuntime(record) {
    record.manualStop = true
    record.runtimeToken = null

    if (typeof record.abortQr === 'function') {
      try {
        record.abortQr()
      } catch {
        // Bỏ qua lỗi khi abort QR đã đóng
      }
      record.abortQr = null
    }

    if (record.api?.listener) {
      try {
        record.api.listener.stop()
      } catch {
        // Bỏ qua lỗi khi listener đã dừng
      }
    }

    record.api = null
    this.stopTypingKeepalive(record.channelCode)
    const throttlePrefix = `${record.channelCode}:`
    for (const key of this.inboundTypingThrottle.keys()) {
      if (key.startsWith(throttlePrefix))
        this.inboundTypingThrottle.delete(key)
    }
    this.rateLimiter.clear(record.channelCode)
  }

  /**
   * CHỨC NĂNG: Khởi chạy đăng nhập QR (`zalo.loginQR`) và trả ngay ảnh QR PNG base64 cho Admin UI.
   * INPUT: channelCode (string), options ({ userAgent?, webhookUrl?, webhookSecret? }).
   * OUTPUT: Promise<Object> gồm `{ ok, channel_code, state, qr_base64, qr_token, expires_in, qr_expires_at }`.
   */
  async startQrLogin(channelCode, options = {}) {
    const record = this.getOrCreateRecord(channelCode)
    this.stopRuntime(record)

    const qrGenToken = Symbol('qr')
    record.manualStop = false
    record.runtimeToken = qrGenToken
    record.state = 'qr_starting'
    record.qrBase64 = null
    record.qrToken = null
    record.qrExpiresAt = null
    record.scannedProfile = null
    record.pendingCredentials = null
    record.lastError = null
    record.webhookUrl = options.webhookUrl || record.webhookUrl || null
    record.webhookSecret = options.webhookSecret || record.webhookSecret || null

    const zalo = this.createZaloClient()
    const userAgent = String(options.userAgent || DEFAULT_USER_AGENT)

    let resolveQrReady
    let rejectQrReady
    let qrSettled = false

    const qrReadyPromise = new Promise((resolve, reject) => {
      resolveQrReady = resolve
      rejectQrReady = reject
    })

    const qrTimeout = setTimeout(() => {
      if (!qrSettled) {
        qrSettled = true
        rejectQrReady(new BridgeError('Quá thời gian chờ tạo mã QR từ Zalo.', 504, 'qr_generation_timeout'))
      }
    }, 20000)

    const loginPromise = zalo.loginQR({ userAgent, language: 'vi' }, event => {
      if (!event || record.runtimeToken !== qrGenToken)
        return

      switch (event.type) {
        case LoginQRCallbackEventType.QRCodeGenerated: {
          record.state = 'qr_pending'
          record.qrBase64 = normalizeQrDataUrl(event.data?.image)
          record.qrToken = event.data?.token || null
          record.qrExpiresAt = new Date(Date.now() + this.config.qrExpireSeconds * 1000).toISOString()
          record.abortQr = typeof event.actions?.abort === 'function' ? () => event.actions.abort() : null

          if (!qrSettled) {
            qrSettled = true
            clearTimeout(qrTimeout)
            resolveQrReady({
              ok: true,
              channel_code: record.channelCode,
              state: record.state,
              qr_base64: record.qrBase64,
              qr_token: record.qrToken,
              expires_in: this.config.qrExpireSeconds,
              qr_expires_at: record.qrExpiresAt,
            })
          }
          break
        }

        case LoginQRCallbackEventType.QRCodeScanned: {
          record.state = 'qr_scanned'
          record.scannedProfile = {
            display_name: event.data?.display_name || null,
            avatar_url: event.data?.avatar || null,
          }
          break
        }

        case LoginQRCallbackEventType.QRCodeExpired: {
          record.state = 'qr_expired'
          record.qrBase64 = null
          record.abortQr = null
          break
        }

        case LoginQRCallbackEventType.QRCodeDeclined: {
          record.state = 'qr_declined'
          record.qrBase64 = null
          record.abortQr = null
          break
        }

        case LoginQRCallbackEventType.GotLoginInfo: {
          record.pendingCredentials = {
            cookie: event.data?.cookie || [],
            imei: String(event.data?.imei || ''),
            user_agent: String(event.data?.userAgent || userAgent),
          }
          break
        }

        default:
          break
      }
    })

    // Vòng đời nền hoàn tất sau khi người dùng bấm Xác nhận trên điện thoại
    loginPromise
      .then(async api => {
        if (record.manualStop || record.runtimeToken !== qrGenToken) {
          try {
            api?.listener?.stop()
          } catch {
            // Bỏ qua
          }
          return
        }

        await this.activateConnectedApi(record, api)
      })
      .catch(err => {
        const message = err?.message || String(err)
        if (!qrSettled) {
          qrSettled = true
          clearTimeout(qrTimeout)
          if (record.runtimeToken === qrGenToken) {
            record.lastError = message
            if (record.state !== 'qr_expired' && record.state !== 'qr_declined')
              record.state = 'disconnected'
          }
          this.logger.warn?.(`[zca-bridge] Tạo QR thất bại (${record.channelCode}): ${message}`)
          rejectQrReady(new BridgeError(`Không khởi tạo được QR Zalo: ${message}`, 502, 'qr_login_failed'))
          return
        }

        if (record.runtimeToken !== qrGenToken || record.manualStop)
          return

        record.lastError = message
        if (record.state !== 'qr_expired' && record.state !== 'qr_declined')
          record.state = 'disconnected'

        this.logger.warn?.(`[zca-bridge] Phiên QR (${record.channelCode}) kết thúc lỗi: ${message}`)
      })

    return qrReadyPromise
  }

  /**
   * CHỨC NĂNG: Đăng nhập lại phiên Zalo bằng `cookie + imei + user_agent` đã mã hóa lưu tại Laravel.
   * INPUT: channelCode (string), credentials ({ cookie, imei, user_agent|userAgent }), options ({ webhookUrl?, webhookSecret? }).
   * OUTPUT: Promise<Object> thông tin phiên đã kết nối.
   */
  async restoreSession(channelCode, credentials, options = {}) {
    const cookie = credentials?.cookie
    const imei = String(credentials?.imei || '').trim()
    const userAgent = String(credentials?.user_agent || credentials?.userAgent || '').trim()

    if (!cookie || !imei || !userAgent)
      throw new BridgeError('Thiếu credentials bắt buộc (cookie, imei, user_agent).', 400, 'invalid_credentials')

    const record = this.getOrCreateRecord(channelCode)
    this.stopRuntime(record)

    const restoreToken = Symbol('restore')
    record.manualStop = false
    record.runtimeToken = restoreToken
    record.state = 'restoring'
    record.lastError = null
    record.webhookUrl = options.webhookUrl || record.webhookUrl || null
    record.webhookSecret = options.webhookSecret || record.webhookSecret || null
    this.logger.info?.(`[zca-bridge] Bắt đầu khôi phục phiên (${record.channelCode})...`)

    try {
      const zalo = this.createZaloClient()
      const api = await zalo.login({ cookie, imei, userAgent })
      if (record.runtimeToken !== restoreToken) {
        try {
          api?.listener?.stop()
        } catch {
          // Bỏ qua nếu phiên đã bị thay thế
        }
        throw new BridgeError('Phiên khôi phục đã bị thay thế bởi thao tác mới.', 409, 'restore_superseded')
      }
      await this.activateConnectedApi(record, api)

      return {
        ok: true,
        ...this.formatStatus(record, false),
      }
    } catch (err) {
      if (err instanceof BridgeError)
        throw err

      const message = err?.message || String(err)
      if (record.runtimeToken === restoreToken) {
        record.state = 'disconnected'
        record.lastError = message
      }
      this.logger.warn?.(`[zca-bridge] Khôi phục phiên thất bại (${record.channelCode}): ${message}`)
      throw new BridgeError(`Khôi phục phiên Zalo thất bại: ${message}`, 502, 'restore_failed')
    }
  }

  /**
   * CHỨC NĂNG: Kích hoạt đối tượng `api` sau khi login thành công, nạp profile và khởi chạy WebSocket listener.
   * INPUT: record (SessionRecord), api (Zalo API instance).
   * OUTPUT: Promise<void>.
   */
  async activateConnectedApi(record, api) {
    record.api = api
    record.abortQr = null
    record.qrBase64 = null
    record.qrExpiresAt = null
    record.lastError = null
    record.ownUid = typeof api.getOwnId === 'function' ? String(api.getOwnId() || '') : null

    if (typeof api.fetchAccountInfo === 'function') {
      try {
        const info = await api.fetchAccountInfo()
        const profile = info?.profile || info || {}
        record.displayName = profile.displayName || profile.zaloName || record.scannedProfile?.display_name || record.displayName
        record.avatarUrl = profile.avatar || record.scannedProfile?.avatar_url || record.avatarUrl
      } catch (err) {
        this.logger.warn?.(`[zca-bridge] Không đọc được accountInfo (${record.channelCode}): ${err?.message || err}`)
        if (record.scannedProfile) {
          record.displayName = record.scannedProfile.display_name || record.displayName
          record.avatarUrl = record.scannedProfile.avatar_url || record.avatarUrl
        }
      }
    }

    this.attachListeners(record, api)
    api.listener.start({ retryOnClose: true })

    record.state = 'connected'
    record.connectedAt = new Date().toISOString()
    this.logger.info?.(`[zca-bridge] Đã kết nối Zalo cá nhân (${record.channelCode}) UID=${record.ownUid}`)
  }

  /**
   * CHỨC NĂNG: Gắn toàn bộ sự kiện real-time của `api.listener` để đẩy Webhook về Laravel.
   * INPUT: record (SessionRecord), api (Zalo API instance).
   * OUTPUT: void.
   */
  attachListeners(record, api) {
    const listener = api.listener
    if (!listener)
      return

    const webhookOpts = () => ({
      webhookUrl: record.webhookUrl || undefined,
      hmacSecret: record.webhookSecret || undefined,
    })

    listener.on('message', async message => {
      try {
        const isGroup = message?.type === ThreadType.Group || message?.type === 1
        const threadId = String(message?.threadId || (isGroup ? message?.data?.idTo : message?.data?.uidFrom) || '').trim()
        const senderUid = String(message?.data?.uidFrom || (message?.isSelf ? (record.ownUid || '') : threadId)).trim()

        let threadName = null
        let threadAvatar = null
        let senderAvatar = null

        if (isGroup) {
          const [groupInfo, senderProfile] = await Promise.all([
            this.resolveGroupInfo(record, threadId),
            senderUid ? this.resolveUserProfile(record, senderUid) : Promise.resolve(null),
          ])
          threadName = groupInfo?.name || null
          threadAvatar = groupInfo?.avatar || null
          senderAvatar = senderProfile?.avatar || (message?.isSelf ? (record.avatarUrl || null) : null)
        } else if (message?.isSelf) {
          const peerProfile = threadId ? await this.resolveUserProfile(record, threadId) : null
          threadName = peerProfile?.name || null
          threadAvatar = peerProfile?.avatar || null
          senderAvatar = record.avatarUrl || null
        } else {
          const targetUid = senderUid || threadId
          const senderProfile = targetUid ? await this.resolveUserProfile(record, targetUid) : null
          threadName = senderProfile?.name || null
          threadAvatar = senderProfile?.avatar || null
          senderAvatar = senderProfile?.avatar || null
        }

        const payload = normalizeMessageEvent(message, {
          threadName,
          threadAvatar,
          senderAvatar,
          ownUid: record.ownUid,
        })

        if (payload.message_type === 'sticker' && Array.isArray(payload.attachments) && payload.attachments[0]?.sticker_id) {
          const stickerAtt = payload.attachments[0]
          if (!stickerAtt.url || !stickerAtt.sprite_url) {
            const detail = await this.resolveStickerDetail(record, stickerAtt.sticker_id)
            if (detail) {
              if (detail.url)
                stickerAtt.url = detail.url
              if (detail.thumb)
                stickerAtt.thumb = detail.thumb
              if (detail.webp_url)
                stickerAtt.webp_url = detail.webp_url
              if (detail.sprite_url)
                stickerAtt.sprite_url = detail.sprite_url
              if (detail.total_frames)
                stickerAtt.total_frames = detail.total_frames
              if (detail.duration)
                stickerAtt.duration = detail.duration
              if (detail.text && !stickerAtt.title)
                stickerAtt.title = detail.text
            }
          }
        }

        // Nếu danh thiếp Zalo chưa kèm sẵn SĐT trong params/description, thử fallback lấy phoneNumber từ getUserInfo(uid).
        if (payload.message_type === 'contact_card' && Array.isArray(payload.attachments) && payload.attachments[0] && !payload.attachments[0].phone) {
          const cardAtt = payload.attachments[0]
          const sameAsSender = Boolean(
            cardAtt.title
            && payload.sender_name
            && cardAtt.title.trim() === payload.sender_name.trim(),
          )
          const cardUid = String(cardAtt.contact_uid || (sameAsSender ? payload.sender_uid : '') || '').trim()
          if (cardUid) {
            const cardProfile = await this.resolveUserProfile(record, cardUid)
            if (cardProfile?.phone) {
              cardAtt.phone = cardProfile.phone
            }
          }
        }

        await this.webhookClient.dispatch(record.channelCode, payload, webhookOpts())
      } catch (err) {
        this.logger.error?.(`[zca-bridge] Lỗi xử lý message (${record.channelCode}): ${err?.message || err}`)
      }
    })

    listener.on('typing', async typing => {
      try {
        if (!typing || typing.isSelf)
          return

        const data = typing.data || {}
        const isGroup = typing.type === ThreadType.Group || typing.type === 1 || Boolean(data.gid)
        const threadId = String(typing.threadId || (isGroup ? data.gid : data.uid) || '').trim()
        const senderUid = String(data.uid || '').trim()

        if (!threadId || (record.ownUid && senderUid && senderUid === record.ownUid))
          return

        const throttleKey = `${record.channelCode}:${threadId}:${senderUid || 'peer'}`
        const nowMs = Date.now()
        const lastSentMs = this.inboundTypingThrottle.get(throttleKey) || 0
        if (this.inboundTypingThrottleMs > 0 && nowMs - lastSentMs < this.inboundTypingThrottleMs)
          return

        this.inboundTypingThrottle.set(throttleKey, nowMs)
        if (this.inboundTypingThrottle.size > 500) {
          const expireBefore = nowMs - Math.max(this.inboundTypingThrottleMs * 2, 10000)
          for (const [k, ts] of this.inboundTypingThrottle.entries()) {
            if (ts < expireBefore)
              this.inboundTypingThrottle.delete(k)
          }
        }

        let senderName = null
        if (senderUid) {
          const profile = await this.resolveUserProfile(record, senderUid).catch(() => null)
          senderName = profile?.name || null
        }

        const payload = normalizeTypingEvent(typing, {
          senderName,
          ownUid: record.ownUid,
        })

        if (payload.is_self)
          return

        await this.webhookClient.dispatch(record.channelCode, payload, webhookOpts())
      } catch (err) {
        this.logger.error?.(`[zca-bridge] Lỗi xử lý typing (${record.channelCode}): ${err?.message || err}`)
      }
    })

    listener.on('undo', async undo => {
      try {
        const payload = normalizeUndoEvent(undo)
        await this.webhookClient.dispatch(record.channelCode, payload, webhookOpts())
      } catch (err) {
        this.logger.error?.(`[zca-bridge] Lỗi xử lý undo (${record.channelCode}): ${err?.message || err}`)
      }
    })

    listener.on('reaction', async reaction => {
      try {
        const payload = normalizeReactionEvent(reaction)
        await this.webhookClient.dispatch(record.channelCode, payload, webhookOpts())
      } catch (err) {
        this.logger.error?.(`[zca-bridge] Lỗi xử lý reaction (${record.channelCode}): ${err?.message || err}`)
      }
    })

    listener.on('connected', () => {
      record.state = 'connected'
      record.lastError = null
      this.logger.info?.(`[zca-bridge] WebSocket listener connected (${record.channelCode}) UID=${record.ownUid || ''}`)
    })

    listener.on('disconnected', (code, reason) => {
      if (record.manualStop)
        return

      record.lastError = `Disconnected (${code}): ${reason || ''}`.trim()
      this.logger.warn?.(`[zca-bridge] WebSocket listener disconnected (${record.channelCode}) code=${code} reason=${reason || 'none'}`)
      if (code === CloseReason.DuplicateConnection || code === CloseReason.KickConnection) {
        record.state = 'disconnected'
        this.webhookClient.dispatch(
          record.channelCode,
          buildDisconnectedPayload(code, reason),
          webhookOpts(),
        ).catch(() => {})
      }
    })

    listener.on('closed', (code, reason) => {
      if (record.manualStop)
        return

      record.state = 'disconnected'
      record.lastError = `Closed (${code}): ${reason || ''}`.trim()
      this.logger.warn?.(`[zca-bridge] WebSocket listener closed (${record.channelCode}) code=${code} reason=${reason || 'none'}`)
      this.webhookClient.dispatch(
        record.channelCode,
        buildDisconnectedPayload(code, reason),
        webhookOpts(),
      ).catch(() => {})
    })

    listener.on('error', err => {
      record.lastError = err?.message || String(err)
      this.logger.warn?.(`[zca-bridge] Lỗi listener (${record.channelCode}): ${record.lastError}`)
    })
  }

  /**
   * CHỨC NĂNG: Tra cứu & cache thông tin nhóm Zalo (`getGroupInfo`: tên + avatar + thành viên) trong 30 phút.
   * INPUT: record (SessionRecord), groupId (string).
   * OUTPUT: Promise<{ name: string|null, avatar: string|null }|null>.
   */
  async resolveGroupInfo(record, groupId) {
    const cleanId = String(groupId || '').trim()
    if (!cleanId || typeof record.api?.getGroupInfo !== 'function')
      return null

    const cached = record.groupInfoCache.get(cleanId)
    if (cached && cached.expiresAt > Date.now())
      return { name: cached.name, avatar: cached.avatar }

    try {
      const res = await record.api.getGroupInfo(cleanId)
      const info = res?.gridInfoMap?.[cleanId] || Object.values(res?.gridInfoMap || {})[0] || null
      if (!info)
        return null

      const name = String(info?.name || '').trim() || null
      const avatar = String(info?.fullAvt || info?.avt || info?.avatar || '').trim() || null

      if (Array.isArray(info?.currentMems)) {
        const expiresAt = Date.now() + PROFILE_CACHE_TTL_MS
        for (const mem of info.currentMems) {
          const memUid = String(mem?.id || '').trim()
          const memAvatar = String(mem?.avatar || '').trim() || null
          const memName = String(mem?.dName || mem?.zaloName || '').trim() || null
          if (memUid && (memAvatar || memName))
            record.userProfileCache.set(memUid, { name: memName, avatar: memAvatar, expiresAt })
        }
      }

      if (name || avatar) {
        record.groupInfoCache.set(cleanId, {
          name,
          avatar,
          expiresAt: Date.now() + PROFILE_CACHE_TTL_MS,
        })
      }

      return { name, avatar }
    } catch {
      return null
    }
  }

  /**
   * CHỨC NĂNG: Tra cứu & cache tên nhóm Zalo (wrapper giữ tương thích cho `resolveGroupInfo`).
   * INPUT: record (SessionRecord), groupId (string). OUTPUT: Promise<string|null>.
   */
  async resolveGroupName(record, groupId) {
    const info = await this.resolveGroupInfo(record, groupId)

    return info?.name || null
  }

  /**
   * CHỨC NĂNG: Tra cứu & cache tên + avatar người dùng Zalo theo UID (`getUserInfo`, fallback `getAvatarUrlProfile`).
   * INPUT: record (SessionRecord), userId (string).
   * OUTPUT: Promise<{ name: string|null, avatar: string|null }|null>.
   */
  async resolveUserProfile(record, userId) {
    const cleanUid = String(userId || '').trim()
    if (!cleanUid)
      return null

    const cached = record.userProfileCache.get(cleanUid)
    if (cached && cached.expiresAt > Date.now())
      return { name: cached.name, avatar: cached.avatar, phone: cached.phone ?? null }

    let name = null
    let avatar = null
    let phone = null

    if (typeof record.api?.getUserInfo === 'function') {
      try {
        const res = await record.api.getUserInfo(cleanUid)
        const profile = res?.changed_profiles?.[cleanUid]
          || res?.changed_profiles?.[`${cleanUid}_0`]
          || res?.unchanged_profiles?.[cleanUid]
          || res?.unchanged_profiles?.[`${cleanUid}_0`]
          || Object.values(res?.changed_profiles || {})[0]
          || Object.values(res?.unchanged_profiles || {})[0]
          || null

        if (profile && typeof profile === 'object') {
          name = String(profile.displayName || profile.zaloName || '').trim() || null
          avatar = String(profile.avatar || '').trim() || null
          phone = sanitizePhoneNumber(profile.phoneNumber ?? profile.phone ?? null)
        }
      } catch {
        // Bỏ qua lỗi getUserInfo để không chặn webhook tin nhắn
      }
    }

    if (!avatar && typeof record.api?.getAvatarUrlProfile === 'function') {
      try {
        const avRes = await record.api.getAvatarUrlProfile(cleanUid)
        const candidate = avRes?.avatar || avRes?.[cleanUid]?.avatar || ''
        avatar = String(candidate).trim() || null
      } catch {
        // Bỏ qua lỗi fallback avatar
      }
    }

    if (!name && !avatar && !phone)
      return null

    const entry = { name, avatar, phone, expiresAt: Date.now() + PROFILE_CACHE_TTL_MS }
    record.userProfileCache.set(cleanUid, entry)

    return { name, avatar, phone }
  }

  /**
   * CHỨC NĂNG: Tra cứu & cache chi tiết Sticker Zalo (WebP động / Sprite chuyển động / URL tĩnh) theo `sticker_id`.
   * INPUT: record (SessionRecord), stickerId (string|number).
   * OUTPUT: Promise<{ id: string, url: string|null, thumb: string|null, webp_url: string|null, sprite_url: string|null, total_frames: number|null, duration: number|null, text: string|null }|null>.
   */
  async resolveStickerDetail(record, stickerId) {
    const cleanId = String(stickerId || '').trim()
    if (!cleanId)
      return null

    const cached = this.stickerDetailCache.get(cleanId)
    if (cached && cached.expiresAt > Date.now())
      return cached.data

    if (typeof record.api?.getStickersDetail !== 'function')
      return null

    try {
      const numericId = Number(cleanId)
      const queryId = Number.isFinite(numericId) && numericId > 0 ? numericId : cleanId
      const list = await record.api.getStickersDetail([queryId])
      const detail = Array.isArray(list) ? (list[0] || null) : list
      if (!detail || typeof detail !== 'object')
        return null

      const webpUrl = String(detail.stickerWebpUrl || '').trim() || null
      const spriteUrl = String(detail.stickerSpriteUrl || '').trim() || null
      const staticUrl = String(detail.stickerUrl || '').trim() || null
      const totalFrames = Number(detail.totalFrames || 0)
      const duration = Number(detail.duration || 0)
      const text = String(detail.text || '').trim() || null

      const data = {
        id: cleanId,
        url: webpUrl || staticUrl || spriteUrl || null,
        thumb: staticUrl || webpUrl || null,
        webp_url: webpUrl,
        sprite_url: spriteUrl,
        total_frames: Number.isFinite(totalFrames) && totalFrames > 0 ? totalFrames : null,
        duration: Number.isFinite(duration) && duration > 0 ? duration : null,
        text,
      }

      if (!data.url && !data.sprite_url)
        return null

      this.stickerDetailCache.set(cleanId, {
        data,
        expiresAt: Date.now() + 24 * 60 * 60 * 1000,
      })

      return data
    } catch {
      return null
    }
  }

  /**
   * CHỨC NĂNG: Endpoint `/sticker-detail` tra cứu thông tin sticker Zalo từ phiên đang kết nối.
   * INPUT: channelCode (string), stickerId (string|number).
   * OUTPUT: Promise<{ ok: true, sticker: Object|null }>.
   */
  async getStickerDetail(channelCode, stickerId) {
    this.requireConnectedApi(channelCode)
    const record = this.sessions.get(String(channelCode || '').trim())
    const cleanId = String(stickerId || '').trim()
    if (!cleanId)
      throw new BridgeError('Thiếu sticker_id để tra cứu sticker Zalo.', 400, 'missing_sticker_id')

    const sticker = await this.resolveStickerDetail(record, cleanId)

    return {
      ok: true,
      sticker,
    }
  }

  /**
   * CHỨC NĂNG: Ngắt kết nối phiên Zalo hiện tại và giải phóng listener.
   * INPUT: channelCode (string). OUTPUT: Object trạng thái sau khi ngắt.
   */
  disconnectSession(channelCode) {
    const code = String(channelCode || '').trim()
    const record = this.sessions.get(code)
    if (!record) {
      return {
        ok: true,
        channel_code: code,
        state: 'disconnected',
      }
    }

    this.stopRuntime(record)
    record.state = 'disconnected'
    record.qrBase64 = null
    record.pendingCredentials = null
    this.logger.info?.(`[zca-bridge] Đã ngắt phiên thủ công (${record.channelCode})`)

    return {
      ok: true,
      channel_code: record.channelCode,
      state: record.state,
    }
  }

  /**
   * CHỨC NĂNG: Lấy trạng thái phiên hiện tại (tùy chọn lấy & xóa `credentials` 1 lần sau khi quét QR xong).
   * INPUT: channelCode (string), opts ({ consumeCredentials?: boolean }).
   * OUTPUT: Object trạng thái JSON.
   */
  getSessionStatus(channelCode, { consumeCredentials = false } = {}) {
    const code = String(channelCode || '').trim()
    const record = this.sessions.get(code)
    if (!record) {
      return {
        channel_code: code,
        state: 'disconnected',
        own_uid: null,
        display_name: null,
        avatar_url: null,
        qr_base64: null,
        qr_expires_at: null,
        scanned_profile: null,
        connected_at: null,
        last_error: null,
      }
    }

    return this.formatStatus(record, consumeCredentials)
  }

  /**
   * CHỨC NĂNG: Chuẩn hóa dữ liệu trạng thái trả về cho API `/sessions/:code/status`.
   * INPUT: record (SessionRecord), consumeCredentials (boolean).
   * OUTPUT: Object JSON.
   */
  formatStatus(record, consumeCredentials = false) {
    const payload = {
      channel_code: record.channelCode,
      state: record.state,
      own_uid: record.ownUid,
      display_name: record.displayName,
      avatar_url: record.avatarUrl,
      qr_base64: record.state === 'qr_pending' ? record.qrBase64 : null,
      qr_expires_at: record.state === 'qr_pending' ? record.qrExpiresAt : null,
      scanned_profile: record.state === 'qr_scanned' ? record.scannedProfile : null,
      connected_at: record.connectedAt,
      last_error: record.lastError,
    }

    if (consumeCredentials && record.state === 'connected' && record.pendingCredentials) {
      payload.credentials = record.pendingCredentials
      record.pendingCredentials = null
    }

    return payload
  }

  /**
   * CHỨC NĂNG: Lấy `api` đang hoạt động của một kênh; ném `BridgeError(409)` nếu phiên chưa kết nối.
   * INPUT: channelCode (string). OUTPUT: Zalo API instance.
   */
  requireConnectedApi(channelCode) {
    const record = this.sessions.get(String(channelCode || '').trim())
    if (!record || record.state !== 'connected' || !record.api)
      throw new BridgeError(`Kênh '${channelCode}' chưa kết nối phiên Zalo cá nhân.`, 409, 'session_not_connected')

    return record.api
  }

  /**
   * CHỨC NĂNG: Tải đính kèm từ URL HTTP/HTTPS về Buffer để truyền vào `api.sendMessage`.
   * INPUT: attachments (Array<{ url: string, filename?: string }>).
   * OUTPUT: Promise<Array<AttachmentSource>>.
   */
  async prepareAttachmentBuffers(attachments) {
    if (!Array.isArray(attachments) || attachments.length === 0)
      return []

    const prepared = []
    for (const item of attachments) {
      const url = String(item?.url || '').trim()
      if (!url || !/^https?:\/\//i.test(url))
        throw new BridgeError('URL tệp đính kèm không hợp lệ (chỉ chấp nhận http/https).', 400, 'invalid_attachment_url')

      const controller = new AbortController()
      const timer = setTimeout(() => controller.abort(), 15000)

      try {
        const res = await this.fetchFn(url, { signal: controller.signal })
        if (!res.ok)
          throw new BridgeError(`Không tải được tệp đính kèm (HTTP ${res.status}).`, 502, 'attachment_download_failed')

        const arrayBuffer = await res.arrayBuffer()
        const buffer = Buffer.from(arrayBuffer)
        if (buffer.length === 0 || buffer.length > MAX_ATTACHMENT_BYTES)
          throw new BridgeError('Dung lượng tệp đính kèm vượt quá giới hạn 15MB hoặc rỗng.', 400, 'attachment_size_invalid')

        prepared.push({
          data: buffer,
          filename: resolveAttachmentFilename(url, item?.filename, res.headers.get('content-type')),
          metadata: {
            totalSize: buffer.length,
          },
        })
      } finally {
        clearTimeout(timer)
      }
    }

    return prepared
  }

  /**
   * CHỨC NĂNG: Gửi tin nhắn văn bản hoặc đính kèm cho User/Group đi qua hàng đợi chống spam.
   * INPUT: channelCode (string), payload ({ thread_id, thread_type?, content?, attachments? }).
   * OUTPUT: Promise<{ ok: true, external_message_id: ?string, sent_at_ms: number, raw: Object }>.
   */
  async sendMessage(channelCode, payload) {
    const api = this.requireConnectedApi(channelCode)
    const threadId = String(payload?.thread_id || '').trim()
    const text = String(payload?.content ?? '').trim()
    const rawAttachments = Array.isArray(payload?.attachments) ? payload.attachments : []

    if (!threadId)
      throw new BridgeError('Thiếu thread_id người nhận hoặc nhóm Zalo.', 400, 'missing_thread_id')
    if (!text && rawAttachments.length === 0)
      throw new BridgeError('Tin nhắn phải có nội dung văn bản hoặc ít nhất 1 tệp đính kèm.', 400, 'empty_message')

    const threadType = String(payload?.thread_type || 'user').toLowerCase() === 'group'
      ? ThreadType.Group
      : ThreadType.User

    const attachments = await this.prepareAttachmentBuffers(rawAttachments)
    const mentions = normalizeOutgoingMentions(text, payload?.mentions, threadType === ThreadType.Group)
    const quote = normalizeOutgoingQuote(payload?.quote)

    this.stopTypingKeepalive(channelCode, threadId)

    return this.rateLimiter.enqueue(channelCode, async () => {
      this.stopTypingKeepalive(channelCode, threadId)

      const messageContent = {
        msg: text,
        ...(attachments.length > 0 ? { attachments } : {}),
        ...(mentions.length > 0 ? { mentions } : {}),
        ...(quote ? { quote } : {}),
      }

      let rawResult
      try {
        rawResult = await api.sendMessage(messageContent, threadId, threadType)
      } catch (err) {
        if (!quote)
          throw err

        this.logger.warn('zca-bridge: gửi tin có Reply Quote thất bại, fallback gửi tin thường', {
          channelCode,
          threadId,
          quoteMsgId: quote.msgId,
          error: err?.message || String(err),
        })

        const fallbackContent = {
          msg: text,
          ...(attachments.length > 0 ? { attachments } : {}),
          ...(mentions.length > 0 ? { mentions } : {}),
        }
        rawResult = await api.sendMessage(fallbackContent, threadId, threadType)
      }

      const primaryId = rawResult?.message?.msgId
        ?? rawResult?.attachment?.[0]?.msgId
        ?? null

      return {
        ok: true,
        external_message_id: primaryId !== null ? String(primaryId) : null,
        sent_at_ms: Date.now(),
        raw: rawResult || {},
      }
    })
  }

  /**
   * CHỨC NĂNG: Gửi hoặc giữ nhịp trạng thái đang soạn tin (`sendTypingEvent`) cho đoạn chat cá nhân hoặc nhóm.
   * INPUT: channelCode (string), payload ({ thread_id, thread_type?, action?, keepalive?, interval_ms?, ttl_ms? }).
   * OUTPUT: Promise<{ ok: true, action: string, keepalive: boolean }>.
   */
  async sendTyping(channelCode, payload) {
    const threadId = String(payload?.thread_id || '').trim()
    if (!threadId)
      throw new BridgeError('Thiếu thread_id để gửi trạng thái typing.', 400, 'missing_thread_id')

    const action = String(payload?.action || 'typing_on').toLowerCase()
    if (action === 'typing_off') {
      this.stopTypingKeepalive(channelCode, threadId)

      return { ok: true, action: 'typing_off', keepalive: false }
    }

    const api = this.requireConnectedApi(channelCode)
    const threadType = String(payload?.thread_type || 'user').toLowerCase() === 'group'
      ? ThreadType.Group
      : ThreadType.User

    await api.sendTypingEvent(threadId, threadType)

    const keepalive = Boolean(payload?.keepalive)
    if (keepalive) {
      this.startTypingKeepalive(channelCode, threadId, threadType, {
        intervalMs: payload?.interval_ms,
        ttlMs: payload?.ttl_ms,
      })
    }

    return { ok: true, action: 'typing_on', keepalive }
  }

  /**
   * CHỨC NĂNG: Tra cứu profile (tên & avatar) theo `thread_id` (User hoặc Group) cho Laravel đồng bộ lại contact.
   * INPUT: channelCode (string), payload ({ thread_id, thread_type? }).
   * OUTPUT: Promise<{ ok: true, profile: Object|null }>.
   */
  async getProfile(channelCode, payload) {
    this.requireConnectedApi(channelCode)
    const record = this.sessions.get(String(channelCode || '').trim())
    const threadId = String(payload?.thread_id || '').trim()
    if (!threadId)
      throw new BridgeError('Thiếu thread_id để tra cứu thông tin Zalo.', 400, 'missing_thread_id')

    const explicitType = String(payload?.thread_type || '').toLowerCase()
    let resolved = null

    if (explicitType === 'group') {
      resolved = await this.resolveGroupInfo(record, threadId)
    } else if (explicitType === 'user') {
      resolved = await this.resolveUserProfile(record, threadId)
    } else {
      resolved = await this.resolveUserProfile(record, threadId)
      if (!resolved)
        resolved = await this.resolveGroupInfo(record, threadId)
    }

    return {
      ok: true,
      profile: resolved
        ? {
            id: threadId,
            name: resolved.name,
            avatar_url: resolved.avatar,
            phone: resolved.phone ?? null,
          }
        : null,
    }
  }

  /**
   * CHỨC NĂNG: Lấy đầy đủ danh sách thành viên trong nhóm Zalo kèm tên, avatar và vai trò nhóm.
   * INPUT: channelCode (string), groupId (string).
   * OUTPUT: Promise<{ ok: true, group: Object, members: Array<Object> }>.
   */
  async getGroupMembers(channelCode, groupId) {
    const api = this.requireConnectedApi(channelCode)
    const record = this.sessions.get(String(channelCode || '').trim())
    const cleanGroupId = String(groupId || '').trim()
    if (!cleanGroupId)
      throw new BridgeError('Thiếu group_id để lấy danh sách thành viên.', 400, 'missing_group_id')

    if (typeof api.getGroupInfo !== 'function')
      throw new BridgeError('Phiên Zalo hiện tại không hỗ trợ getGroupInfo.', 501, 'unsupported_operation')

    const res = await api.getGroupInfo(cleanGroupId)
    const info = res?.gridInfoMap?.[cleanGroupId] || Object.values(res?.gridInfoMap || {})[0] || null
    if (!info)
      throw new BridgeError(`Không tìm thấy thông tin nhóm '${cleanGroupId}'.`, 404, 'group_not_found')

    const creatorId = String(info?.creatorId || '').replace(/_0$/, '').trim()
    const adminSet = new Set(
      (Array.isArray(info?.adminIds) ? info.adminIds : [])
        .map(id => String(id).replace(/_0$/, '').trim())
        .filter(Boolean),
    )

    const currentMemMap = new Map()
    if (Array.isArray(info?.currentMems)) {
      for (const mem of info.currentMems) {
        const uid = String(mem?.id || '').replace(/_0$/, '').trim()
        if (!uid)
          continue
        currentMemMap.set(uid, {
          name: String(mem?.dName || mem?.zaloName || '').trim() || null,
          avatar: String(mem?.avatar || '').trim() || null,
        })
      }
    }

    const orderedIds = []
    const seenIds = new Set()
    const collectId = raw => {
      const uid = String(raw || '').replace(/_0$/, '').trim()
      if (!uid || seenIds.has(uid))
        return
      seenIds.add(uid)
      orderedIds.push(uid)
    }

    for (const raw of Array.isArray(info?.memVerList) ? info.memVerList : [])
      collectId(raw)
    for (const raw of Array.isArray(info?.memberIds) ? info.memberIds : [])
      collectId(raw)
    for (const raw of Array.isArray(info?.adminIds) ? info.adminIds : [])
      collectId(raw)
    for (const uid of currentMemMap.keys())
      collectId(uid)
    if (creatorId)
      collectId(creatorId)

    const profileMap = new Map(currentMemMap)
    if (orderedIds.length > 0 && typeof api.getGroupMembersInfo === 'function') {
      const expiresAt = Date.now() + PROFILE_CACHE_TTL_MS
      for (let i = 0; i < orderedIds.length; i += 50) {
        const chunk = orderedIds.slice(i, i + 50)
        try {
          const membersRes = await api.getGroupMembersInfo(chunk)
          const profiles = membersRes?.profiles || {}
          for (const [rawKey, prof] of Object.entries(profiles)) {
            if (!prof || typeof prof !== 'object')
              continue
            const uid = String(prof.id || rawKey).replace(/_0$/, '').trim()
            if (!uid)
              continue
            const name = String(prof.displayName || prof.zaloName || '').trim() || null
            const avatar = String(prof.avatar || '').trim() || null
            profileMap.set(uid, { name, avatar })
            if (record && (name || avatar))
              record.userProfileCache.set(uid, { name, avatar, expiresAt })
          }
        } catch {
          // Tiếp tục fallback với currentMems / userProfileCache nếu getGroupMembersInfo lỗi
        }
      }
    }

    const ownUid = String(record?.ownUid || '').trim()
    const members = orderedIds.map(uid => {
      const cached = profileMap.get(uid) || record?.userProfileCache?.get(uid) || null
      const fallbackSelf = ownUid && uid === ownUid
        ? { name: record?.displayName || null, avatar: record?.avatarUrl || null }
        : null

      const displayName = cached?.name || fallbackSelf?.name || `Thành viên ${uid.slice(-6)}`
      const avatarUrl = cached?.avatar || fallbackSelf?.avatar || null

      return {
        uid,
        display_name: displayName,
        avatar_url: avatarUrl,
        group_role: uid === creatorId ? 'creator' : (adminSet.has(uid) ? 'admin' : 'member'),
        is_self: ownUid !== '' && uid === ownUid,
      }
    })

    const groupName = String(info?.name || '').trim() || null
    const groupAvatar = String(info?.fullAvt || info?.avt || info?.avatar || '').trim() || null

    if (record && (groupName || groupAvatar)) {
      record.groupInfoCache.set(cleanGroupId, {
        name: groupName,
        avatar: groupAvatar,
        expiresAt: Date.now() + PROFILE_CACHE_TTL_MS,
      })
    }

    return {
      ok: true,
      group: {
        id: cleanGroupId,
        name: groupName,
        avatar_url: groupAvatar,
        total_member: Number(info?.totalMember || members.length || 0),
      },
      members,
    }
  }

  /**
   * CHỨC NĂNG: Tra cứu tài khoản Zalo theo số điện thoại (`api.findUser`).
   * INPUT: channelCode (string), phoneNumber (string).
   * OUTPUT: Promise<{ ok: true, user: Object|null }>.
   */
  async findUser(channelCode, phoneNumber) {
    const api = this.requireConnectedApi(channelCode)
    const phone = String(phoneNumber || '').trim()
    if (!phone)
      throw new BridgeError('Thiếu số điện thoại cần tra cứu.', 400, 'missing_phone')

    const found = await api.findUser(phone)

    return {
      ok: true,
      user: found
        ? {
            uid: String(found.uid || ''),
            display_name: found.display_name || found.zalo_name || null,
            avatar_url: found.avatar || null,
            raw: found,
          }
        : null,
    }
  }

  /**
   * CHỨC NĂNG: Tóm tắt số phiên đang kết nối phục vụ endpoint `/health`.
   * INPUT: không. OUTPUT: { active_sessions: number, total_sessions: number, sessions: Array }.
   */
  listSummary() {
    const list = Array.from(this.sessions.values()).map(record => ({
      channel_code: record.channelCode,
      state: record.state,
      own_uid: record.ownUid,
      display_name: record.displayName,
    }))

    return {
      active_sessions: list.filter(item => item.state === 'connected').length,
      total_sessions: list.length,
      sessions: list,
    }
  }

  /**
   * CHỨC NĂNG: Đóng sạch toàn bộ listener khi tiến trình Node nhận `SIGINT`/`SIGTERM`.
   * INPUT: không. OUTPUT: void.
   */
  shutdownAll() {
    for (const record of this.sessions.values())
      this.stopRuntime(record)
  }
}
