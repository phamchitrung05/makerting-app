<!--
  =====================================================================
  CHỨC NĂNG FILE: View chính của trang Inbox Chat đa kênh kết nối API
  thật (`useOmniInboxStore`) theo kiến trúc 3 cột chuẩn Vuexy.
  =====================================================================

  Tải danh sách hội thoại thật từ `/v1/admin/omni-inbox/conversations`,
  đồng bộ chi tiết tin nhắn, cửa sổ phản hồi 24h/48h, gửi tin ra Facebook
  Messenger / Zalo OA qua `SendOutboundMessageJob`, thao tác bản nháp AI
  và cập nhật hồ sơ CRM khách hàng + tags. Các khối chưa có API động ở
  backend (mẫu trả lời nhanh, gợi ý hành động, ghi chú công việc nội bộ)
  giữ nguyên dữ liệu tĩnh từ `omniChatStaticData.js`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - mapConversationToUi(conv): chuẩn hóa model API sang view-model cho 3 cột UI.
  - filterItems / filteredConversations: đếm & lọc hội thoại theo từ khóa và trạng thái.
  - activeMessages / activeAiSmartReplies / activeMetrics / activeHistory: kết hợp dữ liệu thật + fallback tĩnh.
  - loadInitialData() / pollUpdates() / selectConversation(): tải và polling ngầm mỗi 4s.
  - sendMessage() / retryFailedMessage(): gửi tin thật qua API và xử lý retry tin lỗi.
  - handleGenerateAiDraft() / handleApproveAiDraft() / handleDiscardAiDraft(): vòng đời nháp AI.
  - handleUpdateStatus() / handleUpdateAiMode() / handleUpdateOutcome() / handleAddTag() / handleSaveContact().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route query `conversation_id`, dữ liệu store `useOmniInboxStore`, fallback `omniChatStaticData.js`.
  - OUTPUT: Workspace 3 cột tương tác Live Chat thời gian thực với kênh đã kết nối.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import MediaPickerDialog from '@modules/Media/resources/js/components/MediaPickerDialog.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import OmniChatContextSidebar from '../components/chat/OmniChatContextSidebar.vue'
import OmniChatConversation from '../components/chat/OmniChatConversation.vue'
import OmniChatThreadList from '../components/chat/OmniChatThreadList.vue'
import {
  CHAT_AI_NEXT_ACTIONS,
  CHAT_AI_SMART_REPLIES,
  CHAT_AI_SUMMARY,
  CHAT_DEFAULT_AGENT_NAME,
  CHAT_INITIAL_TASKS,
  CHAT_INTERACTION_HISTORY,
  CHAT_METRICS,
  CHAT_QUICK_REPLIES,
  PLATFORM_BRANDS,
  createMessageId,
} from '../data/omniChatStaticData'
import { useOmniInboxStore } from '../stores/omniInbox'
import { useInboxRealtime } from '../composables/useInboxRealtime'

const FALLBACK_POLL_INTERVAL_MS = 30000

const OUTCOME_TO_STATUS = {
  pending: 'Khách hàng tiềm năng',
  escalated: 'Đang đàm phán',
  won: 'Đã chốt đơn',
  lost: 'Ngừng quan tâm',
}

const STATUS_TO_OUTCOME = {
  'Khách hàng tiềm năng': 'pending',
  'Đang đàm phán': 'escalated',
  'Đã chốt đơn': 'won',
  'Ngừng quan tâm': 'lost',
}

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()
const store = useOmniInboxStore()
const userData = useCookie('userData')

const searchChat = ref('')
const activeListFilter = ref('all')
const messageInput = ref('')
const selectedConversationId = ref(null)
const mediaPickerRef = ref(null)
const mediaPickerMode = ref('attach')
const internalTasks = ref(CHAT_INITIAL_TASKS.map(task => ({ ...task })))

let pollTimer = null
let activePollAbort = null

const realtime = useInboxRealtime({
  onEvent: payload => {
    store.applyRealtimeEvent(payload)

    const eventConvId = payload?.message?.conversation_id || payload?.conversation?.id
    if (eventConvId && Number(eventConvId) === Number(selectedConversationId.value))
      store.fetchConversationMedia(eventConvId, { silent: true }).catch(() => {})
  },
  onReconnect: () => {
    if (document.visibilityState === 'visible')
      loadConversations(true)
  },
})

const currentAgentName = computed(() => userData.value?.fullName || userData.value?.name || CHAT_DEFAULT_AGENT_NAME)
const currentAgentAvatar = computed(() => userData.value?.avatar || '')

/**
 * CHỨC NĂNG: Định dạng mốc thời gian ISO sang chuỗi ngắn gọn tiếng Việt (`HH:mm` hoặc `dd/MM`).
 * INPUT: iso (string|null). OUTPUT: string.
 */
function formatShortTime(iso) {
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
 * INPUT: conv (Object). OUTPUT: { text: string, color: string }.
 */
function resolveSlaMeta(conv) {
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
 * INPUT: conv (Object). OUTPUT: Object.
 */
function mapConversationToUi(conv) {
  const platformKey = conv?.channel?.platform || 'facebook_messenger'
  const brand = PLATFORM_BRANDS[platformKey] || PLATFORM_BRANDS.facebook_messenger
  const contact = conv?.contact || {}
  const channel = conv?.channel || {}
  const sla = resolveSlaMeta(conv)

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
    time: formatShortTime(conv.last_message_at || conv.created_at) || '—',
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
    leadBadge: OUTCOME_TO_STATUS[conv.outcome] || 'Khách hàng tiềm năng',
    sentiment: conv.needs_human_attention ? 'Cần lưu ý' : 'Tích cực',
    customerStatus: OUTCOME_TO_STATUS[conv.outcome] || 'Khách hàng tiềm năng',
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

const uiConversations = computed(() => store.conversations.map(mapConversationToUi))

const filterItems = computed(() => {
  const allCount = store.conversationsMeta?.total || uiConversations.value.length

  const unreadCount = store.conversationStats?.unread_total
    ?? uiConversations.value.filter(c => c.unread > 0).length

  const priorityCount = store.conversationStats?.attention_total
    ?? uiConversations.value.filter(c => c.isPriority).length

  const assignedCount = uiConversations.value.filter(c => c.isAssigned).length

  return [
    { key: 'all', label: 'Tất cả', color: 'primary', count: allCount },
    { key: 'unread', label: 'Chưa đọc', color: 'error', count: unreadCount },
    { key: 'priority', label: 'Ưu tiên', color: 'warning', count: priorityCount },
    { key: 'assigned', label: 'Đã gán', color: 'info', count: assignedCount },
  ]
})

const filteredConversations = computed(() => {
  const keyword = searchChat.value.trim().toLowerCase()

  return uiConversations.value.filter(conv => {
    const matchSearch = !keyword
      || conv.name.toLowerCase().includes(keyword)
      || conv.lastMessage.toLowerCase().includes(keyword)
      || (conv.rawPhone && conv.rawPhone.toLowerCase().includes(keyword))

    if (activeListFilter.value === 'unread')
      return matchSearch && conv.unread > 0
    if (activeListFilter.value === 'priority')
      return matchSearch && conv.isPriority
    if (activeListFilter.value === 'assigned')
      return matchSearch && conv.isAssigned

    return matchSearch
  })
})

const selectedConv = computed(() => {
  const active = store.activeConversation
  if (active && active.id === selectedConversationId.value)
    return mapConversationToUi(active)

  return uiConversations.value.find(c => c.id === selectedConversationId.value)
    || uiConversations.value[0]
    || null
})

const activeMessages = computed(() => {
  const rawMessages = store.activeConversation?.id === selectedConv.value?.id
    ? (store.activeConversation?.messages || [])
    : []

  return rawMessages.map(msg => {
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
      senderName: msg.sender_name || (msg.sender_type === 'ai_agent' ? 'AI Agent' : currentAgentName.value),
      messageType: msg.message_type,
      text: msg.content || fallbackText,
      stickers,
      time: formatShortTime(msg.sent_at || msg.created_at),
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
  })
})

const activeAiSummary = computed(() => (
  selectedConv.value?.pendingAiDraftMeta?.summary
  || selectedConv.value?.raw?.escalation_reason
  || CHAT_AI_SUMMARY
))

const activeAiSmartReplies = computed(() => {
  const draft = selectedConv.value?.pendingAiDraftText?.trim()
  if (!draft)
    return CHAT_AI_SMART_REPLIES

  return [
    {
      isRealDraft: true,
      preview: draft.length > 72 ? `${draft.slice(0, 72)}...` : draft,
      fullText: draft,
    },
    ...CHAT_AI_SMART_REPLIES.slice(0, 2),
  ]
})

const activeInteractionHistory = computed(() => {
  const conv = selectedConv.value
  if (!conv)
    return CHAT_INTERACTION_HISTORY

  const realItems = []
  if (conv.raw?.last_customer_message_at) {
    realItems.push({
      id: 'real-last-cus',
      time: formatShortTime(conv.raw.last_customer_message_at),
      text: `Khách nhắn qua ${conv.platformName} (${conv.channelHandle})`,
    })
  }
  if (conv.notes) {
    realItems.push({
      id: 'real-notes',
      time: 'CRM',
      text: conv.notes,
    })
  }

  return realItems.length ? [...realItems, ...CHAT_INTERACTION_HISTORY] : CHAT_INTERACTION_HISTORY
})

const activeMetrics = computed(() => {
  const conv = selectedConv.value
  if (!conv)
    return CHAT_METRICS

  return [
    {
      label: 'Tổng tin nhắn',
      value: String(activeMessages.value.length),
      note: conv.unread > 0 ? `${conv.unread} chưa đọc` : 'Đã đọc hết',
      noteColor: conv.unread > 0 ? 'text-warning' : 'text-success',
    },
    {
      label: 'Chế độ AI',
      value: conv.aiMode === 'ai_auto' ? 'Tự động' : (conv.aiMode === 'ai_draft' ? 'Soạn nháp' : 'Thủ công'),
      note: conv.isAiPaused ? 'Đang tạm dừng' : 'Sẵn sàng',
      noteColor: conv.isAiPaused ? 'text-warning' : 'text-success',
    },
    ...CHAT_METRICS,
    {
      label: 'Độ ưu tiên',
      value: conv.priorityLabel,
      isChip: true,
      chipColor: conv.priorityColor,
    },
  ]
})

/**
 * CHỨC NĂNG: Chọn hội thoại từ cột trái và tải đầy đủ tin nhắn từ backend API.
 * INPUT: convOrId (Object|number). OUTPUT: Promise<void>.
 */
async function selectConversation(convOrId, opts = {}) {
  const id = typeof convOrId === 'object' ? convOrId?.id : convOrId
  if (!id)
    return

  selectedConversationId.value = id
  try {
    await Promise.all([
      store.fetchConversation(id, opts),
      store.fetchConversationMedia(id, { silent: opts.silent, signal: opts.signal }),
    ])
  } catch (err) {
    if (!opts.silent)
      snackbar.error(firstErrorMessage(err) || 'Không tải được chi tiết hội thoại.')
  }
}

/**
 * CHỨC NĂNG: Tải danh sách hội thoại và tùy chọn hệ thống khi mở trang Chat.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function loadConversations(silent = false) {
  try {
    const items = await store.fetchConversations({ per_page: 50 }, {
      silent,
      signal: activePollAbort?.signal,
    })

    const queryId = Number(route.query.conversation_id || 0)
    if (!selectedConversationId.value && items.length) {
      const targetId = items.some(i => i.id === queryId) ? queryId : items[0].id

      await selectConversation(targetId, { silent })
    } else if (selectedConversationId.value) {
      await store.fetchConversation(selectedConversationId.value, {
        silent: true,
        signal: activePollAbort?.signal,
      })
    }
  } catch (err) {
    if (err?.name !== 'AbortError' && !silent)
      snackbar.error(firstErrorMessage(err) || 'Không tải được danh sách hội thoại.')
  }
}

/**
 * CHỨC NĂNG: Gửi tin nhắn thật từ nhân viên qua `POST /conversations/{id}/messages`.
 * INPUT: không (đọc `messageInput.value` và `selectedConv.value`). OUTPUT: Promise<void>.
 */
async function sendMessage() {
  const txt = messageInput.value.trim()
  if (!txt || !selectedConv.value || store.sending)
    return

  try {
    await store.sendMessage(selectedConv.value.id, { content: txt })
    messageInput.value = ''
    await Promise.all([
      store.fetchConversation(selectedConv.value.id, { silent: true }),
      store.fetchConversationMedia(selectedConv.value.id, { silent: true }),
    ])
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Gửi tin nhắn thất bại.')
  }
}

/**
 * CHỨC NĂNG: Thử gửi lại một tin nhắn gửi đi đang ở trạng thái lỗi (`failed`).
 * INPUT: msgId (number). OUTPUT: Promise<void>.
 */
async function retryMessage(msgId) {
  if (!selectedConv.value || !msgId)
    return

  try {
    await store.retryMessage(selectedConv.value.id, msgId)
    snackbar.success('Đã đưa tin nhắn vào hàng đợi gửi lại.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể gửi lại tin nhắn.')
  }
}

/**
 * CHỨC NĂNG: Yêu cầu AI Agent soạn bản nháp gợi ý theo ngữ cảnh thực tế của hội thoại.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleGenerateAiDraft() {
  if (!selectedConv.value || store.aiGenerating)
    return

  try {
    await store.generateAiDraft(selectedConv.value.id)
    await store.fetchConversationMedia(selectedConv.value.id, { silent: true })
    snackbar.success('AI đã soạn xong bản nháp trả lời.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không tạo được gợi ý từ AI.')
  }
}

/**
 * CHỨC NĂNG: Duyệt gửi ngay bản nháp AI đang chờ trên hội thoại.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleApproveAiDraft() {
  if (!selectedConv.value || store.sending)
    return

  try {
    await store.approveAiDraft(selectedConv.value.id)
    await store.fetchConversationMedia(selectedConv.value.id, { silent: true })
    snackbar.success('Đã duyệt và gửi phản hồi AI tới khách hàng.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không duyệt gửi được bản nháp AI.')
  }
}

/**
 * CHỨC NĂNG: Hủy bỏ bản nháp AI đang chờ trên hội thoại.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleDiscardAiDraft() {
  if (!selectedConv.value)
    return

  try {
    await store.discardAiDraft(selectedConv.value.id)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không hủy được bản nháp AI.')
  }
}

/**
 * CHỨC NĂNG: Chèn nội dung câu trả lời gợi ý vào ô soạn tin nhắn.
 * INPUT: reply (Object). OUTPUT: void.
 */
function useSmartReply(reply) {
  if (reply?.fullText)
    messageInput.value = reply.fullText
}

/**
 * CHỨC NĂNG: Gắn thêm tag mới vào hội thoại qua API `PATCH /conversations/{id}`.
 * INPUT: tagName (string). OUTPUT: Promise<void>.
 */
async function addCustomerTag(tagName) {
  if (!selectedConv.value)
    return

  const cleanTag = String(tagName || '').trim()
  if (!cleanTag)
    return

  try {
    await store.updateConversation(selectedConv.value.id, {
      tag_ids: selectedConv.value.tagIds || [],
      new_tags: [cleanTag],
    })
    snackbar.success(`Đã gắn thẻ "${cleanTag}".`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể gắn thẻ mới.')
  }
}

/**
 * CHỨC NĂNG: Cập nhật kết quả/trạng thái khách hàng (`outcome`) qua API backend.
 * INPUT: status (string). OUTPUT: Promise<void>.
 */
async function updateCustomerStatus(status) {
  if (!selectedConv.value || !status)
    return

  const outcome = STATUS_TO_OUTCOME[status]
  if (!outcome)
    return

  try {
    await store.updateConversation(selectedConv.value.id, { outcome })
    snackbar.success(`Đã cập nhật trạng thái khách hàng: ${status}.`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không cập nhật được trạng thái khách hàng.')
  }
}

/**
 * CHỨC NĂNG: Cập nhật trạng thái xử lý hội thoại (`open` | `pending` | `resolved` | `spam`).
 * INPUT: status (string). OUTPUT: Promise<void>.
 */
async function updateConversationStatus(status) {
  if (!selectedConv.value || !status)
    return

  try {
    await store.updateConversation(selectedConv.value.id, { status })
    snackbar.success('Đã cập nhật trạng thái hội thoại.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không cập nhật được trạng thái hội thoại.')
  }
}

/**
 * CHỨC NĂNG: Đổi chế độ AI (`ai_draft` | `ai_auto` | `human_takeover`) cho hội thoại.
 * INPUT: aiMode (string). OUTPUT: Promise<void>.
 */
async function updateConversationAiMode(aiMode) {
  if (!selectedConv.value || !aiMode)
    return

  try {
    await store.updateConversation(selectedConv.value.id, { ai_mode: aiMode })
    snackbar.success('Đã chuyển chế độ điều phối AI.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không đổi được chế độ AI.')
  }
}

/**
 * CHỨC NĂNG: Lưu thông tin CRM liên hệ khách hàng (`phone`, `email`, `address`, `notes`) lên backend.
 * INPUT: contactPayload (Object). OUTPUT: Promise<void>.
 */
async function saveCustomerContact(contactPayload) {
  if (!selectedConv.value)
    return

  try {
    await store.updateConversation(selectedConv.value.id, { contact: contactPayload })
    snackbar.success('Đã lưu thông tin khách hàng.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không lưu được thông tin khách hàng.')
  }
}

/**
 * CHỨC NĂNG: Thêm công việc / ghi chú nội bộ mới vào danh sách tĩnh UI.
 * INPUT: title (string). OUTPUT: void.
 */
function addInternalTask(title) {
  internalTasks.value.push({
    id: createMessageId(),
    title,
    time: 'Vừa xong',
    done: false,
  })
}

/**
 * CHỨC NĂNG: Đảo trạng thái hoàn thành của công việc nội bộ UI.
 * INPUT: taskId (number). OUTPUT: void.
 */
function toggleInternalTask(taskId) {
  const target = internalTasks.value.find(item => item.id === taskId)
  if (target)
    target.done = !target.done
}

/**
 * CHỨC NĂNG: Điều hướng sang trang quản lý Kênh kết nối OmniInbox.
 * INPUT: không. OUTPUT: void.
 */
function goToChannels() {
  router.push({ name: 'admin-omni-inbox-channels' })
}

async function refreshConversationMedia() {
  if (!selectedConv.value)
    return

  try {
    await store.fetchConversationMedia(selectedConv.value.id)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không tải được danh sách media hội thoại.')
  }
}

function openMediaPicker(mode = 'attach') {
  if (!selectedConv.value)
    return

  mediaPickerMode.value = mode
  mediaPickerRef.value?.open()
}

async function onMediaPickerSelected(assets) {
  const convId = selectedConv.value?.id
  const picked = (Array.isArray(assets) ? assets : []).filter(a => a?.id)
  if (!convId || !picked.length)
    return

  try {
    if (mediaPickerMode.value === 'send') {
      for (const asset of picked) {
        await store.sendMessage(convId, { media_asset_id: asset.id })
      }
      await Promise.all([
        store.fetchConversation(convId, { silent: true }),
        store.fetchConversationMedia(convId, { silent: true }),
      ])
      snackbar.success(`Đã gửi ${picked.length} ảnh cho khách hàng.`)
    } else {
      for (const asset of picked) {
        await store.attachConversationMedia(convId, { media_asset_id: asset.id, slot: 'sent' })
      }
      snackbar.success(`Đã thêm ${picked.length} ảnh vào tab Media của hội thoại.`)
    }
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không xử lý được ảnh đã chọn.')
  }
}

async function sendMediaFromTab(item) {
  const convId = selectedConv.value?.id
  if (!convId || !item || store.sending)
    return

  try {
    if (item.media_asset_id)
      await store.sendMessage(convId, { media_asset_id: item.media_asset_id })
    else if (item.url)
      await store.sendMessage(convId, { image_url: item.url })
    else
      return

    await Promise.all([
      store.fetchConversation(convId, { silent: true }),
      store.fetchConversationMedia(convId, { silent: true }),
    ])
    snackbar.success('Đã đưa ảnh vào hàng đợi gửi cho khách hàng.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không gửi được ảnh cho khách hàng.')
  }
}

async function saveInboundMediaItem(item) {
  const convId = selectedConv.value?.id
  if (!convId || !item?.message_id || !item?.url)
    return

  try {
    await store.saveInboundConversationMedia(convId, {
      message_id: item.message_id,
      url: item.url,
    }, item.key)
    snackbar.success('Đã lưu ảnh khách gửi vào thư viện Media.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không lưu được ảnh khách gửi.')
  }
}

watch(
  () => route.query.conversation_id,
  async newId => {
    const id = Number(newId || 0)
    if (id && id !== selectedConversationId.value)
      await selectConversation(id)
  },
)

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions(),
    store.fetchChannels(),
  ])
  await loadConversations(false)
  realtime.connect()

  // Chỉ chạy fallback polling thưa (30s) khi WebSocket chưa kết nối được.
  pollTimer = window.setInterval(() => {
    if (document.visibilityState !== 'visible' || realtime.isConnected.value)
      return

    activePollAbort?.abort()
    activePollAbort = new AbortController()
    loadConversations(true)
  }, FALLBACK_POLL_INTERVAL_MS)
})

onBeforeUnmount(() => {
  if (pollTimer)
    clearInterval(pollTimer)
  activePollAbort?.abort()
  realtime.disconnect()
})
</script>

<template>
  <!-- Khung Workspace 3 cột cố định viewport chuẩn Mục 5 -->
  <VLayout
    class="omni-chat-layout"
    style="z-index: 0"
  >
    <VMain class="omni-chat-main">
      <VCard
        flat
        class="omni-chat-card h-100 d-flex flex-column"
      >
        <VProgressLinear
          v-if="store.conversationsLoading"
          indeterminate
          color="primary"
        />

        <VRow
          no-gutters
          class="flex-grow-1 omni-chat-row"
        >
          <OmniChatThreadList
            :conversations="filteredConversations"
            :total-raw-count="uiConversations.length"
            :selected-id="selectedConv?.id || null"
            :search="searchChat"
            :active-filter="activeListFilter"
            :filter-items="filterItems"
            @update:search="searchChat = $event"
            @update:active-filter="activeListFilter = $event"
            @select="selectConversation"
            @refresh="loadConversations(false)"
            @connect-channel="goToChannels"
          />

          <OmniChatConversation
            :conversation="selectedConv"
            :messages="activeMessages"
            :message-input="messageInput"
            :sending="store.sending"
            :ai-generating="store.aiGenerating"
            :quick-replies="CHAT_QUICK_REPLIES"
            :ai-smart-replies="activeAiSmartReplies"
            :agent-avatar="currentAgentAvatar"
            :agent-name="currentAgentName"
            @update:message-input="messageInput = $event"
            @send="sendMessage"
            @retry-message="retryMessage"
            @use-smart-reply="useSmartReply"
            @generate-ai-draft="handleGenerateAiDraft"
            @approve-ai-draft="handleApproveAiDraft"
            @discard-ai-draft="handleDiscardAiDraft"
            @update-status="updateConversationStatus"
            @update-ai-mode="updateConversationAiMode"
            @connect-channel="goToChannels"
            @open-composer-media="openMediaPicker('send')"
          />

          <OmniChatContextSidebar
            :conversation="selectedConv"
            :customer-tags="selectedConv?.tags || []"
            :customer-status="selectedConv?.customerStatus || 'Khách hàng tiềm năng'"
            :ai-summary="activeAiSummary"
            :ai-next-actions="CHAT_AI_NEXT_ACTIONS"
            :ai-smart-replies="activeAiSmartReplies"
            :internal-tasks="internalTasks"
            :interaction-history="activeInteractionHistory"
            :metrics="activeMetrics"
            :media-items="store.conversationMedia.items"
            :media-counts="store.conversationMedia.counts"
            :media-loading="store.conversationMediaLoading"
            :saving-media-key="store.savingInboundMediaKey"
            :sending="store.sending"
            @update:customer-status="updateCustomerStatus"
            @add-tag="addCustomerTag"
            @save-contact="saveCustomerContact"
            @use-smart-reply="useSmartReply"
            @add-task="addInternalTask"
            @toggle-task="toggleInternalTask"
            @refresh-media="refreshConversationMedia"
            @open-media-picker="openMediaPicker('attach')"
            @send-media="sendMediaFromTab"
            @save-inbound-media="saveInboundMediaItem"
          />
        </VRow>
      </VCard>
    </VMain>

    <MediaPickerDialog
      ref="mediaPickerRef"
      multiple
      :allowed-kinds="['image']"
      :title="mediaPickerMode === 'send' ? 'Chọn ảnh gửi cho khách hàng' : 'Chọn hoặc tạo ảnh cho hội thoại'"
      @select="onMediaPickerSelected"
    />
  </VLayout>
</template>

<style lang="scss" scoped>
@use "@styles/variables/vuetify";
@use "@core-scss/base/mixins";

.omni-chat-layout {
  border-radius: vuetify.$card-border-radius;

  @include mixins.elevation(vuetify.$card-elevation);
}

@media (min-width: 960px) {
  .omni-chat-layout {
    overflow: hidden !important;
    block-size: 100%;
    max-block-size: 100%;
  }

  .omni-chat-main {
    display: flex;
    overflow: hidden;
    flex: 1 1 0;
    flex-direction: column;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
  }

  .omni-chat-card,
  .omni-chat-row {
    overflow: hidden;
    flex: 1 1 0;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
  }

  :deep(.omni-chat-col) {
    overflow: hidden;
    block-size: 100%;
    max-block-size: 100%;
    min-block-size: 0;
  }

  :deep(.omni-chat-scroll),
  :deep(.omni-chat-scroll-full) {
    flex: 1 1 0;
    block-size: 100%;
    min-block-size: 0;
  }
}

@media (max-width: 959.98px) {
  :deep(.omni-chat-scroll) {
    max-block-size: 460px;
  }
}

.min-w-0 {
  min-inline-size: 0;
}
</style>
