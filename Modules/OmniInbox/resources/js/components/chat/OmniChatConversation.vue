<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột giữa hiển thị luồng chat & khung soạn tin nhắn kết nối API.
  =====================================================================

  Gồm 3 phần chuẩn Section 5 + trạng thái trống khi chưa chọn hội thoại:
  1. Header hội thoại + menu đổi trạng thái xử lý & chế độ AI + SLA 24h/48h.
  2. Vùng lịch sử tin nhắn cuộn độc lập bằng `PerfectScrollbar` (kèm trạng thái gửi/retry).
  3. Thanh bản nháp AI (nếu có) + Khung soạn tin nhắn (`AppTextField`) + mẫu trả lời nhanh.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - scrollToBottom(): cuộn danh sách tin nhắn xuống cuối khi đổi hội thoại hoặc gửi tin.
  - updateMessageInput(val): đồng bộ nội dung khung soạn tin lên component cha.
  - handleSend(): phát sự kiện `send` khi submit form.
  - applyQuickReply(text): điền nhanh mẫu trả lời vào ô nhập.
  - watcher props.messages.length / props.conversation.id: tự cuộn xuống cuối.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `conversation`, `messages`, `messageInput`, `sending`, `aiGenerating`,
  `quickReplies`, `aiSmartReplies`, `agentAvatar`, `agentName`.
  - OUTPUT: emit `update:messageInput`, `send`, `retryMessage`, `useSmartReply`,
  `generateAiDraft`, `approveAiDraft`, `discardAiDraft`, `updateStatus`,
  `updateAiMode`, `connectChannel`.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'

const props = defineProps({
  conversation: {
    type: Object,
    default: null,
  },
  messages: {
    type: Array,
    default: () => [],
  },
  messageInput: {
    type: String,
    default: '',
  },
  sending: {
    type: Boolean,
    default: false,
  },
  aiGenerating: {
    type: Boolean,
    default: false,
  },
  quickReplies: {
    type: Array,
    default: () => [],
  },
  aiSmartReplies: {
    type: Array,
    default: () => [],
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

const emit = defineEmits([
  'update:messageInput',
  'send',
  'retryMessage',
  'useSmartReply',
  'generateAiDraft',
  'approveAiDraft',
  'discardAiDraft',
  'updateStatus',
  'updateAiMode',
  'connectChannel',
  'openComposerMedia',
])

const statusOptions = [
  { value: 'open', label: 'Đang xử lý', color: 'success' },
  { value: 'pending', label: 'Chờ phản hồi', color: 'warning' },
  { value: 'resolved', label: 'Đã hoàn tất', color: 'secondary' },
  { value: 'spam', label: 'Spam', color: 'error' },
]

const aiModeOptions = [
  { value: 'ai_draft', label: 'AI Soạn nháp' },
  { value: 'ai_auto', label: 'AI Tự động 24/7' },
  { value: 'human_takeover', label: 'Nhân viên trực tiếp' },
]

const chatScrollRef = ref(null)

const draftImageAttachments = computed(() => {
  const atts = props.conversation?.pendingAiDraftMeta?.attachments
  if (!Array.isArray(atts))
    return []

  return atts.filter(att => att?.url)
})

const failedStickerKeys = ref({})

function markStickerFailed(url) {
  if (!url)
    return
  failedStickerKeys.value = {
    ...failedStickerKeys.value,
    [url]: true,
  }
}

function isStickerFailed(url) {
  return Boolean(url && failedStickerKeys.value[url])
}

function currentStatusMeta(status) {
  return statusOptions.find(item => item.value === status) || statusOptions[0]
}

function currentAiModeLabel(mode) {
  return aiModeOptions.find(item => item.value === mode)?.label || 'AI Soạn nháp'
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cuộn vùng tin nhắn xuống tin mới nhất và cập nhật PerfectScrollbar.
 * =====================================================================
 *
 * INPUT:
 * - Không có (đọc trực tiếp DOM element của `chatScrollRef`).
 *
 * OUTPUT:
 * - Promise<void>: cuộn thanh trượt xuống đáy sau khi DOM render xong.
 * =====================================================================
 */
async function scrollToBottom() {
  await nextTick()

  const el = chatScrollRef.value?.$el || chatScrollRef.value
  if (el) {
    el.scrollTop = el.scrollHeight
    chatScrollRef.value?.ps?.update()
  }
}

watch(
  () => [props.conversation?.id, props.messages.length],
  () => {
    scrollToBottom()
  },
  { immediate: true },
)

/**
 * =====================================================================
 * CHỨC NĂNG: Đồng bộ nội dung ô soạn tin với state của component cha.
 * =====================================================================
 *
 * INPUT:
 * - value (string|null): văn bản đang nhập.
 *
 * OUTPUT:
 * - void: emit `update:messageInput`.
 * =====================================================================
 */
function updateMessageInput(value) {
  emit('update:messageInput', value || '')
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi tin nhắn hiện tại khi submit form hoặc nhấn nút Gửi.
 * =====================================================================
 *
 * INPUT:
 * - Không có.
 *
 * OUTPUT:
 * - void: emit `send`.
 * =====================================================================
 */
function handleSend() {
  emit('send')
}

/**
 * =====================================================================
 * CHỨC NĂNG: Điền mẫu trả lời nhanh hoặc gợi ý AI vào ô soạn tin.
 * =====================================================================
 *
 * INPUT:
 * - text (string): nội dung mẫu cần chèn.
 *
 * OUTPUT:
 * - void: emit `update:messageInput`.
 * =====================================================================
 */
function applyQuickReply(text) {
  emit('update:messageInput', text)
}
</script>

<template>
  <VCol
    cols="12"
    md="5"
    class="omni-chat-col border-e d-flex flex-column"
  >
    <div
      v-if="!props.conversation"
      class="h-100 d-flex flex-column align-center justify-center pa-8 text-center"
    >
      <VAvatar
        size="64"
        color="primary"
        variant="tonal"
        class="mb-4"
      >
        <VIcon
          icon="tabler-messages"
          size="32"
        />
      </VAvatar>
      <div class="text-h6 mb-2">
        Sẵn sàng tiếp nhận hội thoại
      </div>
      <div class="text-body-2 text-medium-emphasis mb-5">
        Chọn một cuộc hội thoại ở cột trái hoặc kết nối Facebook Fanpage để bắt đầu nhắn tin thật.
      </div>
      <VBtn
        color="primary"
        prepend-icon="tabler-plug-connected"
        @click="emit('connectChannel')"
      >
        Quản lý Kênh kết nối
      </VBtn>
    </div>

    <template v-else>
      <!-- Header khung chat -->
      <div class="flex-shrink-0">
        <div class="px-4 py-2 border-b d-flex justify-space-between align-center flex-wrap gap-2">
          <div class="d-flex align-center">
            <VAvatar
              size="40"
              color="primary"
              variant="tonal"
              class="me-3 border"
            >
              <VImg
                v-if="props.conversation.avatar"
                :src="props.conversation.avatar"
                :alt="props.conversation.name"
                cover
              />
              <VIcon
                v-else
                icon="tabler-user"
                size="20"
              />
            </VAvatar>

            <div>
              <div class="text-h6 font-weight-medium text-high-emphasis">
                {{ props.conversation.name }}
              </div>
              <div class="d-flex align-center gap-2 text-caption text-medium-emphasis">
                <VAvatar
                  size="20"
                  rounded
                  :style="{ background: props.conversation.brandBg }"
                >
                  <span
                    v-if="props.conversation.platformText"
                    class="text-caption font-weight-bold text-white"
                  >
                    {{ props.conversation.platformText }}
                  </span>
                  <VIcon
                    v-else
                    :icon="props.conversation.platformIcon || 'tabler-message-circle'"
                    color="white"
                    size="13"
                  />
                </VAvatar>
                <span>{{ props.conversation.channelLabel }}</span>
              </div>
            </div>
          </div>

          <div class="d-flex align-center gap-1">
            <VMenu>
              <template #activator="{ props: menuProps }">
                <VChip
                  v-bind="menuProps"
                  size="small"
                  :color="currentStatusMeta(props.conversation.status).color"
                  variant="tonal"
                  label
                  append-icon="tabler-chevron-down"
                  class="cursor-pointer"
                >
                  {{ currentStatusMeta(props.conversation.status).label }}
                </VChip>
              </template>
              <VList density="compact">
                <VListItem
                  v-for="opt in statusOptions"
                  :key="opt.value"
                  @click="emit('updateStatus', opt.value)"
                >
                  <VListItemTitle>{{ opt.label }}</VListItemTitle>
                </VListItem>
              </VList>
            </VMenu>

            <IconBtn
              size="small"
              aria-label="Đánh dấu hoàn tất"
              @click="emit('updateStatus', 'resolved')"
            >
              <VIcon
                icon="tabler-circle-check"
                size="18"
              />
            </IconBtn>
          </div>
        </div>

        <!-- Thanh phụ: chế độ AI, SLA & độ ưu tiên -->
        <div class="px-4 py-2 border-b d-flex justify-space-between align-center flex-wrap gap-2 omni-subbar">
          <VMenu>
            <template #activator="{ props: aiMenuProps }">
              <div class="d-flex align-center gap-2">
                <span class="text-caption text-medium-emphasis">Điều phối:</span>
                <VChip
                  v-bind="aiMenuProps"
                  size="small"
                  variant="outlined"
                  color="primary"
                  label
                  class="cursor-pointer"
                >
                  <VIcon
                    icon="tabler-robot"
                    size="14"
                    class="me-1"
                  />
                  {{ currentAiModeLabel(props.conversation.aiMode) }}
                  <VIcon
                    icon="tabler-chevron-down"
                    size="14"
                    class="ms-1"
                  />
                </VChip>
              </div>
            </template>
            <VList density="compact">
              <VListItem
                v-for="mode in aiModeOptions"
                :key="mode.value"
                @click="emit('updateAiMode', mode.value)"
              >
                <VListItemTitle>{{ mode.label }}</VListItemTitle>
              </VListItem>
            </VList>
          </VMenu>

          <VChip
            size="small"
            :color="props.conversation.slaColor || 'warning'"
            variant="tonal"
            label
            prepend-icon="tabler-clock"
          >
            {{ props.conversation.slaText }}
          </VChip>

          <div class="d-flex align-center gap-1">
            <VIcon
              icon="tabler-flame"
              :color="props.conversation.priorityColor || 'info'"
              size="16"
            />
            <span class="text-caption text-medium-emphasis">Ưu tiên:</span>
            <VChip
              size="x-small"
              :color="props.conversation.priorityColor || 'info'"
              variant="tonal"
              label
            >
              {{ props.conversation.priorityLabel || 'Bình thường' }}
            </VChip>
          </div>
        </div>
      </div>

      <!-- Vùng lịch sử tin nhắn -->
      <PerfectScrollbar
        ref="chatScrollRef"
        :options="{ wheelPropagation: false, suppressScrollX: true }"
        class="omni-chat-scroll omni-chat-canvas pa-4"
      >
        <div
          v-if="props.messages.length === 0"
          class="text-center text-body-2 text-medium-emphasis my-10"
        >
          Chưa có tin nhắn nào trong cuộc hội thoại này.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-4"
        >
          <div
            v-for="msg in props.messages"
            :key="msg.id"
            class="d-flex flex-column"
            :class="msg.sender === 'agent' ? 'align-end' : 'align-start'"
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
                  v-if="props.conversation.avatar"
                  :src="props.conversation.avatar"
                  :alt="props.conversation.name"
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
                  v-if="msg.text"
                  class="omni-customer-bubble pa-3 rounded bg-surface border text-body-2 text-high-emphasis"
                >
                  {{ msg.text }}
                </div>

                <div
                  v-if="msg.stickers?.length"
                  class="d-flex align-center flex-wrap gap-2"
                  :class="{ 'mt-2': Boolean(msg.text) }"
                >
                  <template
                    v-for="(sticker, sIdx) in msg.stickers"
                    :key="sticker.key || sIdx"
                  >
                    <VChip
                      v-if="isStickerFailed(sticker.url)"
                      size="small"
                      variant="tonal"
                      color="secondary"
                      prepend-icon="tabler-mood-smile"
                    >
                      Sticker
                    </VChip>
                    <img
                      v-else
                      :src="sticker.url"
                      alt="Sticker"
                      loading="lazy"
                      referrerpolicy="no-referrer"
                      class="omni-sticker-img"
                      @error="markStickerFailed(sticker.url)"
                    >
                  </template>
                </div>

                <!-- Đính kèm hình ảnh / tệp từ khách hàng -->
                <div
                  v-if="msg.attachments"
                  class="d-flex align-center flex-wrap gap-2"
                  :class="{ 'mt-2': Boolean(msg.text || msg.stickers?.length) }"
                >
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

                  <VAvatar
                    v-for="(imgUrl, imgIdx) in msg.attachments.images || []"
                    :key="imgIdx"
                    rounded
                    size="72"
                    class="border"
                  >
                    <VImg
                      :src="imgUrl"
                      cover
                    />
                  </VAvatar>

                  <VAvatar
                    v-if="msg.attachments.extraImagesCount"
                    rounded
                    size="72"
                    color="secondary"
                    variant="tonal"
                  >
                    <span class="text-body-2 font-weight-medium">
                      +{{ msg.attachments.extraImagesCount }}
                    </span>
                  </VAvatar>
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
                    v-if="msg.text"
                    class="omni-agent-bubble pa-3 rounded bg-primary text-white text-body-2"
                  >
                    {{ msg.text }}
                  </div>

                  <div
                    v-if="msg.stickers?.length"
                    class="d-flex align-center flex-wrap justify-end gap-2"
                    :class="{ 'mt-2': Boolean(msg.text) }"
                  >
                    <template
                      v-for="(sticker, sIdx) in msg.stickers"
                      :key="sticker.key || sIdx"
                    >
                      <VChip
                        v-if="isStickerFailed(sticker.url)"
                        size="small"
                        variant="tonal"
                        color="secondary"
                        prepend-icon="tabler-mood-smile"
                      >
                        Sticker
                      </VChip>
                      <img
                        v-else
                        :src="sticker.url"
                        alt="Sticker"
                        loading="lazy"
                        referrerpolicy="no-referrer"
                        class="omni-sticker-img"
                        @error="markStickerFailed(sticker.url)"
                      >
                    </template>
                  </div>
                </div>

                <VAvatar
                  size="32"
                  color="secondary"
                  variant="tonal"
                  class="mt-1 flex-shrink-0 border"
                >
                  <VImg
                    v-if="props.agentAvatar"
                    :src="props.agentAvatar"
                    :alt="props.agentName"
                    cover
                  />
                  <VIcon
                    v-else
                    :icon="msg.senderType === 'ai_agent' ? 'tabler-robot' : 'tabler-headset'"
                    size="16"
                  />
                </VAvatar>
              </div>

              <div class="d-flex align-center text-caption text-disabled mt-1 me-11 gap-1">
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

              <!-- Đính kèm tin nhắn -->
              <div
                v-if="msg.attachments"
                class="d-flex align-center flex-wrap gap-2 mt-2 me-11"
              >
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

                <VAvatar
                  v-for="(imgUrl, imgIdx) in msg.attachments.images || []"
                  :key="imgIdx"
                  rounded
                  size="72"
                  class="border"
                >
                  <VImg
                    :src="imgUrl"
                    cover
                  />
                </VAvatar>

                <VAvatar
                  v-if="msg.attachments.extraImagesCount"
                  rounded
                  size="72"
                  color="secondary"
                  variant="tonal"
                >
                  <span class="text-body-2 font-weight-medium">
                    +{{ msg.attachments.extraImagesCount }}
                  </span>
                </VAvatar>
              </div>
            </div>
          </div>
        </div>
      </PerfectScrollbar>

      <VDivider />

      <!-- Thanh bản nháp AI (nếu có) -->
      <div
        v-if="props.conversation.pendingAiDraftText || draftImageAttachments.length"
        class="px-4 py-2 bg-var-theme-background border-b flex-shrink-0"
      >
        <div class="d-flex align-center justify-space-between gap-2 mb-1">
          <span class="text-caption font-weight-medium text-primary d-flex align-center gap-1">
            <VIcon
              icon="tabler-sparkles"
              size="14"
            />
            Bản nháp AI đang chờ duyệt
          </span>
          <div class="d-flex align-center gap-1">
            <VBtn
              size="x-small"
              variant="text"
              color="secondary"
              @click="applyQuickReply(props.conversation.pendingAiDraftText)"
            >
              Chỉnh sửa
            </VBtn>
            <VBtn
              size="x-small"
              variant="tonal"
              color="success"
              :loading="props.sending"
              @click="emit('approveAiDraft')"
            >
              Duyệt &amp; Gửi
            </VBtn>
            <IconBtn
              size="x-small"
              color="error"
              aria-label="Hủy nháp AI"
              @click="emit('discardAiDraft')"
            >
              <VIcon
                icon="tabler-x"
                size="14"
              />
            </IconBtn>
          </div>
        </div>
        <div
          v-if="props.conversation.pendingAiDraftText"
          class="text-body-2 text-high-emphasis"
        >
          {{ props.conversation.pendingAiDraftText }}
        </div>
        <div
          v-if="draftImageAttachments.length"
          class="d-flex align-center flex-wrap gap-2 mt-2"
        >
          <VAvatar
            v-for="(att, idx) in draftImageAttachments"
            :key="idx"
            rounded
            size="52"
            class="border"
          >
            <VImg
              :src="att.url"
              cover
            />
          </VAvatar>
        </div>
      </div>

      <!-- Khung soạn tin nhắn ghim đáy -->
      <div class="px-4 py-2 flex-shrink-0">
        <div class="d-flex align-center flex-wrap gap-2 mb-1">
          <VBtn
            variant="text"
            color="primary"
            size="small"
            prepend-icon="tabler-sparkles"
            :loading="props.aiGenerating"
            @click="emit('generateAiDraft')"
          >
            AI soạn gợi ý
          </VBtn>
          <VBtn
            v-if="props.aiSmartReplies[0]"
            variant="text"
            color="secondary"
            size="small"
            prepend-icon="tabler-wand"
            @click="emit('useSmartReply', props.aiSmartReplies[0])"
          >
            Điền câu mẫu
          </VBtn>
        </div>

        <VForm
          class="d-flex align-center gap-2 mb-2"
          @submit.prevent="handleSend"
        >
          <VBtn
            variant="tonal"
            color="secondary"
            icon="tabler-photo-plus"
            aria-label="Chọn ảnh gửi cho khách"
            :disabled="props.sending"
            @click="emit('openComposerMedia')"
          />

          <AppTextField
            :model-value="props.messageInput"
            placeholder="Nhập tin nhắn trả lời khách hàng..."
            class="flex-grow-1"
            :disabled="props.sending"
            @update:model-value="updateMessageInput"
          />

          <VBtn
            type="submit"
            color="primary"
            variant="flat"
            icon="tabler-send"
            :loading="props.sending"
            aria-label="Gửi tin nhắn"
          />
        </VForm>

        <div>
          <div class="d-flex justify-space-between align-center mb-2">
            <span class="text-caption font-weight-medium text-high-emphasis d-flex align-center gap-1">
              <VIcon
                icon="tabler-bolt"
                size="14"
                color="warning"
              />
              Mẫu trả lời nhanh
            </span>
          </div>

          <div class="d-flex align-center flex-wrap gap-2">
            <VChip
              v-for="qr in props.quickReplies"
              :key="qr"
              size="small"
              variant="outlined"
              color="secondary"
              label
              class="cursor-pointer"
              @click="applyQuickReply(qr)"
            >
              {{ qr }}
            </VChip>
          </div>
        </div>
      </div>
    </template>
  </VCol>
</template>

<style scoped>
.omni-subbar {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.omni-chat-canvas {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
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
