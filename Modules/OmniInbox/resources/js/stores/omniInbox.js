/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý state Kênh kết nối & Hội thoại Live Chat.
 * =====================================================================
 *
 * Trung tâm state dùng chung giữa `InboxChannelList`, `ChannelConnectDialog`
 * và `OmniChatWorkspace`: lưu options, danh sách kênh, danh sách hội thoại,
 * hội thoại đang mở và các cờ loading/saving/aiGenerating.
 *
 * CÁC HÀM/ACTION TRONG FILE:
 * - fetchOptions(force): tải và cache metadata nền tảng, style và default settings.
 * - fetchChannels / createChannel / updateChannel / deleteChannel / testChannel: quản lý kênh.
 * - startChannelQr / pollChannelQrStatus / restoreChannelQr / disconnectChannelQr: quản lý phiên QR Zalo Cá nhân.
 * - setSelectedChannelId(channelId): cập nhật bộ lọc tài khoản kênh đang chọn (Single Source of Truth).
 * - fetchConversations / fetchConversation / updateConversation: tải & cập nhật hội thoại.
 * - sendMessage / retryMessage: gửi tin nhắn và đồng bộ lạc quan vào `activeConversation`.
 * - syncUpdatedConversation: đồng bộ hội thoại vừa thay đổi vào cả danh sách và khung chi tiết.
 * - generateAiDraft / approveAiDraft / discardAiDraft: thao tác bản nháp AI.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : Gọi actions từ các component Vue của OmniInbox.
 * - OUTPUT: Reactive state + Promise dữ liệu trả về từ `omniInboxApi`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { ref } from 'vue'
import { omniInboxApi } from '../services/omniInboxApi'

export const useOmniInboxStore = defineStore('omniInbox', () => {
  const options = ref(null)
  const channels = ref([])
  const selectedChannelId = ref(null)
  const channelsLoading = ref(false)
  const channelSaving = ref(false)

  const conversations = ref([])

  const conversationsMeta = ref({
    current_page: 1,
    last_page: 1,
    per_page: 25,
    total: 0,
  })

  const conversationStats = ref({
    unread_total: 0,
    attention_total: 0,
  })

  function emptyConversationMedia() {
    return { items: [], counts: { all: 0, ai: 0, staff: 0, customer: 0 } }
  }

  function emptyConversationMembers() {
    return { group: null, members: [], total: 0, source: 'idle' }
  }

  function emptyConversationQaExamples() {
    return {
      items: [],
      candidates: [],
      episodes: [],
      counts: { all: 0, pending: 0, approved: 0, candidates: 0, episodes: 0 },
      last_learned_message_id: null,
    }
  }

  const conversationsLoading = ref(false)
  const activeConversation = ref(null)
  const activeLoading = ref(false)
  const loadingOlderMessages = ref(false)
  let olderMessagesRequestSeq = 0
  const sending = ref(false)
  const analyzingImageKey = ref('')
  const markingSeen = ref(false)
  const customerSyncing = ref(false)
  const typingByConversation = ref({})
  const typingTimers = new Map()
  const aiGenerating = ref(false)
  const aiInsightsRefreshing = ref(false)
  const rollingSummaryRefreshing = ref(false)
  const workChecklistSaving = ref(false)
  const noteSaving = ref(false)
  const conversationMedia = ref(emptyConversationMedia())
  const activeMediaConversationId = ref(null)
  let mediaRequestSeq = 0
  const conversationMediaLoading = ref(false)
  const savingInboundMediaKey = ref('')
  const conversationMembers = ref(emptyConversationMembers())
  const activeMembersConversationId = ref(null)
  let membersRequestSeq = 0
  const conversationMembersLoading = ref(false)
  const conversationQaExamples = ref(emptyConversationQaExamples())
  const activeQaConversationId = ref(null)
  let qaRequestSeq = 0
  const conversationQaLoading = ref(false)
  const conversationQaDistilling = ref(false)
  const qaExampleBusyId = ref(null)
  const qaCandidateBusyId = ref(null)

  function resetConversationMedia() {
    mediaRequestSeq++
    activeMediaConversationId.value = null
    conversationMedia.value = emptyConversationMedia()
  }

  function resetConversationMembers() {
    membersRequestSeq++
    activeMembersConversationId.value = null
    conversationMembers.value = emptyConversationMembers()
  }

  function resetConversationQaExamples() {
    qaRequestSeq++
    activeQaConversationId.value = null
    conversationQaExamples.value = emptyConversationQaExamples()
  }

  /**
   * CHỨC NĂNG: Tải cấu hình options OmniInbox (có cache nếu không truyền `force = true`).
   * INPUT: force (boolean). OUTPUT: Promise<Object>. SIDE EFFECT: cập nhật `options`.
   */
  async function fetchOptions(force = false) {
    if (options.value && !force)
      return options.value

    options.value = await omniInboxApi.options()

    return options.value
  }

  /**
   * CHỨC NĂNG: Tải danh sách kênh kết nối từ API.
   * INPUT: params (Object), opts (Object). OUTPUT: Promise<Array>. SIDE EFFECT: cập nhật `channels` & `channelsLoading`.
   */
  async function fetchChannels(params = {}, opts = {}) {
    channelsLoading.value = true
    try {
      const data = await omniInboxApi.listChannels(params, opts)

      channels.value = Array.isArray(data?.items) ? data.items : []

      return channels.value
    } finally {
      channelsLoading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tạo kênh kết nối mới và đưa lên đầu danh sách `channels`.
   * INPUT: payload (Object). OUTPUT: Promise<Object>. SIDE EFFECT: cập nhật `channels` & `channelSaving`.
   */
  async function createChannel(payload) {
    channelSaving.value = true
    try {
      const created = await omniInboxApi.createChannel(payload)
      if (created?.id)
        channels.value = [created, ...channels.value.filter(c => c.id !== created.id)]

      return created
    } finally {
      channelSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật cấu hình kênh kết nối và thay thế item tương ứng trong store.
   * INPUT: id (number), payload (Object). OUTPUT: Promise<Object>. SIDE EFFECT: cập nhật `channels` & `channelSaving`.
   */
  async function updateChannel(id, payload) {
    channelSaving.value = true
    try {
      const updated = await omniInboxApi.updateChannel(id, payload)
      if (updated?.id) {
        const idx = channels.value.findIndex(c => c.id === updated.id)
        if (idx !== -1)
          channels.value.splice(idx, 1, updated)
      }

      return updated
    } finally {
      channelSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Xóa mềm kênh kết nối và loại bỏ khỏi danh sách local `channels`.
   * INPUT: id (number). OUTPUT: Promise<void>. SIDE EFFECT: gọi DELETE API và lọc `channels`.
   */
  async function deleteChannel(id) {
    await omniInboxApi.deleteChannel(id)
    channels.value = channels.value.filter(c => c.id !== Number(id))
  }

  /**
   * CHỨC NĂNG: Kiểm tra kết nối API nền tảng của kênh và cập nhật thông tin mới nhất vào store.
   * INPUT: id (number). OUTPUT: Promise<Object>. SIDE EFFECT: cập nhật `channels` nếu API trả về `channel`.
   */
  async function testChannel(id) {
    const res = await omniInboxApi.testChannel(id)
    if (res?.channel?.id) {
      const idx = channels.value.findIndex(c => c.id === res.channel.id)
      if (idx !== -1)
        channels.value.splice(idx, 1, res.channel)
    }

    return res
  }

  /**
   * CHỨC NĂNG: Lấy URL chuyển hướng ủy quyền OAuth cho kênh (như Zalo OA).
   * INPUT: id (number). OUTPUT: Promise<{ redirect_url: string, state: string, callback_url: string }>.
   */
  async function requestChannelOAuthUrl(id) {
    return omniInboxApi.oauthRedirect(id)
  }

  /**
   * CHỨC NĂNG: Đồng bộ bản ghi kênh vừa cập nhật vào danh sách `channels` theo ID.
   * INPUT: channel (Object|null). OUTPUT: void. SIDE EFFECT: cập nhật phần tử tương ứng trong `channels`.
   */
  function syncChannelInList(channel) {
    if (!channel?.id)
      return

    const idx = channels.value.findIndex(c => c.id === channel.id)
    if (idx !== -1)
      channels.value.splice(idx, 1, channel)
  }

  /**
   * CHỨC NĂNG: Gọi endpoint thao tác kênh trả `{ channel, ... }` và đồng bộ ngay vào store.
   * INPUT: promiseFn (() => Promise<Object>). OUTPUT: Promise<Object>.
   */
  async function executeChannelSyncAction(promiseFn) {
    const res = await promiseFn()

    syncChannelInList(res?.channel)

    return res
  }

  /**
   * CHỨC NĂNG: Ép làm mới Access Token cho kênh OAuth và đồng bộ bản ghi kênh trong store.
   * INPUT: id (number). OUTPUT: Promise<Object>. SIDE EFFECT: cập nhật `channels` nếu API trả về `channel`.
   */
  async function refreshChannelToken(id) {
    return executeChannelSyncAction(() => omniInboxApi.refreshChannelToken(id))
  }

  /**
   * CHỨC NĂNG: Bắt đầu tạo mã QR đăng nhập Zalo Cá nhân và đồng bộ thông tin kênh trong store.
   * INPUT: id (number). OUTPUT: Promise<{ qr: Object, channel: Object }>.
   */
  async function startChannelQr(id) {
    return executeChannelSyncAction(() => omniInboxApi.startChannelQr(id))
  }

  /**
   * CHỨC NĂNG: Poll trạng thái quét QR Zalo Cá nhân và tự cập nhật kênh khi chuyển sang `active`.
   * INPUT: id (number), opts ({ signal?: AbortSignal }). OUTPUT: Promise<{ session: Object, channel: Object }>.
   */
  async function pollChannelQrStatus(id, opts = {}) {
    return executeChannelSyncAction(() => omniInboxApi.pollChannelQrStatus(id, opts))
  }

  /**
   * CHỨC NĂNG: Khôi phục phiên Zalo Cá nhân đã lưu Vault sang `zca-bridge` và đồng bộ store.
   * INPUT: id (number). OUTPUT: Promise<{ session: Object, channel: Object }>.
   */
  async function restoreChannelQr(id) {
    return executeChannelSyncAction(() => omniInboxApi.restoreChannelQr(id))
  }

  /**
   * CHỨC NĂNG: Ngắt phiên Zalo Cá nhân hiện tại và cập nhật trạng thái kênh về `disconnected`.
   * INPUT: id (number). OUTPUT: Promise<{ session: Object, channel: Object }>.
   */
  async function disconnectChannelQr(id) {
    return executeChannelSyncAction(() => omniInboxApi.disconnectChannelQr(id))
  }

  /**
   * CHỨC NĂNG: Cập nhật ID kênh kết nối đang lọc ở màn hình Live Chat (`null` = tất cả kênh).
   * INPUT: channelId (number|string|null). OUTPUT: void. SIDE EFFECT: cập nhật `selectedChannelId`.
   */
  function setSelectedChannelId(channelId) {
    const parsed = channelId === null || channelId === undefined || channelId === ''
      ? null
      : Number(channelId)

    selectedChannelId.value = Number.isFinite(parsed) && parsed > 0 ? parsed : null
  }

  /**
   * CHỨC NĂNG: Tải danh sách hội thoại phân trang (hỗ trợ `opts.silent` khi polling ngầm).
   * INPUT: params (Object), opts ({ silent?: boolean, signal?: AbortSignal }).
   * OUTPUT: Promise<Array>. SIDE EFFECT: cập nhật `conversations`, `conversationsMeta`, `conversationStats`.
   */
  async function fetchConversations(params = {}, opts = {}) {
    if (!opts.silent)
      conversationsLoading.value = true
    try {
      const data = await omniInboxApi.listConversations(params, { signal: opts.signal })

      conversations.value = Array.isArray(data?.items) ? data.items : []
      if (data?.meta)
        conversationsMeta.value = data.meta
      if (data?.stats)
        conversationStats.value = data.stats

      return conversations.value
    } finally {
      if (!opts.silent)
        conversationsLoading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Hợp nhất danh sách tin nhắn mới tải với các tin cũ hơn đã cuộn đọc trước đó của cùng hội thoại,
   * tránh bị mất lịch sử tin cũ mỗi khi polling/gửi tin/cập nhật tải lại `showConversation`.
   * INPUT: existingConv (Object|null), incomingDetail (Object).
   * OUTPUT: { messages: Array, has_more_messages: boolean }.
   */
  function mergeActiveConversationMessages(existingConv, incomingDetail) {
    const incomingMsgs = Array.isArray(incomingDetail?.messages) ? incomingDetail.messages : []
    const isSameConversation = existingConv?.id && Number(existingConv.id) === Number(incomingDetail?.id)

    if (!isSameConversation) {
      return {
        messages: incomingMsgs,
        has_more_messages: Boolean(incomingDetail?.has_more_messages),
      }
    }

    const existingMsgs = Array.isArray(existingConv.messages) ? existingConv.messages : []
    if (!existingMsgs.length || !incomingMsgs.length) {
      return {
        messages: incomingMsgs.length ? incomingMsgs : existingMsgs,
        has_more_messages: incomingMsgs.length
          ? Boolean(incomingDetail?.has_more_messages)
          : Boolean(existingConv.has_more_messages),
      }
    }

    const minIncomingId = Math.min(...incomingMsgs.map(m => Number(m?.id || 0)).filter(id => id > 0))

    const preservedOlder = Number.isFinite(minIncomingId)
      ? existingMsgs.filter(m => Number(m?.id || 0) > 0 && Number(m.id) < minIncomingId)
      : []

    if (!preservedOlder.length) {
      return {
        messages: incomingMsgs,
        has_more_messages: Boolean(incomingDetail?.has_more_messages),
      }
    }

    const byId = new Map()
    for (const msg of [...preservedOlder, ...incomingMsgs]) {
      if (msg?.id !== undefined && msg?.id !== null)
        byId.set(Number(msg.id), msg)
    }

    const merged = Array.from(byId.values()).sort((a, b) => Number(a.id) - Number(b.id))

    return {
      messages: merged,
      has_more_messages: Boolean(existingConv.has_more_messages),
    }
  }

  /**
   * CHỨC NĂNG: Tải chi tiết 1 hội thoại (kèm N tin nhắn mới nhất theo cấu hình) và đồng bộ state.
   * INPUT: id (number), opts ({ silent?: boolean, signal?: AbortSignal, markSeen?: boolean }).
   * OUTPUT: Promise<Object>. SIDE EFFECT: cập nhật `activeConversation` và `conversations`.
   */
  async function fetchConversation(id, opts = {}) {
    const isSwitching = activeConversation.value?.id && Number(activeConversation.value.id) !== Number(id)
    if (isSwitching) {
      olderMessagesRequestSeq++
      loadingOlderMessages.value = false
    }

    if (!opts.silent)
      activeLoading.value = true
    try {
      const detail = await omniInboxApi.showConversation(id, {
        signal: opts.signal,
        markSeen: opts.markSeen,
      })

      const mergedMsgState = mergeActiveConversationMessages(activeConversation.value, detail)

      activeConversation.value = {
        ...detail,
        messages: mergedMsgState.messages,
        has_more_messages: mergedMsgState.has_more_messages,
      }
      if (detail?.id) {
        const idx = findConversationGroupIndex(detail)
        if (idx !== -1) {
          const existing = conversations.value[idx]
          if (existing.id === detail.id) {
            conversations.value.splice(idx, 1, { ...existing, ...detail })
          } else {
            conversations.value.splice(idx, 1, {
              ...existing,
              merged_group_key: detail.merged_group_key ?? existing.merged_group_key,
              merged_unread_count: detail.merged_unread_count ?? existing.merged_unread_count,
              merged_needs_human_attention: detail.merged_needs_human_attention ?? existing.merged_needs_human_attention,
              linked_threads: Array.isArray(detail.linked_threads) ? detail.linked_threads : existing.linked_threads,
            })
          }
        }
      }

      return activeConversation.value
    } finally {
      if (!opts.silent)
        activeLoading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tự động tải thêm đợt tin nhắn cũ hơn (cursor `before_id`) và chèn lên đầu `activeConversation.messages`.
   * INPUT: conversationId (number).
   * OUTPUT: Promise<Array> danh sách tin nhắn cũ vừa tải thêm.
   */
  async function loadOlderMessages(conversationId) {
    const convId = Number(conversationId || activeConversation.value?.id || 0)
    if (!convId || loadingOlderMessages.value)
      return []

    const active = activeConversation.value
    if (!active || Number(active.id) !== convId || !active.has_more_messages)
      return []

    const currentMsgs = Array.isArray(active.messages) ? active.messages : []
    const oldestId = Number(currentMsgs[0]?.id || 0)
    if (oldestId <= 0)
      return []

    const seq = ++olderMessagesRequestSeq

    loadingOlderMessages.value = true
    try {
      const res = await omniInboxApi.listMessages(convId, { before_id: oldestId })

      if (seq !== olderMessagesRequestSeq || Number(activeConversation.value?.id) !== convId)
        return []

      const olderItems = Array.isArray(res?.items) ? res.items : []

      const latestCurrent = Array.isArray(activeConversation.value.messages)
        ? activeConversation.value.messages
        : []

      const byId = new Map()
      for (const msg of [...olderItems, ...latestCurrent]) {
        if (msg?.id !== undefined && msg?.id !== null)
          byId.set(Number(msg.id), msg)
      }

      const merged = Array.from(byId.values()).sort((a, b) => Number(a.id) - Number(b.id))

      activeConversation.value = {
        ...activeConversation.value,
        messages: merged,
        has_more_messages: Boolean(res?.has_more),
      }

      return olderItems
    } finally {
      if (seq === olderMessagesRequestSeq)
        loadingOlderMessages.value = false
    }
  }

  /**
   * CHỨC NĂNG: Đánh dấu nhân viên đã xem hội thoại tới tin mới nhất (đẩy `staff_last_seen_message_id`).
   * INPUT: id (number), upToMessageId (number|null). OUTPUT: Promise<Object>.
   */
  async function markConversationSeen(id, upToMessageId = null) {
    markingSeen.value = true
    try {
      const updated = await omniInboxApi.markConversationSeen(id, upToMessageId)
      if (updated?.id)
        syncUpdatedConversation(updated)

      return updated
    } finally {
      markingSeen.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật metadata/CRM/tags của hội thoại và đồng bộ lại state local.
   * INPUT: id (number), payload (Object). OUTPUT: Promise<Object>.
   */
  async function updateConversation(id, payload) {
    const updated = await omniInboxApi.updateConversation(id, payload)
    if (activeConversation.value?.id === id) {
      const mergedMsgState = mergeActiveConversationMessages(activeConversation.value, updated)

      activeConversation.value = {
        ...updated,
        messages: mergedMsgState.messages,
        has_more_messages: mergedMsgState.has_more_messages,
      }
    }
    if (updated?.id) {
      const idx = conversations.value.findIndex(c => c.id === updated.id)
      if (idx !== -1)
        conversations.value.splice(idx, 1, { ...conversations.value[idx], ...updated })
    }

    return updated
  }

  /**
   * CHỨC NĂNG: Gửi tin nhắn nhân viên qua API và nối ngay vào `activeConversation.messages`.
   * INPUT: conversationId (number), payload (Object). OUTPUT: Promise<Object>. SIDE EFFECT: bật/tắt `sending`.
   */
  async function sendMessage(conversationId, payload) {
    sending.value = true
    try {
      const msg = await omniInboxApi.sendMessage(conversationId, payload)
      if (activeConversation.value?.id === conversationId) {
        const currentMsgs = Array.isArray(activeConversation.value.messages)
          ? activeConversation.value.messages
          : []

        const exists = msg?.id ? currentMsgs.some(m => m.id === msg.id) : false

        activeConversation.value = {
          ...activeConversation.value,
          unread_count: 0,
          last_message_preview: msg?.content || '[Đã gửi hình ảnh]',
          last_message_at: msg?.sent_at || new Date().toISOString(),
          messages: exists
            ? currentMsgs.map(m => (m.id === msg.id ? msg : m))
            : [...currentMsgs, msg],
        }
      }

      return msg
    } finally {
      sending.value = false
    }
  }

  /**
   * CHỨC NĂNG: Gửi lại tin nhắn lỗi và cập nhật bản ghi tin nhắn mới trong `activeConversation`.
   * INPUT: conversationId (number), messageId (number). OUTPUT: Promise<Object>.
   */
  async function retryMessage(conversationId, messageId) {
    const msg = await omniInboxApi.retryMessage(conversationId, messageId)
    if (activeConversation.value?.id === conversationId && Array.isArray(activeConversation.value.messages)) {
      const idx = activeConversation.value.messages.findIndex(m => m.id === messageId)
      if (idx !== -1)
        activeConversation.value.messages.splice(idx, 1, msg)
    }

    return msg
  }

  /**
   * CHỨC NĂNG: Yêu cầu AI Vision đọc thủ công 1 ảnh đính kèm và cập nhật ngay tin nhắn tương ứng trong `activeConversation`.
   * INPUT: conversationId (number), messageId (number), attachmentIndex (number), force (boolean).
   * OUTPUT: Promise<Object> tin nhắn đã cập nhật `ai_vision_*`.
   */
  async function analyzeMessageImage(conversationId, messageId, attachmentIndex, force = false) {
    const key = `${messageId}:${attachmentIndex}`

    analyzingImageKey.value = key
    try {
      const msg = await omniInboxApi.analyzeMessageImage(conversationId, messageId, {
        attachment_index: attachmentIndex,
        force: Boolean(force),
      })

      if (msg?.id && activeConversation.value?.id === conversationId && Array.isArray(activeConversation.value.messages)) {
        const nextMessages = [...activeConversation.value.messages]
        const idx = nextMessages.findIndex(m => m.id === msg.id)
        if (idx !== -1) {
          nextMessages.splice(idx, 1, msg)
          activeConversation.value = {
            ...activeConversation.value,
            messages: nextMessages,
          }
        }
      }

      return msg
    } finally {
      if (analyzingImageKey.value === key)
        analyzingImageKey.value = ''
    }
  }

  /**
   * CHỨC NĂNG: Tìm chỉ mục dòng đại diện trong `conversations` cùng ID hoặc cùng nhóm SĐT (`merged_group_key` / `linked_threads`).
   * INPUT: target (Object). OUTPUT: number (`-1` nếu chưa tồn tại).
   */
  function findConversationGroupIndex(target) {
    if (!target?.id)
      return -1

    const targetGroupKey = typeof target.merged_group_key === 'string' && target.merged_group_key.startsWith('phone:')
      ? target.merged_group_key
      : ''

    return conversations.value.findIndex(item => {
      if (item.id === target.id)
        return true
      if (targetGroupKey && item.merged_group_key === targetGroupKey)
        return true

      return Array.isArray(item.linked_threads)
        && item.linked_threads.some(thread => Number(thread.id) === Number(target.id))
    })
  }

  /**
   * CHỨC NĂNG: Kiểm tra 2 bản ghi hội thoại có thuộc cùng nhóm SĐT đã gộp hay không.
   * INPUT: a (Object|null), b (Object|null). OUTPUT: boolean.
   */
  function isSamePhoneGroup(a, b) {
    if (!a || !b)
      return false
    if (a.id === b.id)
      return true

    const keyA = typeof a.merged_group_key === 'string' && a.merged_group_key.startsWith('phone:') ? a.merged_group_key : ''
    const keyB = typeof b.merged_group_key === 'string' && b.merged_group_key.startsWith('phone:') ? b.merged_group_key : ''
    if (keyA && keyB && keyA === keyB)
      return true

    return Array.isArray(a.linked_threads) && a.linked_threads.some(t => Number(t.id) === Number(b.id))
  }

  /**
   * CHỨC NĂNG: Đồng bộ bản ghi hội thoại mới cập nhật vào cả `activeConversation` và mảng `conversations` (hỗ trợ nhóm gộp SĐT).
   * INPUT: updated (Object). OUTPUT: void.
   */
  function syncUpdatedConversation(updated) {
    if (!updated?.id)
      return

    if (activeConversation.value?.id === updated.id) {
      const mergedMsgState = Array.isArray(updated.messages)
        ? mergeActiveConversationMessages(activeConversation.value, updated)
        : {
          messages: activeConversation.value.messages,
          has_more_messages: Boolean(activeConversation.value.has_more_messages),
        }

      activeConversation.value = {
        ...activeConversation.value,
        ...updated,
        messages: mergedMsgState.messages,
        has_more_messages: mergedMsgState.has_more_messages,
      }
    } else if (isSamePhoneGroup(activeConversation.value, updated)) {
      activeConversation.value = {
        ...activeConversation.value,
        merged_group_key: updated.merged_group_key ?? activeConversation.value.merged_group_key,
        merged_unread_count: updated.merged_unread_count ?? activeConversation.value.merged_unread_count,
        merged_needs_human_attention: updated.merged_needs_human_attention ?? activeConversation.value.merged_needs_human_attention,
        linked_threads: Array.isArray(updated.linked_threads) ? updated.linked_threads : activeConversation.value.linked_threads,
      }
    }

    const idx = findConversationGroupIndex(updated)
    const isChannelFiltered = selectedChannelId.value !== null

    const matchesChannelFilter = !isChannelFiltered
      || Number(updated.inbox_channel_id) === Number(selectedChannelId.value)

    if (idx !== -1) {
      const existing = conversations.value[idx]
      if (!matchesChannelFilter) {
        conversations.value.splice(idx, 1, {
          ...existing,
          merged_group_key: updated.merged_group_key ?? existing.merged_group_key,
          merged_unread_count: updated.merged_unread_count ?? existing.merged_unread_count,
          merged_needs_human_attention: updated.merged_needs_human_attention ?? existing.merged_needs_human_attention,
          linked_threads: Array.isArray(updated.linked_threads) ? updated.linked_threads : existing.linked_threads,
        })
      } else {
        conversations.value.splice(idx, 1, { ...existing, ...updated })
      }
    } else if (matchesChannelFilter) {
      conversations.value.unshift(updated)
    }

    conversations.value.sort((a, b) => {
      const ta = a.last_message_at ? Date.parse(a.last_message_at) : 0
      const tb = b.last_message_at ? Date.parse(b.last_message_at) : 0

      return tb - ta
    })
  }

  /**
   * CHỨC NĂNG: Cập nhật trạng thái "khách đang nhập tin" cho 1 hội thoại và tự xóa khi hết TTL.
   * INPUT: conversationId (number), info ({ senderName, senderUid, ttlMs }). OUTPUT: void.
   */
  function setConversationTyping(conversationId, { senderName = 'Khách hàng', senderUid = null, ttlMs = 6000 } = {}) {
    const convId = Number(conversationId)
    if (!convId)
      return

    const existingTimer = typingTimers.get(convId)
    if (existingTimer)
      clearTimeout(existingTimer)

    const safeTtl = Math.max(2000, Math.min(15000, Number(ttlMs) || 6000))

    typingByConversation.value = {
      ...typingByConversation.value,
      [convId]: {
        senderName: String(senderName || 'Khách hàng').trim() || 'Khách hàng',
        senderUid: senderUid || null,
        expiresAt: Date.now() + safeTtl,
      },
    }

    const timer = setTimeout(() => {
      clearConversationTyping(convId)
    }, safeTtl + 400)

    typingTimers.set(convId, timer)
  }

  /**
   * CHỨC NĂNG: Xóa trạng thái "khách đang nhập tin" của 1 hội thoại (khi hết hạn hoặc khi tin nhắn thật vừa đến).
   * INPUT: conversationId (number). OUTPUT: void.
   */
  function clearConversationTyping(conversationId) {
    const convId = Number(conversationId)
    if (!convId)
      return

    const existingTimer = typingTimers.get(convId)
    if (existingTimer) {
      clearTimeout(existingTimer)
      typingTimers.delete(convId)
    }

    if (typingByConversation.value[convId]) {
      const next = { ...typingByConversation.value }

      delete next[convId]
      typingByConversation.value = next
    }
  }

  /**
   * CHỨC NĂNG: Áp dụng gói tin sự kiện WebSocket real-time vào `conversations`, `activeConversation` và `conversationStats`.
   * INPUT: payload ({ event, conversation, message, stats, meta }). OUTPUT: void.
   */
  function applyRealtimeEvent(payload) {
    if (!payload || typeof payload !== 'object')
      return

    if (payload.event === 'inbox.conversation.typing') {
      const typingConvId = Number(payload.conversation_id || payload.conversation?.id || 0)
      if (!typingConvId)
        return

      if (payload.is_typing === false) {
        clearConversationTyping(typingConvId)
      } else {
        setConversationTyping(typingConvId, {
          senderName: payload.sender_name || 'Khách hàng',
          senderUid: payload.sender_uid || null,
          ttlMs: payload.ttl_ms || 6000,
        })
      }

      return
    }

    const conv = payload.conversation
    const isChannelFiltered = selectedChannelId.value !== null

    const matchesChannelFilter = !isChannelFiltered
      || !conv?.id
      || Number(conv.inbox_channel_id) === Number(selectedChannelId.value)

    if (!isChannelFiltered && payload.stats)
      conversationStats.value = payload.stats

    if (conv?.id) {
      const existingIdx = findConversationGroupIndex(conv)
      const isNewGroup = existingIdx === -1

      if (matchesChannelFilter || existingIdx !== -1 || isSamePhoneGroup(activeConversation.value, conv)) {
        syncUpdatedConversation(conv)
        if (isNewGroup && matchesChannelFilter && typeof conversationsMeta.value?.total === 'number')
          conversationsMeta.value = { ...conversationsMeta.value, total: conversationsMeta.value.total + 1 }

        if (isChannelFiltered && matchesChannelFilter) {
          conversationStats.value = {
            unread_total: conversations.value.reduce((sum, item) => sum + Number(item.unread_count || 0), 0),
            attention_total: conversations.value.filter(item => Boolean(item.needs_human_attention)).length,
          }
        }
      }
    }

    const msg = payload.message
    if (msg?.direction === 'inbound' || payload.event === 'inbox.message.inbound') {
      const inboundConvId = Number(msg?.conversation_id || conv?.id || 0)
      if (inboundConvId)
        clearConversationTyping(inboundConvId)
    }

    if (msg?.id && activeConversation.value?.id === (msg.conversation_id || conv?.id)) {
      const currentMsgs = Array.isArray(activeConversation.value.messages)
        ? [...activeConversation.value.messages]
        : []

      const existingIdx = currentMsgs.findIndex(m => m.id === msg.id)
      if (existingIdx !== -1)
        currentMsgs.splice(existingIdx, 1, msg)
      else
        currentMsgs.push(msg)

      activeConversation.value = {
        ...activeConversation.value,
        ...(conv || {}),
        messages: currentMsgs,
      }
    }
  }

  /**
   * CHỨC NĂNG: Yêu cầu AI Assistant phân tích lại tóm tắt, Bộ sườn 3 chặng & Đề xuất hành động.
   * INPUT: conversationId (number). OUTPUT: Promise<Object>.
   */
  async function refreshAiInsights(conversationId) {
    aiInsightsRefreshing.value = true
    try {
      const res = await omniInboxApi.refreshAiInsights(conversationId)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      aiInsightsRefreshing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Nén thủ công Tóm tắt cuốn chiếu dài hạn (Rolling Summary) và đồng bộ vào store.
   * INPUT: conversationId (number). OUTPUT: Promise<Object>.
   */
  async function refreshRollingSummary(conversationId) {
    rollingSummaryRefreshing.value = true
    try {
      const res = await omniInboxApi.refreshRollingSummary(conversationId)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      rollingSummaryRefreshing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Nhân viên tick/bỏ tick 1 chặng trong Bộ sườn Công việc 3 chặng.
   * INPUT: conversationId (number), stageKey (string), done (boolean). OUTPUT: Promise<Object>.
   */
  async function updateWorkStage(conversationId, stageKey, done) {
    workChecklistSaving.value = true
    try {
      const updated = await omniInboxApi.updateWorkStage(conversationId, stageKey, { done })
      if (updated?.id)
        syncUpdatedConversation(updated)

      return updated
    } finally {
      workChecklistSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Thêm công việc phát sinh vào DB theo hội thoại.
   * INPUT: conversationId (number), title (string). OUTPUT: Promise<Object>.
   */
  async function addWorkTask(conversationId, title) {
    workChecklistSaving.value = true
    try {
      const updated = await omniInboxApi.addWorkTask(conversationId, title)
      if (updated?.id)
        syncUpdatedConversation(updated)

      return updated
    } finally {
      workChecklistSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Đảo trạng thái hoàn thành 1 công việc phát sinh.
   * INPUT: conversationId (number), taskId (string). OUTPUT: Promise<Object>.
   */
  async function toggleWorkTask(conversationId, taskId) {
    workChecklistSaving.value = true
    try {
      const updated = await omniInboxApi.toggleWorkTask(conversationId, taskId)
      if (updated?.id)
        syncUpdatedConversation(updated)

      return updated
    } finally {
      workChecklistSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Xóa 1 công việc phát sinh khỏi hội thoại.
   * INPUT: conversationId (number), taskId (string). OUTPUT: Promise<Object>.
   */
  async function deleteWorkTask(conversationId, taskId) {
    workChecklistSaving.value = true
    try {
      const updated = await omniInboxApi.deleteWorkTask(conversationId, taskId)
      if (updated?.id)
        syncUpdatedConversation(updated)

      return updated
    } finally {
      workChecklistSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Thêm ghi chú nội bộ vào DB theo hội thoại.
   * INPUT: conversationId (number), content (string). OUTPUT: Promise<Object>.
   */
  async function addInternalNote(conversationId, content) {
    noteSaving.value = true
    try {
      const updated = await omniInboxApi.addInternalNote(conversationId, content)
      if (updated?.id)
        syncUpdatedConversation(updated)

      return updated
    } finally {
      noteSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Xóa ghi chú nội bộ theo ID.
   * INPUT: conversationId (number), noteId (string). OUTPUT: Promise<Object>.
   */
  async function deleteInternalNote(conversationId, noteId) {
    noteSaving.value = true
    try {
      const updated = await omniInboxApi.deleteInternalNote(conversationId, noteId)
      if (updated?.id)
        syncUpdatedConversation(updated)

      return updated
    } finally {
      noteSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Yêu cầu tạo bản nháp AI cho hội thoại và đồng bộ kết quả vào store.
   * INPUT: conversationId (number). OUTPUT: Promise<Object>. SIDE EFFECT: bật/tắt `aiGenerating`.
   */
  async function generateAiDraft(conversationId) {
    aiGenerating.value = true
    try {
      const res = await omniInboxApi.generateAiDraft(conversationId)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      aiGenerating.value = false
    }
  }

  /**
   * CHỨC NĂNG: Duyệt gửi bản nháp AI (có hoặc không có chỉnh sửa) và đồng bộ hội thoại.
   * INPUT: conversationId (number), content (string|null). OUTPUT: Promise<Object>. SIDE EFFECT: bật/tắt `sending`.
   */
  async function approveAiDraft(conversationId, content = null) {
    sending.value = true
    try {
      const res = await omniInboxApi.approveAiDraft(conversationId, content)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      sending.value = false
    }
  }

  /**
   * CHỨC NĂNG: Hủy bỏ bản nháp AI đang chờ duyệt và đồng bộ hội thoại vào store.
   * INPUT: conversationId (number). OUTPUT: Promise<Object>.
   */
  async function discardAiDraft(conversationId) {
    const updated = await omniInboxApi.discardAiDraft(conversationId)

    syncUpdatedConversation(updated)

    return updated
  }

  /**
   * CHỨC NĂNG: Chạy đồng bộ khách hàng CRM cho hội thoại và đồng bộ state local.
   * INPUT: conversationId (number). OUTPUT: Promise<Object>.
   */
  async function syncConversationCustomer(conversationId) {
    customerSyncing.value = true
    try {
      const res = await omniInboxApi.syncConversationCustomer(conversationId)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      customerSyncing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Gắn thủ công khách hàng CRM có sẵn vào hội thoại.
   * INPUT: conversationId (number), customerId (number). OUTPUT: Promise<Object>.
   */
  async function linkConversationCustomer(conversationId, customerId) {
    customerSyncing.value = true
    try {
      const res = await omniInboxApi.linkConversationCustomer(conversationId, customerId)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      customerSyncing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tạo khách hàng CRM mới từ box chat rồi liên kết ngay vào hội thoại.
   * INPUT: conversationId (number), payload (Object). OUTPUT: Promise<Object>.
   */
  async function createAndLinkConversationCustomer(conversationId, payload) {
    customerSyncing.value = true
    try {
      const res = await omniInboxApi.createAndLinkConversationCustomer(conversationId, payload)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      customerSyncing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Gỡ liên kết khách hàng CRM khỏi hội thoại.
   * INPUT: conversationId (number). OUTPUT: Promise<Object>.
   */
  async function unlinkConversationCustomer(conversationId) {
    customerSyncing.value = true
    try {
      const res = await omniInboxApi.unlinkConversationCustomer(conversationId)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      customerSyncing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật các trường `phone`/`address` lệch từ box chat sang khách CRM đã liên kết.
   * INPUT: conversationId (number), fields (Array<string>), overwrite (boolean). OUTPUT: Promise<Object>.
   */
  async function pushConversationCustomerFields(conversationId, fields, overwrite = true) {
    customerSyncing.value = true
    try {
      const res = await omniInboxApi.pushConversationCustomerFields(conversationId, fields, overwrite)
      if (res?.conversation)
        syncUpdatedConversation(res.conversation)

      return res
    } finally {
      customerSyncing.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải danh sách toàn bộ thành viên nhóm chat (chống race condition khi chuyển hội thoại).
   * INPUT: conversationId (number), opts ({ silent?: boolean, signal?: AbortSignal }).
   * OUTPUT: Promise<{ group: Object|null, members: Array, total: number, source: string }>.
   */
  async function fetchConversationMembers(conversationId, opts = {}) {
    const targetId = Number(conversationId || 0)
    if (!targetId) {
      resetConversationMembers()

      return conversationMembers.value
    }

    const switchingConversation = activeMembersConversationId.value !== targetId

    activeMembersConversationId.value = targetId

    const reqSeq = ++membersRequestSeq

    if (switchingConversation)
      conversationMembers.value = emptyConversationMembers()

    if (!opts.silent)
      conversationMembersLoading.value = true

    try {
      const res = await omniInboxApi.listConversationMembers(targetId, { signal: opts.signal })
      if (reqSeq === membersRequestSeq && activeMembersConversationId.value === targetId) {
        const membersList = Array.isArray(res?.members) ? res.members : []

        conversationMembers.value = {
          group: res?.group || null,
          members: membersList,
          total: Number(res?.total ?? res?.group?.total_member ?? membersList.length),
          source: res?.source || 'live',
        }
      }

      return conversationMembers.value
    } finally {
      if (!opts.silent && reqSeq === membersRequestSeq)
        conversationMembersLoading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải danh sách toàn bộ media/ảnh thuộc hội thoại đang mở.
   * Sử dụng request sequence + `activeMediaConversationId` để tránh race condition
   * khi gọi song song với `fetchConversation()` lúc chuyển giữa 2 hội thoại khác nhau.
   * INPUT: conversationId (number), opts ({ silent?: boolean, signal?: AbortSignal }).
   * OUTPUT: Promise<{ items: Array, counts: Object }>.
   */
  async function fetchConversationMedia(conversationId, opts = {}) {
    const targetId = Number(conversationId || 0)
    if (!targetId) {
      resetConversationMedia()

      return conversationMedia.value
    }

    const switchingConversation = activeMediaConversationId.value !== targetId

    activeMediaConversationId.value = targetId

    const reqSeq = ++mediaRequestSeq

    if (switchingConversation)
      conversationMedia.value = emptyConversationMedia()

    if (!opts.silent)
      conversationMediaLoading.value = true

    try {
      const res = await omniInboxApi.listConversationMedia(targetId, { signal: opts.signal })
      if (reqSeq === mediaRequestSeq && activeMediaConversationId.value === targetId) {
        conversationMedia.value = {
          items: Array.isArray(res?.items) ? res.items : [],
          counts: res?.counts || { all: 0, ai: 0, staff: 0, customer: 0 },
        }
      }

      return conversationMedia.value
    } finally {
      if (!opts.silent && reqSeq === mediaRequestSeq)
        conversationMediaLoading.value = false
    }
  }

  /**
   * CHỨC NĂNG: Gắn một MediaAsset vào hội thoại và đồng bộ lại danh sách Media tab.
   * INPUT: conversationId (number), payload ({ media_asset_id: number, slot?: string }).
   */
  async function attachConversationMedia(conversationId, payload) {
    const targetId = Number(conversationId || 0)
    const res = await omniInboxApi.attachConversationMedia(targetId, payload)
    if (activeMediaConversationId.value === targetId || activeConversation.value?.id === targetId) {
      activeMediaConversationId.value = targetId
      conversationMedia.value = {
        items: Array.isArray(res?.items) ? res.items : [],
        counts: res?.counts || { all: 0, ai: 0, staff: 0, customer: 0 },
      }
    }

    return conversationMedia.value
  }

  /**
   * CHỨC NĂNG: Lưu ảnh khách gửi về thư viện Media và cập nhật trạng thái trong store.
   * INPUT: conversationId (number), payload ({ message_id: number, url: string }), itemKey (string).
   */
  async function saveInboundConversationMedia(conversationId, payload, itemKey = '') {
    const targetId = Number(conversationId || 0)

    savingInboundMediaKey.value = itemKey
    try {
      const res = await omniInboxApi.saveInboundConversationMedia(targetId, payload)
      if (activeMediaConversationId.value === targetId || activeConversation.value?.id === targetId) {
        activeMediaConversationId.value = targetId
        conversationMedia.value = {
          items: Array.isArray(res?.items) ? res.items : [],
          counts: res?.counts || { all: 0, ai: 0, staff: 0, customer: 0 },
        }
      }

      return res
    } finally {
      savingInboundMediaKey.value = ''
    }
  }

  function recomputeQaCounts(items, candidates = null, episodes = null) {
    const list = Array.isArray(items) ? items : []
    const cands = Array.isArray(candidates) ? candidates : (conversationQaExamples.value.candidates || [])
    const eps = Array.isArray(episodes) ? episodes : (conversationQaExamples.value.episodes || [])
    const approved = list.filter(i => Boolean(i.is_approved)).length

    return {
      all: list.length + cands.length,
      approved,
      pending: (list.length - approved) + cands.length,
      candidates: cands.length,
      episodes: eps.length,
    }
  }

  async function fetchConversationQaExamples(conversationId, opts = {}) {
    const targetId = Number(conversationId || 0)
    if (!targetId) {
      resetConversationQaExamples()

      return conversationQaExamples.value
    }

    const switchingConversation = activeQaConversationId.value !== targetId

    activeQaConversationId.value = targetId

    const reqSeq = ++qaRequestSeq

    if (switchingConversation)
      conversationQaExamples.value = emptyConversationQaExamples()

    if (!opts.silent)
      conversationQaLoading.value = true

    try {
      const res = await omniInboxApi.listConversationQaExamples(targetId, { signal: opts.signal })
      if (reqSeq === qaRequestSeq && activeQaConversationId.value === targetId) {
        const items = Array.isArray(res?.items) ? res.items : []
        const candidates = Array.isArray(res?.candidates) ? res.candidates : []
        const episodes = Array.isArray(res?.episodes) ? res.episodes : []

        conversationQaExamples.value = {
          items,
          candidates,
          episodes,
          counts: res?.counts || recomputeQaCounts(items, candidates, episodes),
          last_learned_message_id: res?.last_learned_message_id ?? null,
        }
      }

      return conversationQaExamples.value
    } finally {
      if (!opts.silent && reqSeq === qaRequestSeq)
        conversationQaLoading.value = false
    }
  }

  async function distillConversationQaExamples(conversationId, payload = {}) {
    const targetId = Number(conversationId || 0)
    if (!targetId)
      return null

    conversationQaDistilling.value = true
    try {
      return await omniInboxApi.distillConversationQaExamples(targetId, payload)
    } finally {
      conversationQaDistilling.value = false
    }
  }

  async function createConversationQaExample(conversationId, payload) {
    const targetId = Number(conversationId || 0)
    const created = await omniInboxApi.createConversationQaExample(targetId, payload)
    if (created?.id && (activeQaConversationId.value === targetId || activeConversation.value?.id === targetId)) {
      const nextItems = [created, ...conversationQaExamples.value.items.filter(i => i.id !== created.id)]

      conversationQaExamples.value = {
        ...conversationQaExamples.value,
        items: nextItems,
        counts: recomputeQaCounts(nextItems),
      }
    }

    return created
  }

  function upsertLocalQaExample(updated) {
    if (!updated?.id)
      return

    const nextItems = conversationQaExamples.value.items.map(i => (i.id === updated.id ? updated : i))

    conversationQaExamples.value = {
      ...conversationQaExamples.value,
      items: nextItems,
      counts: recomputeQaCounts(nextItems),
    }
  }

  async function updateQaExample(id, payload) {
    qaExampleBusyId.value = Number(id)
    try {
      const updated = await omniInboxApi.updateQaExample(id, payload)

      upsertLocalQaExample(updated)

      return updated
    } finally {
      if (qaExampleBusyId.value === Number(id))
        qaExampleBusyId.value = null
    }
  }

  async function reviewQaCandidate(candidateId, payload) {
    const targetCandidateId = Number(candidateId)
    qaCandidateBusyId.value = targetCandidateId
    try {
      const res = await omniInboxApi.reviewQaCandidate(targetCandidateId, payload)
      if (activeQaConversationId.value)
        await fetchConversationQaExamples(activeQaConversationId.value, { silent: true })

      return res
    } finally {
      if (qaCandidateBusyId.value === targetCandidateId)
        qaCandidateBusyId.value = null
    }
  }

  async function approveQaExample(id) {
    qaExampleBusyId.value = Number(id)
    try {
      const updated = await omniInboxApi.approveQaExample(id)

      upsertLocalQaExample(updated)

      return updated
    } finally {
      if (qaExampleBusyId.value === Number(id))
        qaExampleBusyId.value = null
    }
  }

  async function reviewQaCandidate(candidateId, payload) {
    const targetCandidateId = Number(candidateId)
    qaCandidateBusyId.value = targetCandidateId
    try {
      const res = await omniInboxApi.reviewQaCandidate(targetCandidateId, payload)
      if (activeQaConversationId.value)
        await fetchConversationQaExamples(activeQaConversationId.value, { silent: true })

      return res
    } finally {
      if (qaCandidateBusyId.value === targetCandidateId)
        qaCandidateBusyId.value = null
    }
  }

  async function unapproveQaExample(id) {
    qaExampleBusyId.value = Number(id)
    try {
      const updated = await omniInboxApi.unapproveQaExample(id)

      upsertLocalQaExample(updated)

      return updated
    } finally {
      if (qaExampleBusyId.value === Number(id))
        qaExampleBusyId.value = null
    }
  }

  async function reviewQaCandidate(candidateId, payload) {
    const targetCandidateId = Number(candidateId)
    qaCandidateBusyId.value = targetCandidateId
    try {
      const res = await omniInboxApi.reviewQaCandidate(targetCandidateId, payload)
      if (activeQaConversationId.value)
        await fetchConversationQaExamples(activeQaConversationId.value, { silent: true })

      return res
    } finally {
      if (qaCandidateBusyId.value === targetCandidateId)
        qaCandidateBusyId.value = null
    }
  }

  async function deleteQaExample(id) {
    qaExampleBusyId.value = Number(id)
    try {
      await omniInboxApi.deleteQaExample(id)

      const nextItems = conversationQaExamples.value.items.filter(i => Number(i.id) !== Number(id))

      conversationQaExamples.value = {
        ...conversationQaExamples.value,
        items: nextItems,
        counts: recomputeQaCounts(nextItems),
      }
    } finally {
      if (qaExampleBusyId.value === Number(id))
        qaExampleBusyId.value = null
    }
  }

  async function reviewQaCandidate(candidateId, payload) {
    const targetCandidateId = Number(candidateId)
    qaCandidateBusyId.value = targetCandidateId
    try {
      const res = await omniInboxApi.reviewQaCandidate(targetCandidateId, payload)
      if (activeQaConversationId.value)
        await fetchConversationQaExamples(activeQaConversationId.value, { silent: true })

      return res
    } finally {
      if (qaCandidateBusyId.value === targetCandidateId)
        qaCandidateBusyId.value = null
    }
  }

  return {
    options,
    channels,
    selectedChannelId,
    channelsLoading,
    channelSaving,
    conversations,
    conversationsMeta,
    conversationStats,
    conversationsLoading,
    activeConversation,
    activeLoading,
    loadingOlderMessages,
    sending,
    analyzingImageKey,
    markingSeen,
    customerSyncing,
    typingByConversation,
    aiGenerating,
    aiInsightsRefreshing,
    rollingSummaryRefreshing,
    workChecklistSaving,
    noteSaving,
    conversationMedia,
    conversationMediaLoading,
    savingInboundMediaKey,
    conversationMembers,
    conversationMembersLoading,
    conversationQaExamples,
    conversationQaLoading,
    conversationQaDistilling,
    qaExampleBusyId,
    qaCandidateBusyId,
    fetchOptions,
    fetchChannels,
    setSelectedChannelId,
    createChannel,
    updateChannel,
    deleteChannel,
    testChannel,
    requestChannelOAuthUrl,
    refreshChannelToken,
    startChannelQr,
    pollChannelQrStatus,
    restoreChannelQr,
    disconnectChannelQr,
    fetchConversations,
    fetchConversation,
    loadOlderMessages,
    markConversationSeen,
    updateConversation,
    syncConversationCustomer,
    linkConversationCustomer,
    createAndLinkConversationCustomer,
    unlinkConversationCustomer,
    pushConversationCustomerFields,
    sendMessage,
    retryMessage,
    analyzeMessageImage,
    generateAiDraft,
    approveAiDraft,
    discardAiDraft,
    refreshAiInsights,
    refreshRollingSummary,
    updateWorkStage,
    addWorkTask,
    toggleWorkTask,
    deleteWorkTask,
    addInternalNote,
    deleteInternalNote,
    fetchConversationMedia,
    resetConversationMedia,
    fetchConversationMembers,
    resetConversationMembers,
    fetchConversationQaExamples,
    resetConversationQaExamples,
    distillConversationQaExamples,
    createConversationQaExample,
    updateQaExample,
    approveQaExample,
    unapproveQaExample,
    deleteQaExample,
    reviewQaCandidate,
    attachConversationMedia,
    saveInboundConversationMedia,
    applyRealtimeEvent,
    setConversationTyping,
    clearConversationTyping,
  }
})
