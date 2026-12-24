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
 * - mapLinkedThreadToUi(thread): Ánh xạ từng kênh con trong `linked_threads` sang metadata logo/tab.
 * - mapOmniConversationToUi(conv): Ánh xạ `InboxConversationResource` sang model UI (kèm `mergedChannels`).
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
 * CHỨC NĂNG: Định dạng khoảng giờ đợt tin nhắn (ví dụ `09:08 – 11:47` hoặc `09:08`).
 */
export function formatOmniWindowRange(fromIso, toIso) {
  const from = formatOmniShortTime(fromIso)
  const to = formatOmniShortTime(toIso)
  if (!from && !to)
    return ''
  if (!to || from === to)
    return from || to

  return `${from} – ${to}`
}

/**
 * CHỨC NĂNG: Định dạng nhãn cửa sổ phản hồi 24h Meta / 48h Zalo OA từ `reply_window` API.
 */
export function resolveOmniSlaMeta(conv) {
  const rw = conv?.reply_window
  const platform = conv?.channel?.platform
  if (platform === 'zalo_personal')
    return { text: 'Zalo Cá nhân (Tự do)', color: 'success' }

  const isZalo = platform === 'zalo_oa'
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
 * CHỨC NĂNG: Ánh xạ từng hội thoại con trong `linked_threads` sang cấu trúc hiển thị logo & nút chuyển kênh.
 */
export function mapLinkedThreadToUi(thread) {
  const platformKey = thread?.platform || 'facebook_messenger'
  const brand = PLATFORM_BRANDS[platformKey] || PLATFORM_BRANDS.facebook_messenger

  return {
    conversationId: Number(thread?.id || 0),
    channelId: Number(thread?.inbox_channel_id || 0),
    channelName: thread?.channel_name || 'Kênh mặc định',
    platform: platformKey,
    platformName: thread?.platform_label || brand.platformName,
    platformIcon: brand.platformIcon || thread?.platform_icon || 'tabler-message',
    platformText: brand.platformText || '',
    platformColor: brand.platformColor || thread?.platform_color || 'primary',
    brandBg: brand.brandBg,
    brandTint: brand.brandTint,
    brandText: brand.brandText,
    unread: Number(thread?.unread_count || 0),
    isPriority: Boolean(thread?.needs_human_attention),
    lastMessageAt: thread?.last_message_at || null,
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

  const mergedChannels = Array.isArray(conv?.linked_threads) && conv.linked_threads.length
    ? conv.linked_threads.map(mapLinkedThreadToUi)
    : [mapLinkedThreadToUi({
      id: conv.id,
      inbox_channel_id: conv.inbox_channel_id || channel.id,
      channel_name: channel.name || 'Kênh mặc định',
      platform: platformKey,
      platform_label: channel.platform_label || brand.platformName,
      platform_icon: channel.platform_icon || brand.platformIcon,
      platform_color: channel.platform_color || brand.platformColor,
      unread_count: conv.unread_count,
      needs_human_attention: conv.needs_human_attention,
      last_message_at: conv.last_message_at,
    })]

  const effectiveUnread = conv?.merged_unread_count !== undefined
    ? Number(conv.merged_unread_count || 0)
    : Number(conv?.unread_count || 0)

  const effectiveAttention = conv?.merged_needs_human_attention !== undefined
    ? Boolean(conv.merged_needs_human_attention)
    : Boolean(conv?.needs_human_attention)

  let tagLabel = ''
  let tagColor = 'secondary'
  let tagIcon = ''
  if (effectiveAttention) {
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
    threadType: conv.thread_type || 'user',
    isGroup: (conv.thread_type || 'user') === 'group',
    isTraining: Boolean(conv.is_training),
    isExecutiveRoom: Boolean(conv.is_executive_room),
    executiveRequireMention: Boolean(conv.executive_require_mention),
    autoApproveOwnerTraining: conv.auto_approve_owner_training !== false,
    mergedGroupKey: conv.merged_group_key || `conv:${conv.id}`,
    mergedChannels,
    name: contact.display_name || 'Khách hàng',
    avatar: contact.avatar_url || '',
    tagLabel,
    tagColor,
    tagIcon,
    lastMessage: conv.last_message_preview || 'Chưa có nội dung tin nhắn',
    time: formatOmniShortTime(conv.last_message_at || conv.created_at) || '—',
    unread: effectiveUnread,
    ownUnread: Number(conv.unread_count || 0),
    staffLastSeenMessageId: conv.staff_last_seen_message_id ?? null,
    staffLastSeenAt: conv.staff_last_seen_at || null,
    staffLastSeenTimeLabel: formatOmniShortTime(conv.staff_last_seen_at),
    unseenSinceCheckpointCount: Number(conv.unseen_since_checkpoint_count || 0),
    isPriority: effectiveAttention,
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
    aiPausedUntil: conv.ai_paused_until || null,
    isAiPaused: Boolean(conv.is_ai_paused),
    pendingAiDraftText: conv.pending_ai_draft_text || '',
    pendingAiDraftMeta: conv.pending_ai_draft_meta_json || null,
    workflowProgress: conv.workflow_progress || null,
    aiInsights: conv.ai_insights_json || null,
    rollingSummary: conv.rolling_summary || null,
    workChecklist: conv.work_checklist || null,
    internalNotes: Array.isArray(conv.internal_notes) ? conv.internal_notes : [],
    phone: contact.phone || 'Chưa cập nhật',
    email: contact.email || 'Chưa cập nhật',
    address: contact.address || 'Chưa cập nhật',
    notes: contact.notes || '',
    rawPhone: contact.phone || '',
    rawEmail: contact.email || '',
    rawAddress: contact.address || '',
    rawNotes: contact.notes || '',
    customerId: contact.customer_id ?? null,
    customerLinkedAt: contact.customer_linked_at || null,
    customerLinkSource: contact.customer_link_source || null,
    crmCustomer: contact.customer || null,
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
    const stickerUrl = att?.webp_url || att?.url || att?.thumb || att?.sprite_url || null
    if (!isStickerAtt(att) || !stickerUrl)
      continue
    const key = att.sticker_id ? `id:${att.sticker_id}` : `url:${stickerUrl}`
    if (seenStickerKeys.has(key))
      continue
    seenStickerKeys.add(key)
    stickers.push({
      key,
      url: stickerUrl,
      webpUrl: att.webp_url || null,
      spriteUrl: att.sprite_url || null,
      totalFrames: Number(att.total_frames || 0) || null,
      duration: Number(att.duration || 0) || null,
      title: att.title || null,
      stickerId: att.sticker_id ?? null,
    })
  }

  const indexedNonStickerAtts = atts
    .map((att, attachmentIndex) => ({ att, attachmentIndex }))
    .filter(({ att }) => !isStickerAtt(att))

  const isContactCardAtt = a => a.type === 'contact_card' || (a.url === 'https://zaloapp.com' && Boolean(a.title))
  const contactCardAtt = indexedNonStickerAtts.find(({ att }) => isContactCardAtt(att))?.att || null

  const images = indexedNonStickerAtts
    .filter(({ att }) => att && att.type === 'image' && att.url)
    .map(({ att, attachmentIndex }) => {
      const aiVisionSummary = String(att.ai_vision_summary || '').trim()
      const aiVisionSkipped = String(att.ai_vision_skipped || '').trim()

      return {
        attachmentIndex,
        url: att.url,
        name: att.name || '',
        aiVisionSummary,
        aiVisionModel: String(att.ai_vision_model || '').trim(),
        aiVisionAt: att.ai_vision_at || null,
        aiVisionSkipped,
        visionStatus: aiVisionSummary
          ? 'analyzed'
          : (aiVisionSkipped ? 'skipped' : 'pending'),
      }
    })

  const firstFile = indexedNonStickerAtts.find(({ att }) => att && att.type !== 'image' && !isContactCardAtt(att) && att.url)?.att || null

  let fallbackText = ''
  if (!msg.content) {
    if (stickers.length > 0 || images.length > 0 || firstFile || contactCardAtt)
      fallbackText = ''
    else if (msg.message_type === 'sticker')
      fallbackText = '[Sticker]'
    else if (indexedNonStickerAtts.length > 0)
      fallbackText = '[Tệp đính kèm]'
  }

  const isAiSender = msg.sender_type === 'ai_auto' || msg.sender_type === 'ai_agent'
  const senderRole = msg.sender_role || (isAiSender ? 'assistant' : (msg.direction === 'inbound' ? 'customer' : 'staff'))

  const senderRoleLabel = {
    owner: 'Chủ shop (Zalo)',
    assistant: 'Trợ lý AI',
    staff: 'Nhân viên',
    customer: 'Khách hàng',
  }[senderRole] || 'Nhân viên'

  const fallbackName = senderRole === 'assistant'
    ? 'Trợ lý AI'
    : (senderRole === 'owner'
      ? 'Chủ shop'
      : (msg.direction === 'inbound' ? 'Khách hàng' : defaultAgentName))

  return {
    id: msg.id,
    sender: msg.direction === 'inbound' ? 'customer' : 'agent',
    senderType: msg.sender_type,
    senderRole,
    senderRoleLabel,
    senderUid: msg.sender_uid || null,
    senderAvatar: msg.sender_avatar || null,
    senderName: msg.sender_name || fallbackName,
    messageType: msg.message_type,
    text: msg.content || fallbackText,
    replyTo: msg.reply_to
      ? {
        id: msg.reply_to.id || msg.reply_to_message_id || null,
        senderName: msg.reply_to.sender_name || 'Tin nhắn gốc',
        text: msg.reply_to.content || (msg.reply_to.message_type === 'image' ? '[Hình ảnh]' : '[Tệp đính kèm]'),
      }
      : null,
    stickers,
    time: formatOmniShortTime(msg.sent_at || msg.created_at),
    deliveryStatus: msg.delivery_status,
    errorMessage: msg.error_message,
    attachments: (images.length || firstFile || contactCardAtt)
      ? {
        images: images.slice(0, 3),
        allImages: images,
        extraImagesCount: images.length > 3 ? images.length - 3 : 0,
        contactCard: contactCardAtt
          ? {
            title: contactCardAtt.title || msg.content || 'Danh thiếp Zalo',
            phone: contactCardAtt.phone || null,
            avatar: contactCardAtt.thumb || null,
          }
          : null,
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
