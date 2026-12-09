<!--
  =====================================================================
  CHỨC NĂNG FILE: Vùng hiển thị danh sách tin nhắn cuộn độc lập
  (`PerfectScrollbar`) bên trong `OmniChatConversation.vue`.
  =====================================================================

  Render bóng chat khách hàng & nhân viên/AI, sticker kèm fallback khi lỗi ảnh,
  tệp/hình ảnh đính kèm, trạng thái gửi (pending/sent/failed) + nút Gửi lại,
  và tự động cuộn xuống cuối khi đổi hội thoại hoặc có tin mới.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - scrollToBottom(): Cuộn khung tin nhắn xuống đáy và cập nhật PerfectScrollbar.
  - markStickerFailed() / isStickerFailed(): Dự phòng hiển thị chip Sticker khi URL lỗi.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `conversation`, `messages`, `agentAvatar`, `agentName`.
  - OUTPUT: Emit `retryMessage(messageId)`.
  =====================================================================
-->
<script setup>
import { nextTick, ref, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'

const props = defineProps({
  conversation: {
    type: Object,
    required: true,
  },
  messages: {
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

const emit = defineEmits(['retryMessage'])

const chatScrollRef = ref(null)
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

/**
 * CHỨC NĂNG: Cuộn vùng tin nhắn xuống tin mới nhất và cập nhật PerfectScrollbar.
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
</script>

<template>
  <PerfectScrollbar
    ref="chatScrollRef"
    :options="{ wheelPropagation: false, suppressScrollX: true }"
    class="omni-chat-scroll omni-chat-canvas pa-4"
  >
    <div
      v-if="messages.length === 0"
      class="text-center text-body-2 text-medium-emphasis my-10"
    >
      Chưa có tin nhắn nào trong cuộc hội thoại này.
    </div>

    <div
      v-else
      class="d-flex flex-column gap-4"
    >
      <div
        v-for="msg in messages"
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
              v-if="conversation.avatar"
              :src="conversation.avatar"
              :alt="conversation.name"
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
                v-if="agentAvatar"
                :src="agentAvatar"
                :alt="agentName"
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
</template>

<style scoped>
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
