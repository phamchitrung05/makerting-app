/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập hợp hàm thuần (pure mapper) chuẩn hóa dữ liệu API
 * hội thoại & tin nhắn OmniInbox sang view-model cho 3 cột UI Chat.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Đặt trong `utils/` với tiền tố domain `omni*` để không trùng auto-import.
 *
 * CÁC HẰNG SỐ & HÀM EXPORT TRONG FILE:
 * - OMNI_OUTCOME_TO_STATUS / OMNI_STATUS_TO_OUTCOME.
 * - formatOmniShortTime(iso): Định dạng `HH:mm` (hôm nay) hoặc `dd/MM`.
 * - resolveOmniSlaMeta(conv): Tính nhãn & màu cửa sổ phản hồi 24h Meta / 48h Zalo.
 * - mapOmniConversationToUi(conv): Ánh xạ `InboxConversationResource` sang model UI.
 * - mapOmniMessageToUi(msg, defaultAgentName): Ánh xạ tin nhắn + sticker/đính kèm.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Bản ghi hội thoại / tin nhắn từ backend API.
 * - OUTPUT: View-model chuẩn hóa cho `OmniChatThreadList`, `OmniChatConversation`,
 *   `OmniChatContextSidebar`.
 * =====================================================================
 */

/* eslint-disable camelcase */
import { PLATFORM_BRANDS } from '../data/omniChatStaticData'

export const OMNI_OUTCOME_TO_STATUS = {
  pending: 'Khách hàng tiềm năng',
  escalated: 'Đang đàm phán',
  won: 'Đã chốt đơn',
  lost: 'Ngừng quan tâm',
}

export const OMNI_STATUS_TO_OUTCOME = {
  'Khách hàng tiềm năng': 'pending',
  'Đang đàm phán': 'escalated',
  'Đã chốt đơn': 'won',
  'Ngừng quan tâm': 'lost',
}

/**
 * CHỨC NĂNG: Định dạng mốc thời gian ISO sang chuỗi ngắn gọn tiếng Việt (`HH:mm` hoặc `dd/MM`).
 */
export function formatOmniShortTime(iso) {
  if (!iso)
    return ''

  const d = new Date(iso)
  if (Number.isNaN(d.getTime()))
    return ''

  const now = new Date()
  const isToday = d.toDateString() === now.toDateString()
  if (isToday)
    return d.toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })

  return d.toLocaleDateString('vi-VN', { day: '2-digit', month: '2-digit' })
}

/**
 * CHỨC NĂNG: Định dạng nhãn cửa sổ phản hồi 24h Meta / 48h Zalo OA từ `reply_window` API.
 */
export function resolveOmniSlaMeta(conv) {
  const rw = conv?.reply_window
  const isZalo = conv?.channel?.platform === 'zalo_oa'
  if (!rw)
    return { text: isZalo ? 'Zalo OA (48h)' : 'Meta Messenger (24h)', color: 'secondary' }

  if (rw.can_send_free_reply) {
    return {
      text: isZalo ? 'Trong khung 48h Zalo' : 'Trong khung 24h Meta',
      color: 'success',
    }
  }

  return {
    text: isZalo ? 'Quá hạn 48h Zalo' : 'Quá hạn 24h Meta',
    color: 'warning',
  }
}

/**
 * CHỨC NĂNG: Ánh xạ model hội thoại API `InboxConversationResource` sang view-model cho 3 cột UI.
 */
export function mapOmniConversationToUi(conv) {
  const platformKey = conv?.channel?.platform || 'facebook_messenger'
  const brand = PLATFORM_BRANDS[platformKey] || PLATFORM_BRANDS.facebook_messenger
  const contact = conv?.contact || {}
  const channel = conv?.channel || {}
  const sla = resolveOmniSlaMeta(conv)

  let tagLabel = ''
  let tagColor = 'secondary'
  let tagIcon = ''
  if (conv?.needs_human_attention) {
    tagLabel = 'Cần hỗ trợ'
    tagColor = 'error'
    tagIcon = 'tabler-bell-ringing'
  } else if (conv?.ai_mode === 'ai_auto') {
    tagLabel = 'AI Auto'
    tagColor = 'success'
    tagIcon = 'tabler-sparkles'
  } else if (conv?.ai_mode === 'ai_draft') {
    tagLabel = 'AI Nháp'
    tagColor = 'primary'
    tagIcon = 'tabler-wand'
  }

  const createdLabel = contact?.created_at || conv?.created_at
    ? new Date(contact?.created_at || conv?.created_at).toLocaleDateString('vi-VN')
    : 'Vừa tạo'

  return {
    id: conv.id,
    name: contact.display_name || 'Khách hàng',
    avatar: contact.avatar_url || '',
    tagLabel,
    tagColor,
    tagIcon,
    lastMessage: conv.last_message_preview || 'Chưa có nội dung tin nhắn',
    time: formatOmniShortTime(conv.last_message_at || conv.created_at) || '—',
    unread: Number(conv.unread_count || 0),
    isPriority: Boolean(conv.needs_human_attention),
    isAssigned: Boolean(conv.assigned_user_id),
    platform: platformKey,
    platformName: brand.platformName,
    platformIcon: brand.platformIcon,
    platformText: brand.platformText || '',
    platformColor: brand.platformColor,
    brandBg: brand.brandBg,
    brandTint: brand.brandTint,
    brandText: brand.brandText,
    channelLabel: `${channel.platform_label || brand.platformName} • ${channel.name || 'Kênh mặc định'}`,
    channelHandle: channel.name || '',
    status: conv.status || 'open',
    aiMode: conv.ai_mode || 'ai_draft',
    isAiPaused: Boolean(conv.is_ai_paused),
    pendingAiDraftText: conv.pending_ai_draft_text || '',
    pendingAiDraftMeta: conv.pending_ai_draft_meta_json || null,
    phone: contact.phone || 'Chưa cập nhật',
    email: contact.email || 'Chưa cập nhật',
    address: contact.address || 'Chưa cập nhật',
    notes: contact.notes || '',
    rawPhone: contact.phone || '',
    rawEmail: contact.email || '',
    rawAddress: contact.address || '',
    rawNotes: contact.notes || '',
    customerSince: createdLabel,
    leadBadge: OMNI_OUTCOME_TO_STATUS[conv.outcome] || 'Khách hàng tiềm năng',
    sentiment: conv.needs_human_attention ? 'Cần lưu ý' : 'Tích cực',
    customerStatus: OMNI_OUTCOME_TO_STATUS[conv.outcome] || 'Khách hàng tiềm năng',
    slaText: sla.text,
    slaColor: sla.color,
    priorityLabel: conv.needs_human_attention ? 'Cao' : 'Bình thường',
    priorityColor: conv.needs_human_attention ? 'error' : 'info',
    tags: Array.isArray(conv.tags) ? conv.tags.map(t => t.name) : [],
    tagIds: Array.isArray(conv.tags) ? conv.tags.map(t => t.id) : [],
    contextJson: conv.context_json || {},
    raw: conv,
  }
}

/**
 * CHỨC NĂNG: Ánh xạ bản ghi tin nhắn API sang view-model hiển thị trong `OmniChatMessageFeed`.
 */
export function mapOmniMessageToUi(msg, defaultAgentName = 'Nhân viên') {
  const atts = Array.isArray(msg.attachments_json) ? msg.attachments_json : []

  const isStickerAtt = att => Boolean(
    att && (att.type === 'sticker' || att.sticker_id || msg.message_type === 'sticker'),
  )

  const seenStickerKeys = new Set()
  const stickers = []
  for (const att of atts) {
    if (!isStickerAtt(att) || !att.url)
      continue
    const key = att.sticker_id ? `id:${att.sticker_id}` : `url:${att.url}`
    if (seenStickerKeys.has(key))
      continue
    seenStickerKeys.add(key)
    stickers.push({
      key,
      url: att.url,
      stickerId: att.sticker_id ?? null,
    })
  }

  const nonStickerAtts = atts.filter(a => !isStickerAtt(a))
  const images = nonStickerAtts.filter(a => a.type === 'image' && a.url).map(a => a.url)
  const firstFile = nonStickerAtts.find(a => a.type !== 'image' && a.url)

  let fallbackText = ''
  if (!msg.content) {
    if (stickers.length > 0)
      fallbackText = ''
    else if (msg.message_type === 'sticker')
      fallbackText = '[Sticker]'
    else if (nonStickerAtts.length > 0)
      fallbackText = '[Tệp đính kèm]'
  }

  return {
    id: msg.id,
    sender: msg.direction === 'inbound' ? 'customer' : 'agent',
    senderType: msg.sender_type,
    senderName: msg.sender_name || (msg.sender_type === 'ai_agent' ? 'AI Agent' : defaultAgentName),
    messageType: msg.message_type,
    text: msg.content || fallbackText,
    stickers,
    time: formatOmniShortTime(msg.sent_at || msg.created_at),
    deliveryStatus: msg.delivery_status,
    errorMessage: msg.error_message,
    attachments: (images.length || firstFile)
      ? {
        images: images.slice(0, 3),
        extraImagesCount: images.length > 3 ? images.length - 3 : 0,
        file: firstFile
          ? {
            name: firstFile.name || 'Tệp đính kèm',
            size: firstFile.size || 'Tải xuống',
            url: firstFile.url,
          }
          : null,
      }
      : null,
  }
}
