<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Hộp thư trực tuyến 3 cột (Unified Live Chat UI).
  =====================================================================

  Cung cấp giao diện trực chat đa kênh kết nối API thực tế (`useOmniInboxStore`):
  - Cột trái: Danh sách hội thoại (tìm kiếm debounce 300ms, lọc kênh, lọc chưa đọc, polling 4s).
  - Cột giữa: Luồng tin nhắn + thẻ duyệt/chỉnh sửa Bản nháp AI + khung soạn text/ảnh từ MediaPickerDialog.
  - Cột phải: Thông tin CRM khách hàng, cửa sổ 24h Meta Messenger, AI Mode, Writing/Visual Style.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - activeConv / messages / replyWindow / draftAttachments: dữ liệu reactive của hội thoại đang mở.
  - buildFilterParams() / loadConversations() / selectConversation(): tải & chọn hội thoại kèm reset unread.
  - handleSend() / handleRetry(): gửi tin nhắn text/ảnh và gửi lại tin lỗi.
  - handleGenerateDraft() / handleApproveDraft() / handleDiscardDraft(): quy trình Bản nháp AI.
  - updateConversationField() / saveCustomerCrm(): cập nhật cấu hình AI và CRM khách hàng.
  - onMediaSelected() / formatTime() / deliveryIcon() / schedulePoll() / scrollToBottom(): tiện ích UI & polling.
  - watcher activeConv.pending_ai_draft_text / bộ lọc / searchQuery: đồng bộ nháp & tự làm mới danh sách.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Dữ liệu realtime từ `useOmniInboxStore` (`conversations`, `activeConversation`, `options`, `channels`).
  - OUTPUT: UI Live Chat 3 cột tương tác API OmniInbox và điều hướng sang Quản lý kênh.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import MediaPickerDialog from '@modules/Media/resources/js/components/MediaPickerDialog.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useOmniInboxStore } from '../stores/omniInbox'
import { useInboxRealtime } from '../composables/useInboxRealtime'

const FALLBACK_POLL_MS = 30000

const router = useRouter()
const snackbar = useSnackbar()
const store = useOmniInboxStore()

const searchQuery = ref('')
const selectedChannelId = ref(null)
const selectedStatus = ref('')
const unreadOnly = ref(false)
const selectedConversationId = ref(null)

const composerText = ref('')
const attachedAsset = ref(null)
const mediaPicker = ref(null)
const messageListRef = ref(null)
const savingMeta = ref(false)
const draftText = ref('')
const editingDraft = ref(false)

const crmForm = reactive({
  display_name: '',
  phone: '',
  email: '',
  address: '',
  notes: '',
})

let pollTimer = null
let searchTimer = null

const realtime = useInboxRealtime({
  onEvent: payload => {
    store.applyRealtimeEvent(payload)
  },
  onReconnect: () => {
    if (document.visibilityState === 'visible') {
      loadConversations(true)
      if (selectedConversationId.value)
        selectConversation(selectedConversationId.value, true)
    }
  },
})

const activeConv = computed(() => store.activeConversation)
const messages = computed(() => activeConv.value?.messages || [])
const replyWindow = computed(() => activeConv.value?.reply_window || null)

const channelFilterItems = computed(() => [
  { title: 'Tất cả kênh', value: null },
  ...store.channels.map(ch => ({ title: ch.name, value: ch.id })),
])

const aiModeItems = [
  { title: 'AI Soạn nháp (Duyệt gửi)', value: 'ai_draft' },
  { title: 'AI Tự động 24/7', value: 'ai_auto' },
  { title: 'Nhân viên tiếp quản', value: 'human_takeover' },
]

const statusItems = [
  { title: 'Đang mở', value: 'open' },
  { title: 'Chờ phản hồi', value: 'pending' },
  { title: 'Đã xử lý', value: 'resolved' },
  { title: 'Lưu trữ', value: 'archived' },
]

const outcomeItems = [
  { title: 'Chưa xác định', value: 'unknown' },
  { title: 'Đã chốt đơn (Won)', value: 'won' },
  { title: 'Không chốt (Lost)', value: 'lost' },
]

const writingProfileItems = computed(() => [
  { title: '— Kế thừa kênh / Settings mặc định —', value: null },
  ...((store.options?.writing_profiles || []).map(p => ({
    title: p.content_type ? `${p.name} (${p.content_type})` : p.name,
    value: p.id,
  }))),
])

const visualStyleItems = computed(() => [
  { title: '— Kế thừa kênh / Settings mặc định —', value: null },
  ...((store.options?.visual_styles || []).map(v => ({
    title: v.name,
    value: v.id,
  }))),
])

const draftAttachments = computed(() => {
  const atts = activeConv.value?.pending_ai_draft_meta_json?.attachments
  return Array.isArray(atts) ? atts : []
})

watch(() => activeConv.value?.pending_ai_draft_text, val => {
  if (!editingDraft.value)
    draftText.value = val || ''
}, { immediate: true })

/**
 * =====================================================================
 * CHỨC NĂNG: Gom tham số lọc hội thoại gửi lên API danh sách.
 * =====================================================================
 *
 * INPUT: không (đọc `searchQuery`, `selectedChannelId`, `selectedStatus`, `unreadOnly`).
 * OUTPUT: Object query params (`per_page`, `search`, `channel_id`, `status`, `unread_only`).
 * =====================================================================
 */
function buildFilterParams() {
  const params = { per_page: 30 }
  if (searchQuery.value.trim())
    params.search = searchQuery.value.trim()
  if (selectedChannelId.value)
    params.channel_id = selectedChannelId.value
  if (selectedStatus.value)
    params.status = selectedStatus.value
  if (unreadOnly.value)
    params.unread_only = 1

  return params
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cuộn khung danh sách tin nhắn xuống dòng mới nhất.
 * =====================================================================
 *
 * INPUT: không. OUTPUT: Promise<void>.
 * =====================================================================
 */
async function scrollToBottom() {
  await nextTick()
  const el = messageListRef.value
  if (el)
    el.scrollTop = el.scrollHeight
}

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách hội thoại theo bộ lọc và tự mở hội thoại đầu nếu chưa chọn.
 * =====================================================================
 *
 * INPUT: silent (boolean) — true khi polling ngầm để không hiện skeleton/toast lỗi.
 * OUTPUT: Promise<void>.
 * =====================================================================
 */
async function loadConversations(silent = false) {
  try {
    await store.fetchConversations(buildFilterParams(), { silent })
    if (!selectedConversationId.value && store.conversations.length)
      await selectConversation(store.conversations[0].id)
  } catch (err) {
    if (!silent)
      snackbar.error(firstErrorMessage(err) || 'Không thể tải danh sách hội thoại.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Chọn và tải chi tiết một hội thoại kèm đồng bộ form CRM cột phải.
 * =====================================================================
 *
 * INPUT: id (number), silent (boolean).
 * OUTPUT: Promise<void>. SIDE EFFECT: gọi API show, cập nhật `crmForm`, cuộn xuống cuối.
 * =====================================================================
 */
async function selectConversation(id, silent = false) {
  if (!id)
    return

  selectedConversationId.value = id
  try {
    const detail = await store.fetchConversation(id, { silent })
    if (detail?.contact) {
      crmForm.display_name = detail.contact.display_name || ''
      crmForm.phone = detail.contact.phone || ''
      crmForm.email = detail.contact.email || ''
      crmForm.address = detail.contact.address || ''
      crmForm.notes = detail.contact.notes || ''
    }
    if (!silent)
      await scrollToBottom()
  } catch (err) {
    if (!silent)
      snackbar.error(firstErrorMessage(err) || 'Không thể tải chi tiết hội thoại.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi tin nhắn văn bản hoặc tệp đính kèm từ MediaPicker vào hội thoại.
 * =====================================================================
 *
 * INPUT: không (đọc `composerText` và `attachedAsset`).
 * OUTPUT: Promise<void>. SIDE EFFECT: gọi API gửi tin, xóa trắng composer và làm mới danh sách.
 * =====================================================================
 */
async function handleSend() {
  if (!selectedConversationId.value || store.sending)
    return

  const text = composerText.value.trim()
  if (!text && !attachedAsset.value?.id)
    return

  const payload = {
    content: text || null,
    ...(attachedAsset.value?.id ? { media_asset_id: attachedAsset.value.id } : {}),
  }

  try {
    await store.sendMessage(selectedConversationId.value, payload)
    composerText.value = ''
    attachedAsset.value = null
    await scrollToBottom()
    await loadConversations(true)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể gửi tin nhắn.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Yêu cầu xếp lại hàng đợi gửi đi cho tin nhắn đang ở trạng thái lỗi.
 * =====================================================================
 *
 * INPUT: msg (Object) — bản ghi tin nhắn cần thử lại.
 * OUTPUT: Promise<void>.
 * =====================================================================
 */
async function handleRetry(msg) {
  if (!selectedConversationId.value || !msg?.id)
    return

  try {
    await store.retryMessage(selectedConversationId.value, msg.id)
    snackbar.info('Đang gửi lại tin nhắn...')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể gửi lại tin nhắn.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gọi AI Agent soạn lại ngay bản nháp phản hồi cho hội thoại đang mở.
 * =====================================================================
 *
 * INPUT: không. OUTPUT: Promise<void>.
 * =====================================================================
 */
async function handleGenerateDraft() {
  if (!selectedConversationId.value || store.aiGenerating)
    return

  editingDraft.value = false
  try {
    await store.generateAiDraft(selectedConversationId.value)
    draftText.value = store.activeConversation?.pending_ai_draft_text || ''
    snackbar.success('AI đã soạn xong bản nháp trả lời.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể tạo bản nháp AI. Hãy kiểm tra AI Provider/Model.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Duyệt gửi bản nháp AI (có hoặc không kèm nội dung chỉnh sửa tay).
 * =====================================================================
 *
 * INPUT: không (đọc `editingDraft` và `draftText`). OUTPUT: Promise<void>.
 * =====================================================================
 */
async function handleApproveDraft() {
  if (!selectedConversationId.value || store.sending)
    return

  const textToSend = editingDraft.value ? draftText.value : null
  try {
    await store.approveAiDraft(selectedConversationId.value, textToSend)
    editingDraft.value = false
    draftText.value = ''
    await scrollToBottom()
    await loadConversations(true)
    snackbar.success('Đã duyệt và đưa bản nháp vào hàng đợi gửi đi.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể duyệt gửi bản nháp AI.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Hủy bỏ bản nháp AI hiện tại trên hội thoại.
 * =====================================================================
 *
 * INPUT: không. OUTPUT: Promise<void>.
 * =====================================================================
 */
async function handleDiscardDraft() {
  if (!selectedConversationId.value)
    return

  try {
    await store.discardAiDraft(selectedConversationId.value)
    editingDraft.value = false
    draftText.value = ''
    snackbar.info('Đã bỏ qua bản nháp AI.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể hủy bản nháp AI.')
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cập nhật một hoặc nhiều trường cấu hình trên hội thoại đang chọn.
 * =====================================================================
 *
 * INPUT: patch (Object) — các trường cần PATCH lên `/conversations/{id}`.
 * OUTPUT: Promise<void>. SIDE EFFECT: bật/tắt `savingMeta` và hiện snackbar.
 * =====================================================================
 */
async function updateConversationField(patch) {
  if (!selectedConversationId.value || savingMeta.value)
    return

  savingMeta.value = true
  try {
    await store.updateConversation(selectedConversationId.value, patch)
    snackbar.success('Đã cập nhật trạng thái hội thoại.')
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể cập nhật hội thoại.')
  } finally {
    savingMeta.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Lưu thông tin CRM khách hàng từ form cột phải lên API.
 * =====================================================================
 *
 * INPUT: không (đọc `crmForm`). OUTPUT: Promise<void>.
 * =====================================================================
 */
async function saveCustomerCrm() {
  await updateConversationField({
    contact: {
      display_name: crmForm.display_name.trim() || null,
      phone: crmForm.phone.trim() || null,
      email: crmForm.email.trim() || null,
      address: crmForm.address.trim() || null,
      notes: crmForm.notes.trim() || null,
    },
  })
}

/**
 * =====================================================================
 * CHỨC NĂNG: Nhận tệp/ảnh đầu tiên được chọn từ `MediaPickerDialog`.
 * =====================================================================
 *
 * INPUT: assets (Array<Object>). OUTPUT: void. SIDE EFFECT: gán `attachedAsset`.
 * =====================================================================
 */
function onMediaSelected(assets) {
  const first = assets?.[0]
  if (first)
    attachedAsset.value = first
}

/**
 * =====================================================================
 * CHỨC NĂNG: Định dạng chuỗi thời gian ISO sang giờ:phút theo locale Việt Nam.
 * =====================================================================
 *
 * INPUT: iso (string|null). OUTPUT: string.
 * =====================================================================
 */
function formatTime(iso) {
  if (!iso)
    return ''
  try {
    return new Date(iso).toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' })
  } catch {
    return ''
  }
}

function normalizedMessageAttachments(msg) {
  const raw = Array.isArray(msg?.attachments_json) ? msg.attachments_json : []
  const seenStickers = new Set()
  const result = []

  for (const att of raw) {
    if (!att || typeof att !== 'object')
      continue
    const isSticker = att.type === 'sticker' || Boolean(att.sticker_id) || msg?.message_type === 'sticker'
    if (isSticker) {
      const key = att.sticker_id ? `id:${att.sticker_id}` : `url:${att.url || ''}`
      if (seenStickers.has(key))
        continue
      seenStickers.add(key)
      result.push({ ...att, _kind: 'sticker' })
    } else if (att.type === 'image') {
      result.push({ ...att, _kind: 'image' })
    } else {
      result.push({ ...att, _kind: 'file' })
    }
  }

  return result
}

/**
 * =====================================================================
 * CHỨC NĂNG: Ánh xạ trạng thái gửi tin (`delivery_status`) sang icon/màu/tiêu đề.
 * =====================================================================
 *
 * INPUT: status (string). OUTPUT: { icon: string, color: string, title: string }.
 * =====================================================================
 */
function deliveryIcon(status) {
  return {
    pending: { icon: 'tabler-clock', color: 'warning', title: 'Đang gửi' },
    sent: { icon: 'tabler-check', color: 'success', title: 'Đã gửi' },
    delivered: { icon: 'tabler-checks', color: 'success', title: 'Đã nhận' },
    failed: { icon: 'tabler-alert-circle', color: 'error', title: 'Gửi lỗi' },
  }[status] || { icon: 'tabler-check', color: 'secondary', title: status }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Lập lịch polling mỗi `POLL_MS` (4s) khi tab trình duyệt đang mở.
 * =====================================================================
 *
 * INPUT: không. OUTPUT: void. SIDE EFFECT: tự gọi lại `loadConversations(true)` & `selectConversation(..., true)`.
 * =====================================================================
 */
function schedulePoll() {
  if (pollTimer)
    clearTimeout(pollTimer)

  pollTimer = setTimeout(async () => {
    if (document.visibilityState === 'visible' && !realtime.isConnected.value) {
      await loadConversations(true)
      if (selectedConversationId.value)
        await selectConversation(selectedConversationId.value, true)
    }
    schedulePoll()
  }, FALLBACK_POLL_MS)
}

watch([selectedChannelId, selectedStatus, unreadOnly], () => {
  loadConversations()
})

watch(searchQuery, () => {
  if (searchTimer)
    clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    loadConversations()
  }, 300)
})

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions(),
    store.fetchChannels(),
    loadConversations(),
  ])
  realtime.connect()
  schedulePoll()
})

onBeforeUnmount(() => {
  if (pollTimer)
    clearTimeout(pollTimer)
  if (searchTimer)
    clearTimeout(searchTimer)
  realtime.disconnect()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-space-between align-center gap-3 mb-4">
      <div>
        <h4 class="text-h4 font-weight-medium mb-1">
          Hộp thư trực tuyến (OmniInbox)
        </h4>
        <div class="text-body-2 text-medium-emphasis">
          Theo dõi tin nhắn đa kênh theo thời gian thực và trả lời khách hàng trực tiếp
        </div>
      </div>

      <div class="d-flex gap-3 align-center">
        <VChip
          v-if="store.conversationStats.unread_total > 0"
          color="primary"
          variant="tonal"
        >
          {{ store.conversationStats.unread_total }} tin chưa đọc
        </VChip>
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-plug-connected"
          @click="router.push({ name: 'admin-omni-inbox-channels' })"
        >
          Quản lý kênh ({{ store.channels.length }})
        </VBtn>
      </div>
    </div>

    <!-- 3-Column Live Chat Workspace -->
    <VCard class="inbox-workspace">
      <VRow no-gutters>
        <!-- CỘT 1: DANH SÁCH HỘI THOẠI -->
        <VCol
          cols="12"
          md="4"
          lg="3"
          class="inbox-column border-e d-flex flex-column"
        >
          <div class="pa-3 border-b">
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm tên khách, SĐT, nội dung..."
              prepend-inner-icon="tabler-search"
              clearable
              class="mb-2"
            />
            <div class="d-flex gap-2 align-center">
              <AppSelect
                v-model="selectedChannelId"
                :items="channelFilterItems"
                density="compact"
                class="flex-grow-1"
              />
              <VBtn
                :color="unreadOnly ? 'primary' : 'secondary'"
                :variant="unreadOnly ? 'flat' : 'tonal'"
                size="small"
                @click="unreadOnly = !unreadOnly"
              >
                Chưa đọc
              </VBtn>
            </div>
          </div>

          <div class="inbox-scroll flex-grow-1">
            <div
              v-if="store.conversationsLoading && !store.conversations.length"
              class="pa-4"
            >
              <VSkeletonLoader type="list-item-avatar-two-line@4" />
            </div>

            <div
              v-else-if="!store.conversations.length"
              class="pa-6 text-center text-medium-emphasis"
            >
              <VIcon
                icon="tabler-inbox-off"
                size="36"
                class="mb-2"
              />
              <div class="text-body-2">
                Chưa có cuộc hội thoại nào. Khi khách nhắn vào Fanpage, cuộc chat sẽ tự xuất hiện tại đây.
              </div>
            </div>

            <VList
              v-else
              lines="two"
              class="py-0"
            >
              <VListItem
                v-for="conv in store.conversations"
                :key="conv.id"
                :active="conv.id === selectedConversationId"
                color="primary"
                class="border-b py-3 cursor-pointer"
                @click="selectConversation(conv.id)"
              >
                <template #prepend>
                  <VAvatar
                    size="40"
                    color="info"
                    variant="tonal"
                  >
                    <VImg
                      v-if="conv.contact?.avatar_url"
                      :src="conv.contact.avatar_url"
                    />
                    <VIcon
                      v-else
                      :icon="conv.channel?.platform_icon || 'tabler-user'"
                    />
                  </VAvatar>
                </template>

                <VListItemTitle class="d-flex align-center justify-space-between gap-2">
                  <span class="font-weight-medium text-truncate">
                    {{ conv.contact?.display_name || 'Khách hàng' }}
                  </span>
                  <span class="text-caption text-medium-emphasis">
                    {{ formatTime(conv.last_message_at) }}
                  </span>
                </VListItemTitle>

                <VListItemSubtitle class="d-flex align-center justify-space-between gap-2 mt-1">
                  <span class="text-truncate text-caption">
                    {{ conv.last_message_preview || 'Chưa có tin nhắn' }}
                  </span>
                  <VBadge
                    v-if="conv.unread_count > 0"
                    :content="conv.unread_count"
                    color="primary"
                    inline
                  />
                </VListItemSubtitle>
              </VListItem>
            </VList>
          </div>
        </VCol>

        <!-- CỘT 2: LUỒNG TIN NHẮN & SOẠN TRẢ LỜI -->
        <VCol
          cols="12"
          md="8"
          lg="6"
          class="inbox-column border-e d-flex flex-column"
        >
          <template v-if="activeConv">
            <!-- Header cuộc trò chuyện -->
            <div class="pa-3 border-b d-flex justify-space-between align-center flex-wrap gap-2">
              <div class="d-flex align-center gap-3">
                <VAvatar
                  size="38"
                  color="info"
                  variant="tonal"
                >
                  <VImg
                    v-if="activeConv.contact?.avatar_url"
                    :src="activeConv.contact.avatar_url"
                  />
                  <VIcon
                    v-else
                    icon="tabler-user"
                  />
                </VAvatar>
                <div>
                  <div class="font-weight-medium">
                    {{ activeConv.contact?.display_name || 'Khách hàng' }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ activeConv.channel?.name }} • {{ activeConv.channel?.platform_label }}
                  </div>
                </div>
              </div>

              <div class="d-flex align-center gap-2">
                <VChip
                  v-if="activeConv.needs_human_attention"
                  size="small"
                  color="error"
                  variant="tonal"
                  prepend-icon="tabler-bell-ringing"
                  :title="activeConv.escalation_reason || 'Cần nhân viên hỗ trợ'"
                >
                  Cần hỗ trợ
                </VChip>
                <VChip
                  v-if="replyWindow"
                  size="small"
                  :color="replyWindow.can_send_free_reply ? 'success' : 'warning'"
                  variant="tonal"
                >
                  {{
                    activeConv.channel?.platform === 'zalo_oa'
                      ? (replyWindow.can_send_free_reply ? 'Trong khung 48h Zalo OA' : 'Quá hạn 48h Zalo OA')
                      : (replyWindow.can_send_free_reply ? 'Trong khung 24h hợp lệ' : 'Quá hạn 24h Meta')
                  }}
                </VChip>
                <VBtn
                  size="small"
                  color="primary"
                  variant="tonal"
                  prepend-icon="tabler-sparkles"
                  :loading="store.aiGenerating"
                  @click="handleGenerateDraft"
                >
                  AI Gợi ý
                </VBtn>
                <VBtn
                  icon="tabler-refresh"
                  size="small"
                  variant="text"
                  :loading="store.activeLoading"
                  @click="selectConversation(activeConv.id)"
                />
              </div>
            </div>

            <!-- Danh sách tin nhắn -->
            <div
              ref="messageListRef"
              class="inbox-scroll flex-grow-1 pa-4 d-flex flex-column gap-3 chat-bg"
            >
              <div
                v-if="!messages.length"
                class="text-center text-medium-emphasis my-auto"
              >
                Chưa có tin nhắn trong cuộc hội thoại này.
              </div>

              <div
                v-for="msg in messages"
                :key="msg.id"
                class="d-flex flex-column"
                :class="msg.direction === 'outbound' ? 'align-end' : 'align-start'"
              >
                <div
                  class="message-bubble rounded-lg"
                  :class="[
                    !msg.content && normalizedMessageAttachments(msg).every(a => a._kind === 'sticker') && normalizedMessageAttachments(msg).length
                      ? 'pa-1'
                      : (msg.direction === 'outbound' ? 'pa-3 bg-primary text-white' : 'pa-3 bg-surface border'),
                  ]"
                >
                  <div
                    v-if="msg.content"
                    class="text-body-2 text-pre-wrap"
                  >
                    {{ msg.content }}
                  </div>

                  <div
                    v-for="(att, idx) in normalizedMessageAttachments(msg)"
                    :key="idx"
                    :class="{ 'mt-2': Boolean(msg.content) || idx > 0 }"
                  >
                    <img
                      v-if="att._kind === 'sticker' && att.url"
                      :src="att.url"
                      alt="Sticker"
                      loading="lazy"
                      referrerpolicy="no-referrer"
                      class="omni-sticker-img"
                    >
                    <VImg
                      v-else-if="att._kind === 'image' && att.url"
                      :src="att.url"
                      max-width="260"
                      rounded
                      cover
                    />
                    <a
                      v-else-if="att.url"
                      :href="att.url"
                      target="_blank"
                      rel="noopener noreferrer"
                      class="text-caption text-decoration-underline"
                    >
                      {{ att.name || 'Xem tệp đính kèm' }}
                    </a>
                  </div>
                </div>

                <div class="d-flex align-center gap-2 mt-1 text-caption text-medium-emphasis">
                  <span>{{ formatTime(msg.sent_at) }}</span>
                  <span v-if="msg.sender_type === 'staff' && msg.sender_name">• {{ msg.sender_name }}</span>
                  <template v-if="msg.direction === 'outbound'">
                    <VIcon
                      :icon="deliveryIcon(msg.delivery_status).icon"
                      :color="deliveryIcon(msg.delivery_status).color"
                      size="14"
                      :title="msg.error_message || deliveryIcon(msg.delivery_status).title"
                    />
                    <VBtn
                      v-if="msg.delivery_status === 'failed'"
                      size="x-small"
                      variant="text"
                      color="error"
                      @click="handleRetry(msg)"
                    >
                      Gửi lại
                    </VBtn>
                  </template>
                </div>

                <div
                  v-if="msg.delivery_status === 'failed' && msg.error_message"
                  class="text-caption text-error mt-1"
                >
                  {{ msg.error_message }}
                </div>
              </div>
            </div>

            <!-- Bản nháp AI gợi ý -->
            <VCard
              v-if="activeConv.pending_ai_draft_text || draftAttachments.length"
              variant="tonal"
              color="primary"
              class="ma-3 mb-0"
            >
              <VCardText class="pa-3">
                <div class="d-flex flex-wrap justify-space-between align-center gap-2 mb-2">
                  <div class="d-flex align-center gap-2 text-subtitle-2 font-weight-medium text-primary">
                    <VIcon
                      icon="tabler-sparkles"
                      size="18"
                    />
                    <span>Bản nháp AI gợi ý</span>
                    <VChip
                      v-if="activeConv.pending_ai_draft_meta_json?.writing_profile_name"
                      size="x-small"
                      variant="outlined"
                    >
                      {{ activeConv.pending_ai_draft_meta_json.writing_profile_name }}
                    </VChip>
                  </div>
                  <div class="d-flex align-center gap-1">
                    <VBtn
                      size="x-small"
                      variant="text"
                      :loading="store.aiGenerating"
                      @click="handleGenerateDraft"
                    >
                      Tạo lại
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="text"
                      @click="editingDraft = !editingDraft"
                    >
                      {{ editingDraft ? 'Xem nhanh' : 'Sửa trước khi gửi' }}
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="text"
                      color="secondary"
                      @click="handleDiscardDraft"
                    >
                      Bỏ qua
                    </VBtn>
                  </div>
                </div>

                <AppTextarea
                  v-if="editingDraft"
                  v-model="draftText"
                  rows="3"
                  auto-grow
                  class="mb-2"
                />
                <div
                  v-else
                  class="text-body-2 text-pre-wrap mb-2"
                >
                  {{ activeConv.pending_ai_draft_text }}
                </div>

                <div
                  v-if="draftAttachments.length"
                  class="d-flex flex-wrap gap-2 mb-2"
                >
                  <VImg
                    v-for="(att, idx) in draftAttachments"
                    :key="idx"
                    :src="att.url"
                    max-width="120"
                    rounded
                    cover
                  />
                </div>

                <div class="d-flex justify-end">
                  <VBtn
                    size="small"
                    color="primary"
                    variant="flat"
                    prepend-icon="tabler-check"
                    :loading="store.sending"
                    @click="handleApproveDraft"
                  >
                    {{ editingDraft ? 'Lưu sửa & Gửi' : 'Duyệt & Gửi' }}
                  </VBtn>
                </div>
              </VCardText>
            </VCard>

            <!-- Cảnh báo cửa sổ 24h -->
            <VAlert
              v-if="replyWindow && !replyWindow.can_send_free_reply"
              type="warning"
              variant="tonal"
              density="compact"
              class="ma-3 mb-0"
            >
              {{ replyWindow.reason }}
            </VAlert>

            <!-- Preview ảnh chuẩn bị gửi -->
            <div
              v-if="attachedAsset"
              class="px-3 pt-2 d-flex align-center gap-2"
            >
              <VChip
                closable
                color="info"
                variant="tonal"
                size="small"
                @click:close="attachedAsset = null"
              >
                <VIcon
                  icon="tabler-photo"
                  size="14"
                  class="me-1"
                />
                {{ attachedAsset.title || `Media #${attachedAsset.id}` }}
              </VChip>
            </div>

            <!-- Khung soạn tin nhắn -->
            <div class="pa-3 border-t d-flex align-end gap-2">
              <VBtn
                icon="tabler-photo-plus"
                variant="tonal"
                color="secondary"
                :disabled="store.sending"
                title="Chọn / tải ảnh từ Thư viện Media"
                @click="mediaPicker?.open()"
              />
              <AppTextarea
                v-model="composerText"
                placeholder="Nhập tin nhắn trả lời khách (Enter để xuống dòng, Ctrl+Enter để gửi)..."
                rows="2"
                auto-grow
                max-rows="4"
                class="flex-grow-1"
                @keydown.ctrl.enter.prevent="handleSend"
              />
              <VBtn
                color="primary"
                prepend-icon="tabler-send"
                :loading="store.sending"
                :disabled="!composerText.trim() && !attachedAsset"
                @click="handleSend"
              >
                Gửi
              </VBtn>
            </div>
          </template>

          <div
            v-else
            class="my-auto text-center pa-8 text-medium-emphasis"
          >
            <VIcon
              icon="tabler-messages"
              size="48"
              class="mb-3"
            />
            <div class="text-h6 mb-1">
              Chọn một hội thoại để bắt đầu tư vấn
            </div>
            <div class="text-body-2">
              Toàn bộ tin nhắn từ Fanpage sẽ đồng bộ tại đây và lưu lại trong hệ thống.
            </div>
          </div>
        </VCol>

        <!-- CỘT 3: NGỮ CẢNH KHÁCH HÀNG & CHẾ ĐỘ VẬN HÀNH -->
        <VCol
          cols="12"
          lg="3"
          class="inbox-column d-flex flex-column"
        >
          <div
            v-if="activeConv"
            class="inbox-scroll pa-4 d-flex flex-column gap-4"
          >
            <div>
              <div class="text-subtitle-2 font-weight-medium mb-2">
                Trạng thái &amp; Chế độ AI
              </div>
              <AppSelect
                :model-value="activeConv.status"
                label="Trạng thái xử lý"
                :items="statusItems"
                class="mb-3"
                @update:model-value="val => updateConversationField({ status: val })"
              />
              <AppSelect
                :model-value="activeConv.ai_mode"
                label="Chế độ AI"
                :items="aiModeItems"
                class="mb-3"
                @update:model-value="val => updateConversationField({ ai_mode: val })"
              />
              <AppSelect
                :model-value="activeConv.outcome"
                label="Kết quả tư vấn"
                :items="outcomeItems"
                class="mb-3"
                @update:model-value="val => updateConversationField({ outcome: val })"
              />
              <AppSelect
                :model-value="activeConv.writing_profile_id"
                label="Writing Style (Ghi đè)"
                :items="writingProfileItems"
                item-title="title"
                item-value="value"
                clearable
                class="mb-3"
                @update:model-value="val => updateConversationField({ writing_profile_id: val || null })"
              />
              <AppSelect
                :model-value="activeConv.visual_style_id"
                label="Visual Style (Ghi đè)"
                :items="visualStyleItems"
                item-title="title"
                item-value="value"
                clearable
                @update:model-value="val => updateConversationField({ visual_style_id: val || null })"
              />

              <VAlert
                v-if="activeConv.is_ai_paused"
                type="info"
                variant="tonal"
                density="compact"
                class="mt-3"
              >
                <div class="d-flex justify-space-between align-center gap-2">
                  <span class="text-caption">AI đang tạm dừng vì nhân viên vừa nhắn.</span>
                  <VBtn
                    size="x-small"
                    color="info"
                    variant="flat"
                    @click="updateConversationField({ resume_ai: true })"
                  >
                    Bật lại AI
                  </VBtn>
                </div>
              </VAlert>
            </div>

            <VDivider />

            <div>
              <div class="text-subtitle-2 font-weight-medium mb-2">
                Thông tin khách hàng (CRM)
              </div>
              <AppTextField
                v-model="crmForm.display_name"
                label="Tên khách hàng"
                class="mb-2"
              />
              <AppTextField
                v-model="crmForm.phone"
                label="Số điện thoại"
                class="mb-2"
              />
              <AppTextField
                v-model="crmForm.email"
                label="Email"
                class="mb-2"
              />
              <AppTextarea
                v-model="crmForm.address"
                label="Địa chỉ giao hàng"
                rows="2"
                class="mb-2"
              />
              <AppTextarea
                v-model="crmForm.notes"
                label="Ghi chú nội bộ"
                rows="2"
                class="mb-3"
              />
              <VBtn
                color="primary"
                variant="tonal"
                block
                :loading="savingMeta"
                @click="saveCustomerCrm"
              >
                Lưu thông tin khách
              </VBtn>
            </div>
          </div>

          <div
            v-else
            class="pa-6 text-center text-medium-emphasis my-auto text-body-2"
          >
            Thông tin khách hàng &amp; cấu hình AI của phiên chat sẽ hiển thị ở đây.
          </div>
        </VCol>
      </VRow>
    </VCard>

    <MediaPickerDialog
      ref="mediaPicker"
      :allowed-kinds="['image']"
      title="Chọn hoặc tạo ảnh gửi khách hàng"
      @select="onMediaSelected"
    />
  </div>
</template>

<style scoped>
.inbox-workspace {
  overflow: hidden;
}

.inbox-column {
  block-size: calc(100vh - 200px);
  min-block-size: 540px;
}

.inbox-scroll {
  overflow-y: auto;
}

.chat-bg {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.message-bubble {
  max-inline-size: 76%;
  word-break: break-word;
}

.omni-sticker-img {
  display: block;
  max-inline-size: 112px;
  max-block-size: 112px;
  inline-size: auto;
  block-size: auto;
  object-fit: contain;
  border-radius: 8px;
}
</style>
