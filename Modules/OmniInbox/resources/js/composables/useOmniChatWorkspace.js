/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable điều phối toàn bộ trạng thái, realtime,
 * fallback polling và thao tác API cho màn hình `OmniChatWorkspace.vue`.
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Gom toàn bộ logic hội thoại, bộ lọc, gửi/retry tin nhắn, vòng đời
 *   nháp AI, CRM khách hàng, media picker và lắng nghe WebSocket/polling
 *   ra khỏi view shell.
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - Computed: uiConversations, filterItems, filteredConversations, selectedConv,
 *   activeMessages, activeAiSummary, activeAiSmartReplies, activeInteractionHistory,
 *   activeMetrics, currentAgentName, currentAgentAvatar.
 * - Functions: selectConversation, loadConversations, sendMessage, retryMessage,
 *   handleGenerateAiDraft, handleApproveAiDraft, handleDiscardAiDraft, useSmartReply,
 *   addCustomerTag, updateCustomerStatus, updateConversationStatus,
 *   updateConversationAiMode, saveCustomerContact, addInternalTask, toggleInternalTask,
 *   goToChannels, refreshConversationMedia, openMediaPicker, onMediaPickerSelected,
 *   sendMediaFromTab, saveInboundMediaItem.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : `{ mediaPickerRef }` (Ref tới `MediaPickerDialog`).
 * - OUTPUT: Toàn bộ state, computed và handlers cho `OmniChatWorkspace.vue`.
 * =====================================================================
 */

/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useTaskCenterStore } from '@modules/TaskCenter/resources/js/stores/taskCenter'
import {
  CHAT_AI_NEXT_ACTIONS,
  CHAT_AI_SMART_REPLIES,
  CHAT_AI_SUMMARY,
  CHAT_DEFAULT_AGENT_NAME,
  CHAT_INTERACTION_HISTORY,
  CHAT_METRICS,
} from '../data/omniChatStaticData'
import { useOmniInboxStore } from '../stores/omniInbox'
import {
  OMNI_STATUS_TO_OUTCOME,
  formatOmniShortTime,
  formatOmniWindowRange,
  mapOmniConversationToUi,
  mapOmniMessageToUi,
} from '../utils/omniChatMapper'
import { useInboxRealtime } from './useInboxRealtime'

const FALLBACK_POLL_INTERVAL_MS = 30000

export function useOmniChatWorkspace({ mediaPickerRef } = {}) {
  const route = useRoute()
  const router = useRouter()
  const snackbar = useSnackbar()
  const store = useOmniInboxStore()
  const taskCenterStore = useTaskCenterStore()
  const userData = useCookie('userData')

  const searchChat = ref('')
  const activeListFilter = ref('all')
  const messageInput = ref('')
  const selectedConversationId = ref(null)
  const mediaPickerMode = ref('attach')
  const orderNoticeRefreshKey = ref(0)

  let pollTimer = null
  let activePollAbort = null
  let isChannelWatcherReady = false

  const currentAgentName = computed(() => userData.value?.fullName || userData.value?.name || CHAT_DEFAULT_AGENT_NAME)
  const currentAgentAvatar = computed(() => userData.value?.avatar || '')

  const uiConversations = computed(() => store.conversations.map(mapOmniConversationToUi))

  const isSpecialRoom = conv => Boolean(conv?.isTraining || conv?.isExecutiveRoom)

  const filterItems = computed(() => {
    const regularConvs = uiConversations.value.filter(c => !isSpecialRoom(c))
    const specialConvs = uiConversations.value.filter(isSpecialRoom)

    const allCount = store.conversationStats?.customer_total ?? regularConvs.length

    const unreadCount = store.conversationStats?.unread_total
      ?? regularConvs.filter(c => c.unread > 0).length

    const priorityCount = store.conversationStats?.attention_total
      ?? regularConvs.filter(c => c.isPriority).length

    const assignedCount = store.conversationStats?.assigned_total
      ?? regularConvs.filter(c => c.isAssigned).length

    const specialCount = store.conversationStats?.special_total ?? specialConvs.length

    return [
      { key: 'all', label: 'Tất cả', color: 'primary', count: allCount },
      { key: 'unread', label: 'Chưa đọc', color: 'error', count: unreadCount },
      { key: 'priority', label: 'Ưu tiên', color: 'warning', count: priorityCount },
      { key: 'assigned', label: 'Đã gán', color: 'info', count: assignedCount },
      { key: 'special', label: 'Chat đặc biệt', color: 'secondary', count: specialCount },
    ]
  })

  const filteredConversations = computed(() => {
    const keyword = searchChat.value.trim().toLowerCase()

    return uiConversations.value.filter(conv => {
      const matchSearch = !keyword
        || conv.name.toLowerCase().includes(keyword)
        || conv.lastMessage.toLowerCase().includes(keyword)
        || (conv.rawPhone && conv.rawPhone.toLowerCase().includes(keyword))

      if (activeListFilter.value === 'special')
        return matchSearch && isSpecialRoom(conv)

      if (isSpecialRoom(conv))
        return false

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
      return mapOmniConversationToUi(active)

    // Trong lúc đang tải tab kênh khác của cùng khách hàng, giữ đúng khách hàng đó để tránh giật khung chat
    if (
      active
      && Array.isArray(active.linked_threads)
      && active.linked_threads.some(t => Number(t.id) === Number(selectedConversationId.value))
    ) {
      return mapOmniConversationToUi(active)
    }

    return uiConversations.value.find(c => (
      c.id === selectedConversationId.value
      || (Array.isArray(c.mergedChannels) && c.mergedChannels.some(ch => ch.conversationId === selectedConversationId.value))
    ))
      || uiConversations.value[0]
      || null
  })

  const activeMessages = computed(() => {
    const rawMessages = store.activeConversation?.id === selectedConv.value?.id
      ? (store.activeConversation?.messages || [])
      : []

    return rawMessages.map(msg => mapOmniMessageToUi(msg, currentAgentName.value))
  })

  const activeHasMoreMessages = computed(() => (
    store.activeConversation?.id === selectedConv.value?.id
      ? Boolean(store.activeConversation?.has_more_messages)
      : false
  ))

  async function loadOlderMessages() {
    const convId = selectedConv.value?.id
    if (!convId || !activeHasMoreMessages.value || store.loadingOlderMessages)
      return

    try {
      await store.loadOlderMessages(convId)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không tải thêm được tin nhắn cũ hơn.')
    }
  }

  const activeCustomerTyping = computed(() => {
    const convId = selectedConv.value?.id
    if (!convId)
      return null

    return store.typingByConversation[Number(convId)] || null
  })

  const activeAiSummary = computed(() => (
    selectedConv.value?.aiInsights?.summary
    || selectedConv.value?.pendingAiDraftMeta?.summary
    || selectedConv.value?.raw?.escalation_reason
    || CHAT_AI_SUMMARY
  ))

  const activeAiNextActions = computed(() => {
    const actions = selectedConv.value?.aiInsights?.next_actions
    if (Array.isArray(actions) && actions.length)
      return actions

    return CHAT_AI_NEXT_ACTIONS.map(title => ({
      title,
      stage_key: null,
      category: 'sales',
      priority: 'normal',
      isFallback: true,
    }))
  })

  const activeAiInsightsMeta = computed(() => {
    const insights = selectedConv.value?.aiInsights
    if (!insights)
      return null

    return {
      windowRange: formatOmniWindowRange(insights.window_from_at, insights.window_to_at),
      deltaCount: Number(insights.delta_messages_count || 0),
      updatedAtLabel: formatOmniShortTime(insights.updated_at),
    }
  })

  const activeRollingSummary = computed(() => selectedConv.value?.rollingSummary || null)

  const activeWorkChecklist = computed(() => {
    const checklist = selectedConv.value?.workChecklist
    if (checklist && Array.isArray(checklist.stages)) {
      return {
        ...checklist,
        extra_tasks: Array.isArray(checklist.extra_tasks)
          ? checklist.extra_tasks.map(t => ({
            ...t,
            time: formatOmniShortTime(t.created_at) || 'Mới',
          }))
          : [],
      }
    }

    return {
      stages: [],
      extra_tasks: [],
      completed_stages_count: 0,
      total_stages_count: 3,
    }
  })

  const activeInternalNotes = computed(() => {
    const notes = selectedConv.value?.internalNotes
    if (!Array.isArray(notes))
      return []

    return notes.map(n => ({
      ...n,
      timeLabel: formatOmniShortTime(n.created_at) || 'Vừa xong',
    }))
  })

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
        time: formatOmniShortTime(conv.raw.last_customer_message_at),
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
   * CHỨC NĂNG: Chọn hội thoại từ cột trái và tải đầy đủ tin nhắn + media từ backend API.
   * Tự động gửi `markSeen: true` khi nhân viên chủ động mở lúc tab đang hiển thị;
   * bỏ qua markSeen khi tải ngầm (`silent: true`) hoặc tab đang ẩn.
   */
  async function selectConversation(convOrId, opts = {}) {
    const id = typeof convOrId === 'object' ? convOrId?.id : convOrId
    if (!id)
      return

    const shouldMarkSeen = opts.markSeen !== undefined
      ? Boolean(opts.markSeen)
      : (!opts.silent && document.visibilityState === 'visible')

    selectedConversationId.value = id
    try {
      const targetIsGroup = typeof convOrId === 'object'
        ? Boolean(convOrId?.isGroup || convOrId?.threadType === 'group' || convOrId?.thread_type === 'group')
        : Boolean(uiConversations.value.find(c => Number(c.id) === Number(id))?.isGroup)

      const tasks = [
        store.fetchConversation(id, { ...opts, markSeen: shouldMarkSeen }),
        store.fetchConversationMedia(id, { silent: opts.silent, signal: opts.signal }),
        store.fetchConversationQaExamples(id, { silent: opts.silent, signal: opts.signal }),
      ]

      if (targetIsGroup)
        tasks.push(store.fetchConversationMembers(id, { silent: opts.silent, signal: opts.signal }))
      else
        store.resetConversationMembers()

      await Promise.all(tasks)

      if (!targetIsGroup && store.activeConversation?.id === Number(id) && store.activeConversation?.thread_type === 'group')
        await store.fetchConversationMembers(id, { silent: true, signal: opts.signal })
    } catch (err) {
      if (!opts.silent)
        snackbar.error(firstErrorMessage(err) || 'Không tải được chi tiết hội thoại.')
    }
  }

  /**
   * CHỨC NĂNG: Tải danh sách hội thoại theo kênh đang chọn trong Pinia Store và đồng bộ hội thoại đang mở.
   */
  async function loadConversations(silent = false) {
    try {
      const params = {
        per_page: 50,
        room_scope: activeListFilter.value === 'special' ? 'special' : 'customer',
      }

      if (store.selectedChannelId)
        params.channel_id = store.selectedChannelId

      const items = await store.fetchConversations(params, {
        silent,
        signal: activePollAbort?.signal,
      })

      if (
        !silent
        && items.length === 0
        && activeListFilter.value !== 'special'
        && Number(store.conversationStats?.special_total || 0) > 0
      ) {
        activeListFilter.value = 'special'

        return
      }

      if (
        !silent
        && items.length === 0
        && activeListFilter.value === 'special'
        && Number(store.conversationStats?.customer_total || 0) > 0
        && store.selectedChannelId
      ) {
        activeListFilter.value = 'all'

        return
      }

      const queryId = Number(route.query.conversation_id || 0)

      const hasConversationInItems = targetId => items.some(i => (
        i.id === targetId
        || (Array.isArray(i.linked_threads) && i.linked_threads.some(t => Number(t.id) === Number(targetId)))
      ))

      const currentStillExists = selectedConversationId.value
        && hasConversationInItems(selectedConversationId.value)

      if (!items.length) {
        selectedConversationId.value = null
        store.activeConversation = null
        store.resetConversationMedia()
        store.resetConversationMembers()
        store.resetConversationQaExamples()

        return
      }

      if (!selectedConversationId.value || !currentStillExists) {
        const targetId = hasConversationInItems(queryId) ? queryId : items[0].id

        await selectConversation(targetId, {
          silent,
          markSeen: false,
        })
      } else {
        await Promise.all([
          store.fetchConversation(selectedConversationId.value, {
            silent: true,
            markSeen: false,
            signal: activePollAbort?.signal,
          }),
          store.fetchConversationQaExamples(selectedConversationId.value, {
            silent: true,
            signal: activePollAbort?.signal,
          }),
        ])
      }
    } catch (err) {
      if (err?.name !== 'AbortError' && !silent)
        snackbar.error(firstErrorMessage(err) || 'Không tải được danh sách hội thoại.')
    }
  }

  const realtime = useInboxRealtime({
    onEvent: payload => {
      store.applyRealtimeEvent(payload)

      if (payload?.event === 'inbox.conversation.typing')
        return

      const eventConvId = payload?.message?.conversation_id || payload?.conversation?.id || payload?.conversation_id
      const eventReason = payload?.meta?.reason || payload?.reason
      if (eventConvId && Number(eventConvId) === Number(selectedConversationId.value)) {
        store.fetchConversationMedia(eventConvId, { silent: true }).catch(() => {})
        if (eventReason === 'ai_learning_updated')
          store.fetchConversationQaExamples(eventConvId, { silent: true }).catch(() => {})
        if (['order_notice_changed', 'staff_sent', 'outbound_failed'].includes(eventReason))
          orderNoticeRefreshKey.value += 1
      }
    },
    onReconnect: () => {
      if (document.visibilityState === 'visible')
        loadConversations(true)
    },
  })

  /**
   * CHỨC NĂNG: Gửi tin nhắn thật từ nhân viên qua `POST /conversations/{id}/messages`.
   */
  async function sendMessage() {
    const txt = messageInput.value.trim()
    if (!txt || !selectedConv.value || store.sending)
      return

    try {
      await store.sendMessage(selectedConv.value.id, { content: txt })
      messageInput.value = ''
      await Promise.all([
        store.fetchConversation(selectedConv.value.id, { silent: true, markSeen: false }),
        store.fetchConversationMedia(selectedConv.value.id, { silent: true }),
      ])
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Gửi tin nhắn thất bại.')
    }
  }

  /**
   * CHỨC NĂNG: Thử gửi lại một tin nhắn đang ở trạng thái lỗi (`failed`).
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
   * CHỨC NĂNG: Gửi yêu cầu AI Vision đọc (hoặc đọc lại) 1 ảnh đính kèm trong tin nhắn đang mở.
   * INPUT: { messageId: number, attachmentIndex: number, force?: boolean }. OUTPUT: Promise<void>.
   */
  async function analyzeMessageImage({ messageId, attachmentIndex, force = false } = {}) {
    if (!selectedConv.value || !messageId || attachmentIndex === null || attachmentIndex === undefined)
      return

    try {
      await store.analyzeMessageImage(selectedConv.value.id, messageId, attachmentIndex, force)
      snackbar.success(force ? 'AI Vision đã đọc lại và cập nhật mô tả ảnh.' : 'AI Vision đã đọc và lưu mô tả ảnh.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể yêu cầu AI Vision đọc ảnh này.')
    }
  }

  /**
   * CHỨC NĂNG: Yêu cầu AI Agent soạn bản nháp gợi ý theo ngữ cảnh hội thoại.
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
   */
  function useSmartReply(reply) {
    if (reply?.fullText)
      messageInput.value = reply.fullText
  }

  /**
   * CHỨC NĂNG: Gắn thêm tag mới vào hội thoại.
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
   * CHỨC NĂNG: Cập nhật kết quả/trạng thái khách hàng (`outcome`).
   */
  async function updateCustomerStatus(status) {
    if (!selectedConv.value || !status)
      return

    const outcome = OMNI_STATUS_TO_OUTCOME[status]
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
   * CHỨC NĂNG: Đổi chế độ AI (`ai_draft` | `ai_auto` | `human_takeover`).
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
   * CHỨC NĂNG: Bật/tắt chế độ Phòng Train AI hoặc Phòng Điều hành Center Agent.
   */
  async function updateTrainingSettings(payload = {}) {
    if (!selectedConv.value)
      return

    try {
      const apiPayload = {}
      if (typeof payload.isTraining === 'boolean')
        apiPayload.is_training = payload.isTraining
      if (typeof payload.isExecutiveRoom === 'boolean')
        apiPayload.is_executive_room = payload.isExecutiveRoom
      if (typeof payload.executiveRequireMention === 'boolean')
        apiPayload.executive_require_mention = payload.executiveRequireMention
      if (typeof payload.autoApproveOwnerTraining === 'boolean')
        apiPayload.auto_approve_owner_training = payload.autoApproveOwnerTraining

      await store.updateConversation(selectedConv.value.id, apiPayload)
      await loadConversations(true)

      if (typeof payload.isExecutiveRoom === 'boolean') {
        snackbar.success(payload.isExecutiveRoom
          ? 'Đã bật Phòng Điều hành Trung tâm (Center Agent) — chỉ tiếp UID Chủ shop.'
          : 'Đã tắt chế độ Phòng Điều hành Trung tâm cho hội thoại này.')
      } else if (typeof payload.isTraining === 'boolean') {
        snackbar.success(payload.isTraining
          ? 'Đã bật chế độ Phòng Train AI — cô lập hoàn toàn khỏi số liệu khách.'
          : 'Đã tắt chế độ Phòng Train AI cho hội thoại này.')
      } else {
        snackbar.success('Đã cập nhật tùy chọn phòng nội bộ AI.')
      }
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không cập nhật được cấu hình phòng nội bộ AI.')
    }
  }

  const customerLinkDialog = ref({
    open: false,
    mode: 'search',
    candidates: [],
    diffs: [],
  })

  /**
   * CHỨC NĂNG: Lưu thông tin CRM liên hệ khách hàng lên backend.
   */
  async function saveCustomerContact(contactPayload) {
    if (!selectedConv.value)
      return

    try {
      await store.updateConversation(selectedConv.value.id, { contact: contactPayload })
      await loadConversations(true)
      snackbar.success('Đã lưu thông tin khách hàng.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không lưu được thông tin khách hàng.')
    }
  }

  /**
   * CHỨC NĂNG: Xử lý nút `Đồng bộ` khách hàng CRM trên cột thông tin.
   */
  async function handleSyncCustomer() {
    if (!selectedConv.value || store.customerSyncing)
      return

    try {
      const res = await store.syncConversationCustomer(selectedConv.value.id)
      const status = res?.status

      if (status === 'linked') {
        const customerName = res?.customer?.name || 'khách hàng CRM'

        snackbar.success(`Đã đồng bộ với ${customerName}.`)
        if (Array.isArray(res?.diffs) && res.diffs.length > 0) {
          customerLinkDialog.value = {
            open: true,
            mode: 'linked',
            candidates: [],
            diffs: res.diffs,
          }
        }

        return
      }

      if (status === 'already_linked') {
        if (Array.isArray(res?.filled_fields) && res.filled_fields.length > 0)
          snackbar.success('Đã tự bổ sung thông tin còn trống sang khách hàng CRM.')

        customerLinkDialog.value = {
          open: true,
          mode: 'linked',
          candidates: [],
          diffs: Array.isArray(res?.diffs) ? res.diffs : [],
        }

        return
      }

      customerLinkDialog.value = {
        open: true,
        mode: status || 'search',
        candidates: Array.isArray(res?.candidates) ? res.candidates : [],
        diffs: [],
      }
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể đồng bộ khách hàng CRM.')
    }
  }

  /**
   * CHỨC NĂNG: Gắn thủ công một khách hàng CRM từ hộp thoại vào hội thoại đang mở.
   */
  async function handleLinkCustomer(customerId) {
    if (!selectedConv.value || !customerId)
      return

    try {
      await store.linkConversationCustomer(selectedConv.value.id, customerId)
      customerLinkDialog.value.open = false
      snackbar.success('Đã đồng bộ hội thoại với khách hàng CRM.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể liên kết khách hàng CRM.')
    }
  }

  /**
   * CHỨC NĂNG: Tạo khách hàng CRM mới từ hộp thoại và liên kết ngay vào hội thoại.
   */
  async function handleCreateAndLinkCustomer(payload) {
    if (!selectedConv.value)
      return

    try {
      await store.createAndLinkConversationCustomer(selectedConv.value.id, payload)
      customerLinkDialog.value.open = false
      snackbar.success('Đã tạo khách hàng CRM và liên kết với hội thoại.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể tạo khách hàng CRM mới.')
    }
  }

  /**
   * CHỨC NĂNG: Gỡ liên kết khách hàng CRM khỏi hội thoại đang mở.
   */
  async function handleUnlinkCustomer() {
    if (!selectedConv.value)
      return

    try {
      await store.unlinkConversationCustomer(selectedConv.value.id)
      customerLinkDialog.value.open = false
      snackbar.success('Đã gỡ liên kết khách hàng CRM.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể gỡ liên kết khách hàng CRM.')
    }
  }

  /**
   * CHỨC NĂNG: Cập nhật các trường `phone`/`address` lệch từ box chat sang khách hàng CRM.
   */
  async function handlePushCustomerFields(fields) {
    if (!selectedConv.value || !Array.isArray(fields) || fields.length === 0)
      return

    try {
      await store.pushConversationCustomerFields(selectedConv.value.id, fields, true)
      customerLinkDialog.value.diffs = []
      snackbar.success('Đã cập nhật thông tin sang khách hàng CRM.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể cập nhật thông tin sang CRM.')
    }
  }

  /**
   * CHỨC NĂNG: Chốt mốc dấu kẹp đã xem của nhân viên cho hội thoại đang mở.
   */
  async function markActiveConversationSeen() {
    if (!selectedConv.value || store.markingSeen)
      return

    try {
      await store.markConversationSeen(selectedConv.value.id)
      snackbar.success('Đã đánh dấu đã xem hội thoại.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không cập nhật được trạng thái đã xem.')
    }
  }

  /**
   * CHỨC NĂNG: Bấm "Phân tích lại" để AI Assistant tóm tắt đợt hội thoại,
   * cập nhật Bộ sườn 3 chặng và sinh Đề xuất hành động mà không gửi tin khách.
   */
  async function handleRefreshAiInsights() {
    if (!selectedConv.value || store.aiInsightsRefreshing)
      return

    try {
      await store.refreshAiInsights(selectedConv.value.id)
      snackbar.success('AI Assistant đã cập nhật tóm tắt và đề xuất.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể phân tích lại hội thoại.')
    }
  }

  /**
   * CHỨC NĂNG: Nén thủ công Tóm tắt cuốn chiếu dài hạn cho hội thoại đang mở.
   */
  async function handleRefreshRollingSummary() {
    if (!selectedConv.value || store.rollingSummaryRefreshing)
      return

    try {
      const res = await store.refreshRollingSummary(selectedConv.value.id)
      const count = Number(res?.rolling_summary?.summarized_messages_count || 0)

      snackbar.success(count > 0
        ? `Đã nén Tóm tắt cuốn chiếu dài hạn (${count} tin cũ).`
        : 'Đã cập nhật Tóm tắt cuốn chiếu dài hạn.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thể nén Tóm tắt cuốn chiếu dài hạn.')
    }
  }

  /**
   * CHỨC NĂNG: Nhân viên tick/bỏ tick 1 chặng trong Bộ sườn Công việc 3 chặng (lưu DB + khóa ghi đè AI).
   */
  async function handleToggleWorkStage(stage) {
    if (!selectedConv.value || !stage?.key || store.workChecklistSaving)
      return

    try {
      await store.updateWorkStage(selectedConv.value.id, stage.key, !stage.done)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không cập nhật được tiến độ chặng công việc.')
    }
  }

  async function addInternalTask(title) {
    if (!selectedConv.value || !title?.trim() || store.workChecklistSaving)
      return

    try {
      await store.addWorkTask(selectedConv.value.id, title.trim())
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không thêm được công việc mới.')
    }
  }

  async function toggleInternalTask(taskId) {
    if (!selectedConv.value || !taskId || store.workChecklistSaving)
      return

    try {
      await store.toggleWorkTask(selectedConv.value.id, taskId)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không cập nhật được công việc.')
    }
  }

  async function deleteInternalTask(taskId) {
    if (!selectedConv.value || !taskId || store.workChecklistSaving)
      return

    try {
      await store.deleteWorkTask(selectedConv.value.id, taskId)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không xóa được công việc.')
    }
  }

  async function addInternalNote(content) {
    if (!selectedConv.value || !content?.trim() || store.noteSaving)
      return

    try {
      await store.addInternalNote(selectedConv.value.id, content.trim())
      snackbar.success('Đã lưu ghi chú nội bộ.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không lưu được ghi chú nội bộ.')
    }
  }

  async function deleteInternalNote(noteId) {
    if (!selectedConv.value || !noteId || store.noteSaving)
      return

    try {
      await store.deleteInternalNote(selectedConv.value.id, noteId)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không xóa được ghi chú nội bộ.')
    }
  }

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

  async function refreshConversationMembers() {
    if (!selectedConv.value || !selectedConv.value.isGroup)
      return

    try {
      await store.fetchConversationMembers(selectedConv.value.id)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không tải được danh sách thành viên nhóm.')
    }
  }

  function openMediaPicker(mode = 'attach') {
    if (!selectedConv.value)
      return

    mediaPickerMode.value = mode
    mediaPickerRef?.value?.open()
  }

  let mediaBatchInFlight = false

  async function onMediaPickerSelected(assets) {
    const convId = selectedConv.value?.id
    const seenIds = new Set()

    const picked = (Array.isArray(assets) ? assets : []).filter(a => {
      if (!a?.id || seenIds.has(a.id))
        return false
      seenIds.add(a.id)

      return true
    })

    if (!convId || !picked.length || mediaBatchInFlight)
      return

    mediaBatchInFlight = true
    try {
      if (mediaPickerMode.value === 'send') {
        for (const asset of picked)
          await store.sendMessage(convId, { media_asset_id: asset.id })

        await Promise.all([
          store.fetchConversation(convId, { silent: true }),
          store.fetchConversationMedia(convId, { silent: true }),
        ])
        snackbar.success(`Đã gửi ${picked.length} ảnh cho khách hàng.`)
      } else {
        for (const asset of picked)
          await store.attachConversationMedia(convId, { media_asset_id: asset.id, slot: 'sent' })

        snackbar.success(`Đã thêm ${picked.length} ảnh vào tab Media của hội thoại.`)
      }
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không xử lý được ảnh đã chọn.')
    } finally {
      mediaBatchInFlight = false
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

  async function refreshConversationQaExamples() {
    if (!selectedConv.value)
      return

    try {
      await store.fetchConversationQaExamples(selectedConv.value.id)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không tải được danh sách mẫu AI học.')
    }
  }

  const pendingLearningTasks = new Map()

  watch(
    () => taskCenterStore.items,
    tasks => {
      if (!pendingLearningTasks.size || !Array.isArray(tasks))
        return

      for (const [taskRunId, convId] of pendingLearningTasks.entries()) {
        const task = tasks.find(t => String(t.id) === String(taskRunId))
        if (!task)
          continue

        if (task.status === 'completed') {
          pendingLearningTasks.delete(taskRunId)
          if (Number(selectedConversationId.value) === Number(convId)) {
            store.fetchConversationQaExamples(convId, { silent: true }).catch(() => {})
          }
          const resultMsg = task.meta?.last_message || task.last_message
          if (resultMsg)
            snackbar.info(resultMsg)
        } else if (task.status === 'failed' || task.status === 'cancelled') {
          pendingLearningTasks.delete(taskRunId)
        }
      }
    },
    { deep: false },
  )

  async function distillConversationQaExamples() {
    const convId = selectedConv.value?.id
    if (!convId || store.conversationQaDistilling)
      return

    try {
      const res = await store.distillConversationQaExamples(convId)
      const taskRunId = res?.task_run_id || res?.data?.task_run_id
      if (taskRunId)
        pendingLearningTasks.set(String(taskRunId), convId)

      snackbar.success('Đã đưa hội thoại vào hàng đợi AI Tự Học (tab sẽ tự cập nhật khi lọc xong).')
      taskCenterStore.refresh()
      taskCenterStore.startPolling(4000, false)
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không đưa được hội thoại vào hàng đợi AI Tự Học.')
    }
  }

  async function createConversationQaExample(payload) {
    const convId = selectedConv.value?.id
    if (!convId)
      return

    try {
      await store.createConversationQaExample(convId, payload)
      snackbar.success('Đã lưu và duyệt mẫu Q&A mới cho AI.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không lưu được mẫu Q&A mới.')
    }
  }

  async function updateConversationQaExample({ id, payload }) {
    if (!id)
      return

    try {
      await store.updateQaExample(id, payload)
      snackbar.success('Đã cập nhật mẫu Q&A.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không cập nhật được mẫu Q&A.')
    }
  }

  async function approveConversationQaExample(item) {
    if (!item?.id)
      return

    try {
      await store.approveQaExample(item.id)
      snackbar.success('Đã duyệt mẫu Q&A cho AI sử dụng.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không duyệt được mẫu Q&A.')
    }
  }

  async function unapproveConversationQaExample(item) {
    if (!item?.id)
      return

    try {
      await store.unapproveQaExample(item.id)
      snackbar.success('Đã chuyển mẫu Q&A về trạng thái chờ duyệt.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không bỏ duyệt được mẫu Q&A.')
    }
  }

  async function deleteConversationQaExample(item) {
    if (!item?.id)
      return

    try {
      await store.deleteQaExample(item.id)
      snackbar.success('Đã xóa mẫu Q&A.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không xóa được mẫu Q&A.')
    }
  }

  async function reviewConversationQaCandidate({ candidate, action, payload = {} }) {
    if (!candidate?.id || !action)
      return

    try {
      await store.reviewQaCandidate(candidate.id, {
        action,
        ...payload,
      })

      const msgMap = {
        approve_new: 'Đã duyệt Q&A mới vào Kho Tri thức chung.',
        merge_variant: 'Đã gộp làm biến thể câu hỏi vào Q&A chuẩn (không trùng dòng).',
        replace_existing: 'Đã cập nhật Q&A chuẩn bằng nội dung mới.',
        update_existing: 'Đã cập nhật Q&A chuẩn.',
        reject: 'Đã từ chối ứng viên Q&A khỏi phòng chờ.',
      }
      snackbar.success(msgMap[action] || 'Đã xử lý ứng viên Q&A.')
    } catch (err) {
      snackbar.error(firstErrorMessage(err) || 'Không xử lý được ứng viên Q&A.')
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

  watch(
    activeListFilter,
    async (next, prev) => {
      if (!isChannelWatcherReady)
        return

      const nextIsSpecial = next === 'special'
      const prevIsSpecial = prev === 'special'
      if (nextIsSpecial === prevIsSpecial)
        return

      activePollAbort?.abort()
      activePollAbort = new AbortController()
      await loadConversations(false)
    },
  )

  watch(
    () => store.selectedChannelId,
    async () => {
      if (!isChannelWatcherReady)
        return

      activePollAbort?.abort()
      activePollAbort = new AbortController()
      await loadConversations(false)
    },
  )

  onMounted(async () => {
    await Promise.allSettled([
      store.fetchOptions(),
      store.fetchChannels(),
    ])

    const queryChannelId = Number(route.query.channel_id || 0)
    if (queryChannelId > 0 && store.channels.some(c => Number(c.id) === queryChannelId))
      store.setSelectedChannelId(queryChannelId)
    else if (store.selectedChannelId && !store.channels.some(c => Number(c.id) === Number(store.selectedChannelId)))
      store.setSelectedChannelId(null)

    isChannelWatcherReady = true
    await loadConversations(false)
    realtime.connect()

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

  return {
    store,
    searchChat,
    activeListFilter,
    messageInput,
    mediaPickerMode,
    orderNoticeRefreshKey,
    currentAgentName,
    currentAgentAvatar,
    uiConversations,
    filterItems,
    filteredConversations,
    selectedConv,
    activeMessages,
    activeHasMoreMessages,
    activeCustomerTyping,
    activeAiSummary,
    activeAiNextActions,
    activeAiInsightsMeta,
    activeRollingSummary,
    activeAiSmartReplies,
    activeWorkChecklist,
    activeInternalNotes,
    activeInteractionHistory,
    activeMetrics,
    selectConversation,
    loadConversations,
    loadOlderMessages,
    markActiveConversationSeen,
    handleRefreshAiInsights,
    handleRefreshRollingSummary,
    handleToggleWorkStage,
    sendMessage,
    retryMessage,
    analyzeMessageImage,
    handleGenerateAiDraft,
    handleApproveAiDraft,
    handleDiscardAiDraft,
    useSmartReply,
    addCustomerTag,
    updateCustomerStatus,
    updateConversationStatus,
    updateConversationAiMode,
    updateTrainingSettings,
    saveCustomerContact,
    customerLinkDialog,
    handleSyncCustomer,
    handleLinkCustomer,
    handleCreateAndLinkCustomer,
    handleUnlinkCustomer,
    handlePushCustomerFields,
    addInternalTask,
    toggleInternalTask,
    deleteInternalTask,
    addInternalNote,
    deleteInternalNote,
    goToChannels,
    refreshConversationMedia,
    refreshConversationMembers,
    openMediaPicker,
    onMediaPickerSelected,
    sendMediaFromTab,
    saveInboundMediaItem,
    refreshConversationQaExamples,
    distillConversationQaExamples,
    createConversationQaExample,
    updateConversationQaExample,
    approveConversationQaExample,
    unapproveConversationQaExample,
    deleteConversationQaExample,
    reviewConversationQaCandidate,
  }
}
