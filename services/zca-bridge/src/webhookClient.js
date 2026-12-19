/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa sự kiện từ `zca-js` và gửi Webhook nội bộ
 * có chữ ký HMAC-SHA256 về `Modules/OmniInbox` của Laravel.
 * =====================================================================
 *
 * Hỗ trợ chuẩn hóa cả tin nhắn 1-1 (`ThreadType.User`) và tin nhắn Nhóm
 * (`ThreadType.Group`), tin thu hồi (`undo`), cảm xúc (`reaction`) và sự kiện
 * mất kết nối phiên (`session.disconnected`).
 *
 * CÁC HÀM EXPORT TRONG FILE:
 * - signWebhookPayload(rawBody, secret): tạo chữ ký `sha256=<hmac>`.
 * - normalizeMessageEvent(message, meta): chuẩn hóa `UserMessage | GroupMessage`.
 * - normalizeTypingEvent(typing, meta): chuẩn hóa sự kiện đang nhập (`UserTyping | GroupTyping`).
 * - normalizeUndoEvent(undo): chuẩn hóa sự kiện thu hồi tin nhắn.
 * - normalizeReactionEvent(reaction): chuẩn hóa sự kiện thả cảm xúc.
 * - buildDisconnectedPayload(code, reason): tạo payload báo mất phiên Zalo.
 * - WebhookClient: class thực hiện POST Webhook về Laravel kèm chữ ký.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Event object từ `zca-js` listener + `channelCode`.
 * - OUTPUT: Payload JSON chuẩn hóa gửi tới `/api/v1/webhooks/omni-inbox/zalo_personal/{channelCode}`.
 * =====================================================================
 */
import crypto from 'node:crypto'
import { ThreadType } from 'zca-js'

/**
 * CHỨC NĂNG: Ký chuỗi JSON body thô bằng HMAC-SHA256 để Laravel xác thực nguồn Bridge.
 * INPUT: rawBody (string), secret (string).
 * OUTPUT: string (`sha256=<hex>`).
 */
export function signWebhookPayload(rawBody, secret) {
  const hmac = crypto.createHmac('sha256', String(secret || ''))
  hmac.update(String(rawBody || ''), 'utf8')

  return `sha256=${hmac.digest('hex')}`
}

/**
 * CHỨC NĂNG: Trích xuất loại tin nhắn, nội dung văn bản và mảng đính kèm từ `TMessage`.
 * INPUT: data (Object).
 * OUTPUT: { messageType: string, content: string, attachments: Array<Object> }.
 */
/**
 * CHỨC NĂNG: Chuẩn hóa & kiểm tra SĐT hợp lệ từ Zalo (loại bỏ chuỗi bị che `***` hoặc quá ngắn).
 * INPUT: rawPhone (unknown).
 * OUTPUT: string|null.
 */
export function sanitizePhoneNumber(rawPhone) {
  if (rawPhone === null || rawPhone === undefined)
    return null

  const text = String(rawPhone).trim()
  if (!text || text.includes('*'))
    return null

  const digits = text.replace(/[^\d+]/g, '')
  const plainDigits = digits.startsWith('+84')
    ? `0${digits.slice(3)}`
    : (digits.startsWith('84') && digits.length >= 11 ? `0${digits.slice(2)}` : digits.replace(/\+/g, ''))

  if (!/^\d{9,15}$/.test(plainDigits))
    return null

  return plainDigits
}

function extractPhoneFromText(text) {
  if (typeof text !== 'string' || text.trim() === '')
    return null

  const match = text.match(/(?:(?:\+?84)|0)(?:[.\-\s]?\d){8,10}/)
  if (!match)
    return null

  return sanitizePhoneNumber(match[0])
}

function parseRecommendedParams(rawParams) {
  let parsed = rawParams
  if (typeof rawParams === 'string' && rawParams.trim() !== '') {
    try {
      parsed = JSON.parse(rawParams)
    } catch {
      parsed = null
    }
  }

  if (!parsed || typeof parsed !== 'object') {
    return { phone: null, uid: null }
  }

  let nestedActionInfo = parsed.system_action_info
  if (typeof nestedActionInfo === 'string' && nestedActionInfo.trim() !== '') {
    try {
      nestedActionInfo = JSON.parse(nestedActionInfo)
    } catch {
      nestedActionInfo = null
    }
  }

  const rawPhone = parsed.phone
    ?? parsed.phoneNumber
    ?? parsed.number
    ?? parsed.phone_number
    ?? parsed.mobile
    ?? parsed.tel
    ?? nestedActionInfo?.phone
    ?? nestedActionInfo?.phoneNumber
    ?? null
  const rawUid = parsed.uid
    ?? parsed.userId
    ?? parsed.contactUid
    ?? parsed.id
    ?? nestedActionInfo?.uid
    ?? nestedActionInfo?.userId
    ?? null

  return {
    phone: sanitizePhoneNumber(rawPhone),
    uid: rawUid ? String(rawUid).trim() : null,
  }
}

function extractMessageBody(data) {
  const rawContent = data?.content
  const rawMsgType = String(data?.msgType || '').toLowerCase()

  if (typeof rawContent === 'string') {
    return {
      messageType: 'text',
      content: rawContent,
      attachments: [],
    }
  }

  if (rawContent && typeof rawContent === 'object') {
    const href = typeof rawContent.href === 'string' ? rawContent.href.trim() : ''
    const thumb = typeof rawContent.thumb === 'string' ? rawContent.thumb.trim() : ''
    const title = typeof rawContent.title === 'string' ? rawContent.title.trim() : ''
    const description = typeof rawContent.description === 'string' ? rawContent.description.trim() : ''
    const action = typeof rawContent.action === 'string' ? rawContent.action.toLowerCase() : ''

    const isSticker = rawMsgType.includes('sticker')
      || Boolean(rawContent.id && rawContent.catId)
    const isContactCard = rawMsgType.includes('recommended')
      || action.includes('recommend')
    const isPhoto = !isContactCard && (
      rawMsgType.includes('photo')
      || rawMsgType.includes('image')
      || rawMsgType.includes('gif')
      || Boolean(href && /\.(?:png|jpe?g|webp|gif)(?:\?|$)/i.test(href))
    )

    if (isSticker) {
      const stickerId = rawContent.id ? String(rawContent.id) : null
      return {
        messageType: 'sticker',
        content: '',
        attachments: [
          {
            type: 'sticker',
            sticker_id: stickerId,
            url: href || thumb || null,
            thumb: thumb || null,
          },
        ],
      }
    }

    if (isContactCard) {
      const { phone: paramPhone, uid } = parseRecommendedParams(rawContent.params)
      const phone = paramPhone || extractPhoneFromText(description) || extractPhoneFromText(title)
      return {
        messageType: 'contact_card',
        content: title || description || 'Danh thiếp Zalo',
        attachments: [
          {
            type: 'contact_card',
            title: title || description || 'Danh thiếp Zalo',
            phone,
            contact_uid: uid,
            url: href || null,
            thumb: thumb || null,
          },
        ],
      }
    }

    if (isPhoto && (href || thumb)) {
      return {
        messageType: 'image',
        content: description || title,
        attachments: [
          {
            type: 'image',
            url: href || thumb,
            thumb: thumb || null,
            title: title || null,
          },
        ],
      }
    }

    if (href) {
      return {
        messageType: 'file',
        content: title || description,
        attachments: [
          {
            type: 'file',
            url: href,
            thumb: thumb || null,
            title: title || null,
          },
        ],
      }
    }

    return {
      messageType: 'text',
      content: title || description || '',
      attachments: [],
    }
  }

  return {
    messageType: 'text',
    content: '',
    attachments: [],
  }
}

/**
 * CHỨC NĂNG: Chuyển đổi `UserMessage | GroupMessage` của `zca-js` sang payload Webhook chuẩn của OmniInbox.
 * INPUT: message (Object từ `zca-js`), meta ({ threadName?, ownUid? }).
 * OUTPUT: Object payload JSON chuẩn hóa.
 */
export function normalizeMessageEvent(message, meta = {}) {
  const data = message?.data || {}
  const isGroup = message?.type === ThreadType.Group || message?.type === 1
  const threadType = isGroup ? 'group' : 'user'
  const threadId = String(message?.threadId || (isGroup ? data.idTo : data.uidFrom) || '')
  const msgId = String(data.msgId || data.realMsgId || data.cliMsgId || `${Date.now()}`)
  const { messageType, content, attachments } = extractMessageBody(data)

  const tsNum = Number(data.ts)
  const sentAtMs = Number.isFinite(tsNum) && tsNum > 0 ? tsNum : Date.now()

  const senderUid = String(data.uidFrom || (message?.isSelf ? (meta.ownUid || '') : threadId))
  const senderName = String(data.dName || '').trim() || null
  const fallbackUserName = message?.isSelf
    ? (String(meta.threadName || '').trim() || `Khách Zalo ${threadId.slice(-6)}`)
    : (senderName || String(meta.threadName || '').trim() || `Khách Zalo ${threadId.slice(-6)}`)
  const threadName = isGroup
    ? (String(meta.threadName || '').trim() || `Nhóm Zalo ${threadId.slice(-6)}`)
    : fallbackUserName

  const rawMsgId = String(data.msgId || data.realMsgId || '')
  const rawCliMsgId = String(data.cliMsgId || '')
  const quoteMeta = rawMsgId
    ? {
        uidFrom: senderUid,
        msgId: rawMsgId,
        cliMsgId: rawCliMsgId,
        msgType: String(data.msgType || 'webchat'),
        ts: String(data.ts || sentAtMs),
        content: data.content !== undefined && data.content !== null ? data.content : content,
        ttl: Number.isFinite(Number(data.ttl)) ? Number(data.ttl) : 0,
      }
    : null

  const rawQuote = data.quote && typeof data.quote === 'object' ? data.quote : null
  const inboundQuote = rawQuote
    ? {
        msg_id: String(rawQuote.globalMsgId || rawQuote.msgId || ''),
        cli_msg_id: String(rawQuote.cliMsgId || ''),
        owner_uid: String(rawQuote.ownerId || ''),
        text: typeof rawQuote.msg === 'string' ? rawQuote.msg : '',
      }
    : null

  return {
    event_id: `zca_msg_${msgId}`,
    event_type: 'message',
    thread_id: threadId,
    thread_type: threadType,
    thread_name: threadName,
    thread_avatar: meta.threadAvatar || null,
    sender_uid: senderUid,
    sender_name: senderName,
    sender_avatar: meta.senderAvatar || null,
    is_self: Boolean(message?.isSelf),
    message_type: messageType,
    content,
    attachments,
    mentions: Array.isArray(data.mentions) ? data.mentions : [],
    external_message_id: msgId,
    sent_at_ms: sentAtMs,
    raw_msg_type: data.msgType || null,
    ...(quoteMeta ? { quote_meta: quoteMeta } : {}),
    ...(inboundQuote && (inboundQuote.msg_id || inboundQuote.text) ? { inbound_quote: inboundQuote } : {}),
  }
}

/**
 * CHỨC NĂNG: Chuẩn hóa sự kiện khách đang nhập tin (`typing`) từ `zca-js` (`UserTyping | GroupTyping`).
 * INPUT: typing (Object), meta ({ senderName?, ownUid? }). OUTPUT: Object payload JSON.
 */
export function normalizeTypingEvent(typing, meta = {}) {
  const data = typing?.data || {}
  const isGroup = typing?.type === ThreadType.Group || typing?.type === 1 || Boolean(data.gid)
  const senderUid = String(data.uid || '').trim()
  const threadId = String(typing?.threadId || (isGroup ? data.gid : data.uid) || '').trim()
  const ownUid = String(meta.ownUid || '').trim()
  const sentAtMs = Number(data.ts) > 0 ? Number(data.ts) : Date.now()

  return {
    event_id: `zca_typing_${threadId}_${senderUid}_${sentAtMs}`,
    event_type: 'typing',
    thread_id: threadId,
    thread_type: isGroup ? 'group' : 'user',
    sender_uid: senderUid,
    sender_name: meta.senderName ? String(meta.senderName).trim() : null,
    is_self: Boolean(typing?.isSelf) || (ownUid !== '' && senderUid !== '' && senderUid === ownUid),
    is_pc: Boolean(data.isPC),
    sent_at_ms: sentAtMs,
  }
}

/**
 * CHỨC NĂNG: Chuẩn hóa sự kiện thu hồi tin nhắn (`undo`) từ `zca-js`.
 * INPUT: undo (Object). OUTPUT: Object payload JSON.
 */
export function normalizeUndoEvent(undo) {
  const data = undo?.data || {}
  const isGroup = undo?.isGroup === true || undo?.type === ThreadType.Group
  const msgId = String(data.msgId || data.cliMsgId || Date.now())

  return {
    event_id: `zca_undo_${msgId}`,
    event_type: 'undo',
    thread_id: String(undo?.threadId || data.idTo || ''),
    thread_type: isGroup ? 'group' : 'user',
    sender_uid: String(data.uidFrom || ''),
    is_self: Boolean(undo?.isSelf),
    external_message_id: msgId,
    sent_at_ms: Number(data.ts) || Date.now(),
  }
}

/**
 * CHỨC NĂNG: Chuẩn hóa sự kiện thả cảm xúc (`reaction`) từ `zca-js`.
 * INPUT: reaction (Object). OUTPUT: Object payload JSON.
 */
export function normalizeReactionEvent(reaction) {
  const data = reaction?.data || {}
  const isGroup = reaction?.isGroup === true || reaction?.type === ThreadType.Group
  const msgId = String(data.msgId || Date.now())

  return {
    event_id: `zca_react_${msgId}_${Date.now()}`,
    event_type: 'reaction',
    thread_id: String(reaction?.threadId || data.idTo || ''),
    thread_type: isGroup ? 'group' : 'user',
    sender_uid: String(data.uidFrom || ''),
    is_self: Boolean(reaction?.isSelf),
    external_message_id: msgId,
    content: typeof data.content?.rIcon === 'string' ? data.content.rIcon : '',
    sent_at_ms: Number(data.ts) || Date.now(),
  }
}

/**
 * CHỨC NĂNG: Tạo payload thông báo phiên Zalo bị ngắt kết nối bất thường về Laravel.
 * INPUT: code (number|string), reason (string). OUTPUT: Object payload JSON.
 */
export function buildDisconnectedPayload(code, reason = '') {
  return {
    event_id: `zca_disc_${Date.now()}`,
    event_type: 'session.disconnected',
    close_code: code ?? null,
    reason: String(reason || ''),
    sent_at_ms: Date.now(),
  }
}

export class WebhookClient {
  /**
   * CHỨC NĂNG: Khởi tạo HTTP Webhook client đẩy sự kiện sang Laravel OmniInbox.
   * INPUT: opts ({ laravelBaseUrl, hmacSecret, timeoutMs, fetchFn, logger }).
   * OUTPUT: instance WebhookClient.
   */
  constructor({
    laravelBaseUrl,
    hmacSecret,
    timeoutMs = 10000,
    fetchFn = globalThis.fetch,
    logger = console,
  }) {
    this.laravelBaseUrl = String(laravelBaseUrl || '').replace(/\/+$/, '')
    this.hmacSecret = String(hmacSecret || '')
    this.timeoutMs = timeoutMs
    this.fetchFn = fetchFn
    this.logger = logger
  }

  /**
   * CHỨC NĂNG: Gửi payload JSON đã ký HMAC-SHA256 sang Webhook OmniInbox của kênh `channelCode`.
   * INPUT: channelCode (string), payload (Object), override ({ webhookUrl?, hmacSecret? }).
   * OUTPUT: Promise<{ ok: boolean, status: number, body?: string }>.
   */
  async dispatch(channelCode, payload, override = {}) {
    const url = override.webhookUrl
      || `${this.laravelBaseUrl}/api/v1/webhooks/omni-inbox/zalo_personal/${encodeURIComponent(channelCode)}`
    const secret = override.hmacSecret || this.hmacSecret
    const rawBody = JSON.stringify(payload)
    const signature = signWebhookPayload(rawBody, secret)

    const controller = new AbortController()
    const timer = setTimeout(() => controller.abort(), this.timeoutMs)

    try {
      const response = await this.fetchFn(url, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Zca-Bridge-Signature': signature,
          'X-Zca-Channel-Code': String(channelCode),
        },
        body: rawBody,
        signal: controller.signal,
      })

      const text = await response.text().catch(() => '')
      if (!response.ok) {
        this.logger.warn?.(`[zca-bridge] Webhook HTTP ${response.status} (${channelCode}): ${text.slice(0, 300)}`)
      }

      return { ok: response.ok, status: response.status, body: text }
    } catch (err) {
      this.logger.error?.(`[zca-bridge] Lỗi gửi Webhook (${channelCode}): ${err?.message || err}`)

      return { ok: false, status: 0, error: err?.message || String(err) }
    } finally {
      clearTimeout(timer)
    }
  }
}
