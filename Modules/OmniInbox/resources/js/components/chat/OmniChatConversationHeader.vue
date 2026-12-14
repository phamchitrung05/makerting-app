<!--
  =====================================================================
  CHỨC NĂNG FILE: Header hội thoại và thanh phụ điều phối AI/SLA
  trong cột giữa `OmniChatConversation.vue`.
  =====================================================================

  Hiển thị thông tin người nhắn, kênh kết nối, menu đổi trạng thái xử lý,
  nút đánh dấu hoàn tất, menu chọn chế độ điều phối AI, chip SLA và độ ưu tiên.

  CÁC HÀM/COMPUTED TRONG FILE:
  - currentStatusMeta(status) / currentAiModeLabel(mode).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `conversation` (Object).
  - OUTPUT: Emit `updateStatus`, `updateAiMode`, `switchChannel`.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps({
  conversation: {
    type: Object,
    required: true,
  },
})

const emit = defineEmits(['updateStatus', 'updateAiMode', 'switchChannel', 'openRoomSettings'])

const nowMs = ref(Date.now())
let countdownTimer = null

onMounted(() => {
  countdownTimer = window.setInterval(() => {
    nowMs.value = Date.now()
  }, 1000)
})

onBeforeUnmount(() => {
  if (countdownTimer)
    clearInterval(countdownTimer)
})

function formatAiCountdown(totalSeconds) {
  const sec = Math.max(0, Math.floor(totalSeconds))
  const hours = Math.floor(sec / 3600)
  const mins = Math.floor((sec % 3600) / 60)
  const secs = sec % 60
  const pad = n => String(n).padStart(2, '0')

  return hours > 0
    ? `${hours}:${pad(mins)}:${pad(secs)}`
    : `${pad(mins)}:${pad(secs)}`
}

const aiCountdownSeconds = computed(() => {
  const iso = props.conversation?.aiPausedUntil
  if (!iso)
    return 0

  const targetMs = Date.parse(iso)
  if (!Number.isFinite(targetMs))
    return 0

  return Math.max(0, Math.ceil((targetMs - nowMs.value) / 1000))
})

const aiRuntimeChip = computed(() => {
  const aiMode = props.conversation?.aiMode || 'ai_draft'

  if (aiMode === 'human_takeover') {
    return {
      label: 'AI đang tắt',
      color: 'secondary',
      icon: 'tabler-user-check',
      tooltip: 'Nhân viên đang trực tiếp tiếp quản — AI không tự trả lời.',
    }
  }

  if (aiCountdownSeconds.value > 0) {
    const formatted = formatAiCountdown(aiCountdownSeconds.value)

    return {
      label: `AI chờ · ${formatted}`,
      color: 'warning',
      icon: 'tabler-hourglass',
      tooltip: `AI đang tạm dừng nhường nhân viên / chủ shop. Tự bật lại sau ${formatted}.`,
    }
  }

  if (aiMode === 'ai_auto') {
    return {
      label: 'AI đang chạy',
      color: 'success',
      icon: 'tabler-robot',
      tooltip: 'AI đang hoạt động và tự động phản hồi khách.',
    }
  }

  return {
    label: 'AI soạn nháp',
    color: 'info',
    icon: 'tabler-wand',
    tooltip: 'AI đang bật chế độ soạn nháp chờ nhân viên duyệt.',
  }
})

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

function currentStatusMeta(status) {
  return statusOptions.find(item => item.value === status) || statusOptions[0]
}

function currentAiModeLabel(mode) {
  return aiModeOptions.find(item => item.value === mode)?.label || 'AI Soạn nháp'
}

/**
 * CHỨC NĂNG: Chuyển khung chat giữa sang hội thoại của nền tảng/kênh khác thuộc cùng khách hàng.
 * INPUT: channelThread (Object), currentId (number). OUTPUT: void.
 */
function onSwitchChannel(channelThread, currentId) {
  if (!channelThread?.conversationId || channelThread.conversationId === currentId)
    return

  emit('switchChannel', channelThread.conversationId)
}
</script>

<template>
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
            v-if="conversation.avatar"
            :src="conversation.avatar"
            :alt="conversation.name"
            cover
          />
          <VIcon
            v-else
            :icon="conversation.isGroup ? 'tabler-users-group' : 'tabler-user'"
            size="20"
          />
        </VAvatar>

        <div>
          <div class="d-flex align-center gap-2">
            <span class="text-h6 font-weight-medium text-high-emphasis">
              {{ conversation.name }}
            </span>
            <VChip
              v-if="conversation.isExecutiveRoom"
              size="x-small"
              color="warning"
              variant="flat"
              label
              prepend-icon="tabler-shield-lock"
              class="cursor-pointer"
              @click="emit('openRoomSettings')"
            >
              Center Agent
              <VTooltip
                activator="parent"
                location="bottom"
              >
                Bấm để cấu hình Phòng Điều hành
              </VTooltip>
            </VChip>
            <VChip
              v-else-if="conversation.isTraining"
              size="x-small"
              color="primary"
              variant="flat"
              label
              prepend-icon="tabler-school"
              class="cursor-pointer"
              @click="emit('openRoomSettings')"
            >
              Phòng Train AI
              <VTooltip
                activator="parent"
                location="bottom"
              >
                Bấm để mở Cài đặt &amp; Bảng lệnh Phòng Train
              </VTooltip>
            </VChip>
            <VChip
              v-else-if="conversation.isGroup"
              size="x-small"
              color="info"
              variant="tonal"
              label
              prepend-icon="tabler-users-group"
            >
              Nhóm 3 bên
            </VChip>
          </div>
          <div class="d-flex align-center gap-2 text-caption text-medium-emphasis">
            <VAvatar
              size="20"
              rounded
              :style="{ background: conversation.brandBg }"
            >
              <span
                v-if="conversation.platformText"
                class="text-caption font-weight-bold text-white"
              >
                {{ conversation.platformText }}
              </span>
              <VIcon
                v-else
                :icon="conversation.platformIcon || 'tabler-message-circle'"
                color="white"
                size="13"
              />
            </VAvatar>
            <span>{{ conversation.channelLabel }}</span>
          </div>
        </div>
      </div>

      <div class="d-flex align-center flex-wrap gap-2">
        <VChip
          size="small"
          :color="aiRuntimeChip.color"
          variant="tonal"
          label
          :prepend-icon="aiRuntimeChip.icon"
        >
          {{ aiRuntimeChip.label }}
          <VTooltip
            activator="parent"
            location="bottom"
          >
            {{ aiRuntimeChip.tooltip }}
          </VTooltip>
        </VChip>

        <VMenu>
          <template #activator="{ props: menuProps }">
            <VChip
              v-bind="menuProps"
              size="small"
              :color="currentStatusMeta(conversation.status).color"
              variant="tonal"
              label
              append-icon="tabler-chevron-down"
              class="cursor-pointer"
            >
              {{ currentStatusMeta(conversation.status).label }}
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
          :color="conversation.isExecutiveRoom ? 'warning' : (conversation.isTraining ? 'primary' : 'default')"
          aria-label="Cài đặt phòng AI"
          @click="emit('openRoomSettings')"
        >
          <VIcon
            icon="tabler-adjustments-horizontal"
            size="18"
          />
          <VTooltip
            activator="parent"
            location="bottom"
          >
            Cài đặt phòng (Train AI &amp; Điều hành)
          </VTooltip>
        </IconBtn>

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

    <!-- Thanh chuyển nền tảng khi khách hàng có từ 2 kênh đã gộp theo SĐT -->
    <div
      v-if="conversation.mergedChannels && conversation.mergedChannels.length > 1"
      class="px-4 py-2 border-b d-flex align-center flex-wrap gap-2 omni-channel-switcher"
    >
      <span class="text-caption text-medium-emphasis flex-shrink-0">
        Nền tảng đã gộp:
      </span>

      <VChip
        v-for="ch in conversation.mergedChannels"
        :key="ch.conversationId"
        size="small"
        label
        :color="ch.conversationId === conversation.id ? ch.platformColor : 'secondary'"
        :variant="ch.conversationId === conversation.id ? 'flat' : 'tonal'"
        class="cursor-pointer"
        @click="onSwitchChannel(ch, conversation.id)"
      >
        <span
          v-if="ch.platformText"
          class="omni-switcher-z-badge me-1"
          :style="{ backgroundColor: ch.brandBg }"
        >
          {{ ch.platformText }}
        </span>
        <VIcon
          v-else
          :icon="ch.platformIcon"
          size="14"
          class="me-1"
        />
        <span class="omni-switcher-label text-truncate">
          {{ ch.platformName }} · {{ ch.channelName }}
        </span>
        <span
          v-if="ch.unread > 0 && ch.conversationId !== conversation.id"
          class="omni-switcher-unread ms-1"
        >
          {{ ch.unread }}
        </span>
        <VTooltip
          activator="parent"
          location="top"
        >
          Chuyển sang {{ ch.platformName }} ({{ ch.channelName }})
        </VTooltip>
      </VChip>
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
              {{ currentAiModeLabel(conversation.aiMode) }}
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
        :color="conversation.slaColor || 'warning'"
        variant="tonal"
        label
        prepend-icon="tabler-clock"
      >
        {{ conversation.slaText }}
      </VChip>

      <div class="d-flex align-center gap-1">
        <VIcon
          icon="tabler-flame"
          :color="conversation.priorityColor || 'info'"
          size="16"
        />
        <span class="text-caption text-medium-emphasis">Ưu tiên:</span>
        <VChip
          size="x-small"
          :color="conversation.priorityColor || 'info'"
          variant="tonal"
          label
        >
          {{ conversation.priorityLabel || 'Bình thường' }}
        </VChip>
      </div>
    </div>
  </div>
</template>

<style scoped>
.omni-subbar {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.omni-channel-switcher {
  background-color: rgba(var(--v-theme-primary), 0.03);
}

.omni-switcher-label {
  max-inline-size: 165px;
}

.omni-switcher-z-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 3px;
  color: #fff;
  font-size: 10px;
  font-weight: 700;
  block-size: 14px;
  inline-size: 14px;
  line-height: 1;
}

.omni-switcher-unread {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding-inline: 5px;
  border-radius: 999px;
  background-color: rgb(var(--v-theme-error));
  color: #fff;
  font-size: 10px;
  font-weight: 700;
  block-size: 16px;
  min-inline-size: 16px;
}
</style>
