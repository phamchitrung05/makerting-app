<!--
  =====================================================================
  CHỨC NĂNG FILE: Vùng hiển thị danh sách tin nhắn cuộn mượt độc lập
  bên trong `OmniChatConversation.vue`.
  =====================================================================

  Render bóng chat khách hàng & nhân viên/AI, sticker kèm fallback khi lỗi ảnh,
  tệp/hình ảnh đính kèm, trạng thái gửi (pending/sent/failed) + nút Gửi lại,
  hiệu ứng xuất hiện mượt bằng Vue TransitionGroup cho tin nhắn mới, chỉ báo AI
  đang soạn phản hồi và nút nổi cuộn thông minh xuống tin nhắn mới nhất.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - scrollToBottom(behavior): Cuộn vùng tin nhắn xuống đáy ('auto' hoặc 'smooth').
  - handleFeedScroll(): Theo dõi vị trí cuộn để bật nút xuống cuối khi đọc tin cũ.
  - jumpToLatest(): Cuộn mượt xuống cuối và xóa đếm tin mới bên dưới.
  - markStickerFailed() / isStickerFailed(): Dự phòng hiển thị chip Sticker khi URL lỗi.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `conversation`, `messages`, `aiGenerating`, `customerTyping`, `analyzingImageKey`,
  `agentAvatar`, `agentName`, `hasMoreMessages`, `loadingOlderMessages`.
  - OUTPUT: Emit `retryMessage(messageId)`, `analyzeImage({ messageId, attachmentIndex, force })`,
  `loadOlderMessages()`.
  =====================================================================
-->
<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import OmniChatImagePreviewDialog from '../dialogs/OmniChatImagePreviewDialog.vue'
import OmniChatMessageImages from './OmniChatMessageImages.vue'
import OmniChatMessageStickers from './OmniChatMessageStickers.vue'

const props = defineProps({
  conversation: {
    type: Object,
    required: true,
  },
  messages: {
    type: Array,
    default: () => [],
  },
  aiGenerating: {
    type: Boolean,
    default: false,
  },
  customerTyping: {
    type: Object,
    default: null,
  },
  analyzingImageKey: {
    type: String,
    default: '',
  },
  hasMoreMessages: {
    type: Boolean,
    default: false,
  },
  loadingOlderMessages: {
    type: Boolean,
    default: false,
  },
  agentAvatar: {
    type: String,
    default: '',
  },
  agentName: {
    type: String,
    default: '',
  },
})

const emit = defineEmits(['retryMessage', 'analyzeImage', 'loadOlderMessages'])

defineOptions({ name: 'OmniChatMessageFeed' })

const NEAR_BOTTOM_THRESHOLD_PX = 120
const LOAD_OLDER_THRESHOLD_PX = 140

const chatScrollRef = ref(null)
const feedListRef = ref(null)
const animateMessages = shallowRef(false)
const isNearBottom = shallowRef(true)
const unreadBelowCount = shallowRef(0)
const hasLoadedOlderInSession = shallowRef(false)
const previewTarget = ref(null)
const previewDialogOpen = shallowRef(false)

const activePreviewImage = computed(() => {
  const target = previewTarget.value
  if (!target)
    return null

  const foundMsg = (props.messages || []).find(m => m.id === target.messageId)
  const pool = foundMsg?.attachments?.allImages || foundMsg?.attachments?.images || []

  const liveImage = pool.find(img => (
    typeof img === 'object'
    && img !== null
    && img.attachmentIndex === target.attachmentIndex
  ))

  return liveImage || target.fallbackImage || null
})

const isAnalyzingPreviewImage = computed(() => {
  const target = previewTarget.value
  if (!target || !props.analyzingImageKey)
    return false

  return props.analyzingImageKey === `${target.messageId}:${target.attachmentIndex}`
})

let hydratedConversationId = null
let prevMessageCount = 0
let prevFirstMessageId = null
let prevLastMessageId = null
let isPrependingOlder = false
let enableAnimRafId = null
let listResizeObserver = null
let scrollRafId = null
let wheelTargetTop = null
let smoothScrollActiveUntil = 0
let lastObservedListHeight = 0

const customerTypingLabel = computed(() => {
  if (!props.customerTyping)
    return ''

  const name = String(props.customerTyping.senderName || '').trim()
  if (props.conversation?.isGroup && name && name !== 'Khách hàng')
    return `${name} đang nhập`

  return 'Khách đang nhập'
})

function isAiSender(msg) {
  return msg?.senderType === 'ai_auto' || msg?.senderType === 'ai_agent' || msg?.senderRole === 'assistant'
}

function isOwnerSender(msg) {
  return msg?.senderRole === 'owner'
}

function groupAgentLabel(msg) {
  if (isAiSender(msg))
    return props.conversation?.isGroup ? 'Trợ lý AI' : 'AI Agent'

  if (isOwnerSender(msg)) {
    const cleanName = String(msg?.senderName || '').trim()

    return cleanName && cleanName !== 'Chủ shop' ? `Chủ shop (${cleanName})` : 'Chủ shop (Zalo)'
  }

  return props.conversation?.isGroup ? (msg?.senderName || 'Nhân viên') : ''
}

function stopScrollAnimation() {
  if (scrollRafId !== null) {
    cancelAnimationFrame(scrollRafId)
    scrollRafId = null
  }
  wheelTargetTop = null
}

/**
 * CHỨC NĂNG: Mở dialog phóng to hình ảnh đính kèm kèm trạng thái & mô tả AI Vision.
 * INPUT: payload ({ messageId, image } | string). OUTPUT: void.
 */
function openImagePreview(payload) {
  if (!payload)
    return

  if (typeof payload === 'string') {
    previewTarget.value = {
      messageId: null,
      attachmentIndex: null,
      fallbackImage: { url: payload, visionStatus: 'pending' },
    }
  } else {
    const img = payload.image
    if (!img?.url)
      return

    previewTarget.value = {
      messageId: payload.messageId ?? null,
      attachmentIndex: img.attachmentIndex ?? null,
      fallbackImage: img,
    }
  }

  previewDialogOpen.value = true
}

/**
 * CHỨC NĂNG: Chuyển yêu cầu AI Vision đọc ảnh đang mở trong dialog xem trước lên workspace.
 * INPUT: { force: boolean }. OUTPUT: void.
 */
function handleAnalyzePreviewImage({ force = false } = {}) {
  const target = previewTarget.value
  if (!target || target.messageId === null || target.attachmentIndex === null)
    return

  emit('analyzeImage', {
    messageId: target.messageId,
    attachmentIndex: target.attachmentIndex,
    force: Boolean(force),
  })
}

/**
 * CHỨC NĂNG: Dọn state ảnh xem trước sau khi hiệu ứng đóng hộp thoại hoàn tất.
 * INPUT: không. OUTPUT: void.
 */
function handlePreviewClosed() {
  if (!previewDialogOpen.value)
    previewTarget.value = null
}

/**
 * CHỨC NĂNG: Cập nhật cờ gần đáy và tự động gọi tải thêm tin nhắn cũ khi người dùng cuộn lên gần đỉnh.
 */
function handleFeedScroll() {
  const el = chatScrollRef.value
  if (!el)
    return

  const distanceToBottom = el.scrollHeight - el.scrollTop - el.clientHeight
  const near = distanceToBottom <= NEAR_BOTTOM_THRESHOLD_PX

  isNearBottom.value = near
  if (near && unreadBelowCount.value > 0)
    unreadBelowCount.value = 0

  if (
    !isPrependingOlder
    && props.hasMoreMessages
    && !props.loadingOlderMessages
    && hydratedConversationId === (props.conversation?.id ?? null)
    && props.messages.length > 0
    && el.scrollTop <= LOAD_OLDER_THRESHOLD_PX
  ) {
    emit('loadOlderMessages')
  }
}

/**
 * CHỨC NĂNG: Tạo quán tính lăn mượt cho chuột rời trên desktop mà giữ nguyên trackpad gốc.
 * INPUT: WheelEvent $e. OUTPUT: void.
 */
function handleFeedWheel(e) {
  const el = chatScrollRef.value
  if (!el || e.ctrlKey)
    return

  const maxScroll = el.scrollHeight - el.clientHeight
  if (maxScroll <= 1)
    return

  // Giữ trackpad (pixel nhỏ, tần số cao) cuộn native; chỉ nội suy mượt cho bánh xe chuột rời.
  const isDiscreteWheel = e.deltaMode !== 0 || Math.abs(e.deltaY) >= 40
  if (!isDiscreteWheel) {
    stopScrollAnimation()

    return
  }

  e.preventDefault()

  let step = e.deltaY
  if (e.deltaMode === 1)
    step *= 32
  else if (e.deltaMode === 2)
    step *= el.clientHeight * 0.85
  else
    step *= 1.15

  const baseTop = wheelTargetTop !== null ? wheelTargetTop : el.scrollTop

  wheelTargetTop = Math.max(0, Math.min(maxScroll, baseTop + step))

  if (scrollRafId !== null)
    return

  const glideStep = () => {
    const container = chatScrollRef.value
    if (!container || wheelTargetTop === null) {
      stopScrollAnimation()

      return
    }

    const latestMax = container.scrollHeight - container.clientHeight
    const target = Math.max(0, Math.min(latestMax, wheelTargetTop))
    const diff = target - container.scrollTop

    if (Math.abs(diff) < 0.75) {
      container.scrollTop = target
      stopScrollAnimation()

      return
    }

    container.scrollTop += diff * 0.22
    scrollRafId = requestAnimationFrame(glideStep)
  }

  scrollRafId = requestAnimationFrame(glideStep)
}

/**
 * CHỨC NĂNG: Cuộn vùng tin nhắn xuống tin mới nhất bằng easing rAF mượt.
 * INPUT: behavior ('auto' | 'smooth'). OUTPUT: Promise<void>.
 */
async function scrollToBottom(behavior = 'auto') {
  if (behavior === 'smooth')
    smoothScrollActiveUntil = performance.now() + 550

  await nextTick()

  const el = chatScrollRef.value
  if (!el)
    return

  stopScrollAnimation()

  if (behavior !== 'smooth') {
    smoothScrollActiveUntil = 0
    el.scrollTop = el.scrollHeight

    return
  }

  const startTop = el.scrollTop
  const startTime = performance.now()
  const durationMs = 360

  smoothScrollActiveUntil = startTime + durationMs + 100

  const tweenStep = now => {
    const container = chatScrollRef.value
    if (!container) {
      scrollRafId = null
      smoothScrollActiveUntil = 0

      return
    }

    const endTop = Math.max(0, container.scrollHeight - container.clientHeight)
    const elapsed = Math.min(1, (now - startTime) / durationMs)
    const eased = 1 - ((1 - elapsed) ** 3)

    container.scrollTop = startTop + (endTop - startTop) * eased

    if (elapsed < 1) {
      scrollRafId = requestAnimationFrame(tweenStep)
    } else {
      container.scrollTop = endTop
      scrollRafId = null
      smoothScrollActiveUntil = 0
    }
  }

  scrollRafId = requestAnimationFrame(tweenStep)
}

/**
 * CHỨC NĂNG: Bật lại animation cho các tin nhắn mới đến sau khi nạp xong lịch sử.
 */
function scheduleEnableMessageAnimation() {
  if (enableAnimRafId !== null)
    cancelAnimationFrame(enableAnimRafId)

  enableAnimRafId = requestAnimationFrame(() => {
    animateMessages.value = true
    enableAnimRafId = null
  })
}

/**
 * CHỨC NĂNG: Người dùng bấm nút nổi để trượt mượt xuống tin nhắn mới nhất.
 */
function jumpToLatest() {
  unreadBelowCount.value = 0
  isNearBottom.value = true
  scrollToBottom('smooth')
}

function setupResizeObserver() {
  if (listResizeObserver) {
    listResizeObserver.disconnect()
    listResizeObserver = null
  }

  const listEl = feedListRef.value?.$el || feedListRef.value
  if (!listEl || typeof ResizeObserver === 'undefined')
    return

  lastObservedListHeight = listEl.offsetHeight
  listResizeObserver = new ResizeObserver(() => {
    const nextHeight = listEl.offsetHeight
    if (nextHeight === lastObservedListHeight)
      return

    lastObservedListHeight = nextHeight

    // Không chen ngang khi đang nạp tin cũ lên đầu, chạy tween scroll mượt hoặc quán tính chuột.
    if (isPrependingOlder || scrollRafId !== null || performance.now() < smoothScrollActiveUntil)
      return

    if (isNearBottom.value && chatScrollRef.value)
      scrollToBottom('smooth')
  })
  listResizeObserver.observe(listEl)
}

watch(
  () => props.conversation?.id,
  async newId => {
    if (enableAnimRafId !== null) {
      cancelAnimationFrame(enableAnimRafId)
      enableAnimRafId = null
    }

    animateMessages.value = false
    unreadBelowCount.value = 0
    isNearBottom.value = true
    hasLoadedOlderInSession.value = false
    hydratedConversationId = null
    prevMessageCount = 0
    prevFirstMessageId = null
    prevLastMessageId = null
    isPrependingOlder = false

    if (props.messages.length > 0) {
      hydratedConversationId = newId ?? null
      prevMessageCount = props.messages.length
      prevFirstMessageId = props.messages[0]?.id ?? null
      prevLastMessageId = props.messages[props.messages.length - 1]?.id ?? null
      await scrollToBottom('auto')
      setupResizeObserver()
      scheduleEnableMessageAnimation()
    }
  },
  { immediate: true },
)

watch(
  () => props.messages.length,
  async newLen => {
    const convId = props.conversation?.id ?? null
    const firstId = newLen > 0 ? (props.messages[0]?.id ?? null) : null
    const lastId = newLen > 0 ? (props.messages[newLen - 1]?.id ?? null) : null

    if (convId !== hydratedConversationId) {
      if (newLen === 0)
        return

      hydratedConversationId = convId
      prevMessageCount = newLen
      prevFirstMessageId = firstId
      prevLastMessageId = lastId
      unreadBelowCount.value = 0
      isNearBottom.value = true
      hasLoadedOlderInSession.value = false
      animateMessages.value = false

      await scrollToBottom('auto')
      setupResizeObserver()
      scheduleEnableMessageAnimation()

      return
    }

    const isPrependOlder = (
      newLen > prevMessageCount
      && prevFirstMessageId !== null
      && firstId !== null
      && firstId !== prevFirstMessageId
      && lastId === prevLastMessageId
    )

    if (isPrependOlder) {
      const el = chatScrollRef.value
      const prevScrollHeight = el ? el.scrollHeight : 0
      const prevScrollTop = el ? el.scrollTop : 0

      isPrependingOlder = true
      animateMessages.value = false
      hasLoadedOlderInSession.value = true
      stopScrollAnimation()

      prevMessageCount = newLen
      prevFirstMessageId = firstId
      prevLastMessageId = lastId

      await nextTick()

      if (el) {
        const deltaHeight = el.scrollHeight - prevScrollHeight

        el.scrollTop = Math.max(0, prevScrollTop + deltaHeight)
      }

      const listEl = feedListRef.value?.$el || feedListRef.value
      if (listEl)
        lastObservedListHeight = listEl.offsetHeight

      isPrependingOlder = false
      scheduleEnableMessageAnimation()

      return
    }

    if (newLen > prevMessageCount) {
      const diff = newLen - prevMessageCount
      const newest = props.messages[newLen - 1]
      const shouldAutoFollow = newest?.sender === 'agent' || isNearBottom.value

      prevMessageCount = newLen
      prevFirstMessageId = firstId
      prevLastMessageId = lastId
      if (shouldAutoFollow) {
        unreadBelowCount.value = 0
        scrollToBottom('smooth')
      } else {
        unreadBelowCount.value += diff
      }

      return
    }

    prevMessageCount = newLen
    prevFirstMessageId = firstId
    prevLastMessageId = lastId
  },
)

watch(
  () => props.aiGenerating,
  active => {
    if (active && isNearBottom.value)
      scrollToBottom('smooth')
  },
)

onMounted(() => {
  setupResizeObserver()
})

onBeforeUnmount(() => {
  stopScrollAnimation()

  if (enableAnimRafId !== null)
    cancelAnimationFrame(enableAnimRafId)

  if (listResizeObserver) {
    listResizeObserver.disconnect()
    listResizeObserver = null
  }
})
</script>

<template>
  <div class="omni-feed-shell position-relative d-flex flex-column">
    <div
      ref="chatScrollRef"
      class="omni-chat-scroll omni-chat-canvas pa-4"
      @scroll.passive="handleFeedScroll"
      @wheel="handleFeedWheel"
      @pointerdown="stopScrollAnimation"
      @touchstart.passive="stopScrollAnimation"
    >
      <div
        v-if="messages.length === 0 && !aiGenerating"
        class="text-center text-body-2 text-medium-emphasis my-10"
      >
        Chưa có tin nhắn nào trong cuộc hội thoại này.
      </div>

      <template v-else>
        <!-- Thanh trạng thái tự động tải thêm tin nhắn cũ ở đỉnh khung chat -->
        <div
          v-if="loadingOlderMessages || hasMoreMessages || hasLoadedOlderInSession"
          class="d-flex justify-center mb-4"
        >
          <VChip
            v-if="loadingOlderMessages"
            size="small"
            color="primary"
            variant="tonal"
          >
            <VProgressCircular
              indeterminate
              size="14"
              width="2"
              color="primary"
              class="me-2"
            />
            Đang tải thêm tin nhắn cũ hơn...
          </VChip>

          <VBtn
            v-else-if="hasMoreMessages"
            size="x-small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-history"
            @click="emit('loadOlderMessages')"
          >
            Tải thêm tin nhắn cũ hơn
          </VBtn>

          <span
            v-else-if="hasLoadedOlderInSession"
            class="text-caption text-disabled"
          >
            Đã hiển thị từ tin nhắn đầu tiên
          </span>
        </div>

        <TransitionGroup
          ref="feedListRef"
          :name="animateMessages ? 'omni-msg' : undefined"
          tag="div"
          class="d-flex flex-column gap-4"
        >
          <div
            v-for="msg in messages"
            :key="msg.id"
            class="d-flex flex-column"
            :class="[
              msg.sender === 'agent' ? 'align-end omni-msg-row--agent' : 'align-start omni-msg-row--customer',
            ]"
          >
            <!-- Tin nhắn từ khách hàng -->
            <div
              v-if="msg.sender === 'customer'"
              class="d-flex align-start omni-bubble-wrap"
            >
              <VAvatar
                size="32"
                color="primary"
                variant="tonal"
                class="me-3 mt-1 flex-shrink-0 border"
              >
                <VImg
                  v-if="msg.senderAvatar || conversation.avatar"
                  :src="msg.senderAvatar || conversation.avatar"
                  :alt="msg.senderName || conversation.name"
                  cover
                />
                <VIcon
                  v-else
                  icon="tabler-user"
                  size="16"
                />
              </VAvatar>

              <div>
                <div
                  v-if="conversation.isGroup && msg.senderName"
                  class="text-caption font-weight-medium text-medium-emphasis mb-1 ms-1"
                >
                  {{ msg.senderName }}
                </div>

                <div
                  v-if="msg.replyTo"
                  class="omni-reply-quote mb-1 px-2 py-1 rounded border-s-lg text-caption bg-var-theme-surface"
                >
                  <div class="font-weight-medium text-medium-emphasis text-truncate">
                    <VIcon
                      icon="tabler-corner-up-left"
                      size="12"
                      class="me-1"
                    />
                    {{ msg.replyTo.senderName }}
                  </div>
                  <div class="text-disabled text-truncate">
                    {{ msg.replyTo.text }}
                  </div>
                </div>

                <div
                  v-if="msg.text"
                  class="omni-customer-bubble pa-3 rounded bg-surface border text-body-2 text-high-emphasis"
                >
                  {{ msg.text }}
                </div>

                <OmniChatMessageStickers
                  :stickers="msg.stickers || []"
                  :has-text="Boolean(msg.text)"
                />

                <!-- Đính kèm hình ảnh / tệp từ khách hàng -->
                <div
                  v-if="msg.attachments"
                  class="d-flex align-center flex-wrap gap-2"
                  :class="{ 'mt-2': Boolean(msg.text || msg.stickers?.length) }"
                >
                  <div
                    v-if="msg.attachments.contactCard"
                    class="pa-2 rounded border bg-surface d-flex align-center gap-2"
                  >
                    <VAvatar
                      :image="msg.attachments.contactCard.avatar || undefined"
                      color="primary"
                      variant="tonal"
                      size="34"
                    >
                      <VIcon
                        v-if="!msg.attachments.contactCard.avatar"
                        icon="tabler-address-book"
                        size="18"
                      />
                    </VAvatar>
                    <div>
                      <div class="text-body-2 font-weight-medium text-high-emphasis">
                        {{ msg.attachments.contactCard.title }}
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        {{ msg.attachments.contactCard.phone ? `Danh thiếp Zalo · ${msg.attachments.contactCard.phone}` : 'Danh thiếp Zalo' }}
                      </div>
                    </div>
                  </div>

                  <div
                    v-if="msg.attachments.file"
                    class="pa-2 rounded border bg-surface d-flex align-center gap-2"
                  >
                    <VAvatar
                      color="info"
                      size="32"
                      rounded
                    >
                      <VIcon
                        icon="tabler-file"
                        size="16"
                        color="white"
                      />
                    </VAvatar>
                    <div>
                      <div class="text-body-2 font-weight-medium text-high-emphasis">
                        {{ msg.attachments.file.name }}
                      </div>
                      <div class="text-caption text-disabled">
                        {{ msg.attachments.file.size }}
                      </div>
                    </div>
                    <IconBtn
                      v-if="msg.attachments.file.url"
                      :href="msg.attachments.file.url"
                      target="_blank"
                      rel="noopener noreferrer"
                      size="small"
                    >
                      <VIcon
                        icon="tabler-download"
                        size="18"
                      />
                    </IconBtn>
                  </div>

                  <OmniChatMessageImages
                    :message-id="msg.id"
                    :images="msg.attachments.images || []"
                    :extra-count="msg.attachments.extraImagesCount || 0"
                    :analyzing-image-key="analyzingImageKey"
                    @preview="openImagePreview"
                  />
                </div>

                <div class="text-caption text-disabled mt-1 ms-1">
                  {{ msg.time }}
                </div>
              </div>
            </div>

            <!-- Tin nhắn từ nhân viên / AI -->
            <div
              v-else
              class="d-flex flex-column align-end omni-bubble-wrap"
            >
              <div class="d-flex align-start justify-end">
                <div class="d-flex flex-column align-end me-3">
                  <div
                    v-if="msg.replyTo"
                    class="omni-reply-quote mb-1 px-2 py-1 rounded border-s-lg text-caption bg-var-theme-surface"
                  >
                    <div class="font-weight-medium text-medium-emphasis text-truncate">
                      <VIcon
                        icon="tabler-corner-up-left"
                        size="12"
                        class="me-1"
                      />
                      {{ msg.replyTo.senderName }}
                    </div>
                    <div class="text-disabled text-truncate">
                      {{ msg.replyTo.text }}
                    </div>
                  </div>

                  <div
                    v-if="msg.text"
                    class="omni-agent-bubble pa-3 rounded bg-primary text-white text-body-2"
                  >
                    {{ msg.text }}
                  </div>

                  <OmniChatMessageStickers
                    :stickers="msg.stickers || []"
                    :has-text="Boolean(msg.text)"
                    align-end
                  />

                  <!-- Đính kèm hình ảnh / tệp từ nhân viên / AI -->
                  <div
                    v-if="msg.attachments"
                    class="d-flex align-center flex-wrap justify-end gap-2"
                    :class="{ 'mt-2': Boolean(msg.text || msg.stickers?.length) }"
                  >
                    <div
                      v-if="msg.attachments.contactCard"
                      class="pa-2 rounded border bg-surface d-flex align-center gap-2"
                    >
                      <VAvatar
                        :image="msg.attachments.contactCard.avatar || undefined"
                        color="primary"
                        variant="tonal"
                        size="34"
                      >
                        <VIcon
                          v-if="!msg.attachments.contactCard.avatar"
                          icon="tabler-address-book"
                          size="18"
                        />
                      </VAvatar>
                      <div>
                        <div class="text-body-2 font-weight-medium text-high-emphasis">
                          {{ msg.attachments.contactCard.title }}
                        </div>
                        <div class="text-caption text-medium-emphasis">
                          {{ msg.attachments.contactCard.phone ? `Danh thiếp Zalo · ${msg.attachments.contactCard.phone}` : 'Danh thiếp Zalo' }}
                        </div>
                      </div>
                    </div>

                    <div
                      v-if="msg.attachments.file"
                      class="pa-2 rounded border bg-surface d-flex align-center gap-2"
                    >
                      <VAvatar
                        color="error"
                        size="32"
                        rounded
                      >
                        <VIcon
                          icon="tabler-file"
                          size="16"
                          color="white"
                        />
                      </VAvatar>
                      <div>
                        <div class="text-body-2 font-weight-medium text-high-emphasis">
                          {{ msg.attachments.file.name }}
                        </div>
                        <div class="text-caption text-disabled">
                          {{ msg.attachments.file.size }}
                        </div>
                      </div>
                      <IconBtn
                        v-if="msg.attachments.file.url"
                        :href="msg.attachments.file.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        size="small"
                      >
                        <VIcon
                          icon="tabler-download"
                          size="18"
                        />
                      </IconBtn>
                    </div>

                    <OmniChatMessageImages
                      :message-id="msg.id"
                      :images="msg.attachments.images || []"
                      :extra-count="msg.attachments.extraImagesCount || 0"
                      :analyzing-image-key="analyzingImageKey"
                      align-end
                      @preview="openImagePreview"
                    />
                  </div>
                </div>

                <VAvatar
                  size="32"
                  :color="isAiSender(msg) ? 'info' : (isOwnerSender(msg) ? 'warning' : 'secondary')"
                  variant="tonal"
                  class="mt-1 flex-shrink-0 border"
                >
                  <VImg
                    v-if="!isAiSender(msg) && (msg.senderAvatar || (!isOwnerSender(msg) && agentAvatar))"
                    :src="msg.senderAvatar || agentAvatar"
                    :alt="groupAgentLabel(msg) || agentName"
                    cover
                  />
                  <VIcon
                    v-else
                    :icon="isAiSender(msg) ? 'tabler-robot' : (isOwnerSender(msg) ? 'tabler-crown' : 'tabler-headset')"
                    size="16"
                  />
                </VAvatar>
              </div>

              <div class="d-flex align-center text-caption text-disabled mt-1 me-11 gap-1">
                <span
                  v-if="groupAgentLabel(msg)"
                  class="font-weight-medium"
                  :class="isAiSender(msg) ? 'text-info' : (isOwnerSender(msg) ? 'text-warning' : 'text-primary')"
                >
                  {{ groupAgentLabel(msg) }} •
                </span>
                <span>{{ msg.time }}</span>
                <VIcon
                  v-if="msg.deliveryStatus === 'failed'"
                  icon="tabler-alert-circle"
                  color="error"
                  size="14"
                />
                <VIcon
                  v-else-if="msg.deliveryStatus === 'pending'"
                  icon="tabler-clock"
                  color="warning"
                  size="14"
                />
                <VIcon
                  v-else
                  icon="tabler-checks"
                  color="primary"
                  size="14"
                />
                <VBtn
                  v-if="msg.deliveryStatus === 'failed'"
                  size="x-small"
                  variant="text"
                  color="error"
                  @click="emit('retryMessage', msg.id)"
                >
                  Gửi lại
                </VBtn>
              </div>
            </div>
          </div>

          <!-- Chỉ báo khách hàng đang gõ tin nhắn (real-time từ Zalo) -->
          <div
            v-if="customerTyping"
            key="__customer_typing_indicator__"
            class="d-flex flex-column align-start omni-msg-row--customer"
          >
            <div class="d-flex align-center justify-start gap-2">
              <VAvatar
                size="32"
                color="primary"
                variant="tonal"
                class="flex-shrink-0 border"
              >
                <VIcon
                  icon="tabler-pencil"
                  size="16"
                />
              </VAvatar>
              <div class="omni-typing-pill px-3 py-2 rounded bg-surface border d-flex align-center gap-2">
                <span class="text-caption text-medium-emphasis">{{ customerTypingLabel }}</span>
                <span class="omni-typing-dots">
                  <span />
                  <span />
                  <span />
                </span>
              </div>
            </div>
          </div>

          <!-- Chỉ báo AI đang soạn phản hồi -->
          <div
            v-if="aiGenerating"
            key="__ai_typing_indicator__"
            class="d-flex flex-column align-end omni-msg-row--agent"
          >
            <div class="d-flex align-center justify-end gap-2">
              <div class="omni-typing-pill px-3 py-2 rounded bg-surface border d-flex align-center gap-2">
                <span class="text-caption text-medium-emphasis">AI đang soạn</span>
                <span class="omni-typing-dots">
                  <span />
                  <span />
                  <span />
                </span>
              </div>
              <VAvatar
                size="32"
                color="info"
                variant="tonal"
                class="flex-shrink-0 border"
              >
                <VIcon
                  icon="tabler-robot"
                  size="16"
                />
              </VAvatar>
            </div>
          </div>
        </TransitionGroup>
      </template>
    </div>

    <!-- Nút nổi cuộn xuống cuối / báo tin nhắn mới -->
    <Transition name="omni-fab">
      <div
        v-if="!isNearBottom || unreadBelowCount > 0"
        class="omni-scroll-fab-wrap"
      >
        <VBtn
          size="small"
          :color="unreadBelowCount > 0 ? 'primary' : 'surface'"
          :variant="unreadBelowCount > 0 ? 'flat' : 'elevated'"
          rounded="pill"
          prepend-icon="tabler-arrow-down"
          class="omni-scroll-fab"
          @click="jumpToLatest"
        >
          {{ unreadBelowCount > 0 ? `Tin nhắn mới (${unreadBelowCount})` : 'Xuống cuối' }}
        </VBtn>
      </div>
    </Transition>

    <!-- Hộp thoại xem lớn hình ảnh trong khung chat kèm mô tả AI Vision -->
    <OmniChatImagePreviewDialog
      v-model="previewDialogOpen"
      :image="activePreviewImage"
      :analyzing="isAnalyzingPreviewImage"
      @analyze="handleAnalyzePreviewImage"
      @closed="handlePreviewClosed"
    />
  </div>
</template>

<style scoped>
.omni-feed-shell {
  overflow: hidden;
  flex: 1 1 0%;
  block-size: 100%;
  min-block-size: 0;
}

.omni-feed-shell > .omni-chat-canvas {
  flex: 1 1 0%;
  background-color: rgba(var(--v-theme-on-surface), 0.03);
  block-size: auto;
  min-block-size: 0;
  overflow-anchor: none;
  overflow-x: hidden;
  overflow-y: auto;
  overscroll-behavior: contain;
  scrollbar-color: rgba(var(--v-theme-on-surface), 0.22) transparent;
  scrollbar-width: thin;
}

.omni-chat-canvas::-webkit-scrollbar {
  inline-size: 6px;
}

.omni-chat-canvas::-webkit-scrollbar-track {
  background: transparent;
}

.omni-chat-canvas::-webkit-scrollbar-thumb {
  border-radius: 6px;
  background-color: rgba(var(--v-theme-on-surface), 0.22);
}

.omni-chat-canvas::-webkit-scrollbar-thumb:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.36);
}

.omni-bubble-wrap {
  max-inline-size: 88%;
}

.omni-customer-bubble {
  border-start-start-radius: 4px !important;
  line-height: 1.5;
  white-space: pre-line;
}

.omni-agent-bubble {
  border-start-end-radius: 4px !important;
  line-height: 1.5;
  white-space: pre-line;
}

.omni-lightbox-img {
  display: block;
  block-size: auto;
  inline-size: auto;
  max-block-size: 72vh;
  max-inline-size: 100%;
  object-fit: contain;
}

/* Hiệu ứng xuất hiện mượt cho tin nhắn mới (GPU composited) */
.omni-msg-move,
.omni-msg-enter-active {
  transition:
    opacity 0.28s cubic-bezier(0.16, 1, 0.3, 1),
    transform 0.34s cubic-bezier(0.16, 1, 0.3, 1);
  will-change: opacity, transform;
}

.omni-msg-row--customer.omni-msg-enter-from {
  opacity: 0;
  transform: translate3d(-12px, 14px, 0) scale(0.96);
}

.omni-msg-row--agent.omni-msg-enter-from {
  opacity: 0;
  transform: translate3d(12px, 14px, 0) scale(0.96);
}

/* Trích dẫn tin nhắn gốc phía trên bong bóng chat (Reply Quote) */
.omni-reply-quote {
  border-inline-start: 3px solid rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  max-inline-size: 320px;
}

/* Chỉ báo 3 chấm nhịp nhàng khi AI đang xử lý */
.omni-typing-dots {
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

.omni-typing-dots span {
  border-radius: 50%;
  animation: omni-dot-bounce 1.2s infinite ease-in-out both;
  background-color: rgb(var(--v-theme-primary));
  block-size: 5px;
  inline-size: 5px;
}

.omni-typing-dots span:nth-child(2) {
  animation-delay: 0.15s;
}

.omni-typing-dots span:nth-child(3) {
  animation-delay: 0.3s;
}

@keyframes omni-dot-bounce {
  0%,
  80%,
  100% {
    opacity: 0.35;
    transform: translateY(0) scale(0.8);
  }

  40% {
    opacity: 1;
    transform: translateY(-3px) scale(1);
  }
}

/* Nút cuộn xuống cuối nổi giữa đáy khung chat */
.omni-scroll-fab-wrap {
  position: absolute;
  z-index: 4;
  inset-block-end: 12px;
  inset-inline-start: 50%;
  pointer-events: none;
  transform: translateX(-50%);
}

.omni-scroll-fab {
  box-shadow: 0 4px 14px rgba(0, 0, 0, 14%);
  pointer-events: auto;
}

.omni-fab-enter-active,
.omni-fab-leave-active {
  transition:
    opacity 0.2s ease,
    transform 0.22s cubic-bezier(0.22, 1, 0.36, 1);
}

.omni-fab-enter-from,
.omni-fab-leave-to {
  opacity: 0;
  transform: translate3d(-50%, 10px, 0) scale(0.95);
}

@media (prefers-reduced-motion: reduce) {
  .omni-msg-enter-active,
  .omni-fab-enter-active,
  .omni-fab-leave-active,
  .omni-typing-dots span {
    animation: none !important;
    transition: none !important;
  }
}
</style>
