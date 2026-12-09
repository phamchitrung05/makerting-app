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
  - OUTPUT: Emit `updateStatus`, `updateAiMode`.
  =====================================================================
-->
<script setup>
defineProps({
  conversation: {
    type: Object,
    required: true,
  },
})

const emit = defineEmits(['updateStatus', 'updateAiMode'])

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
            icon="tabler-user"
            size="20"
          />
        </VAvatar>

        <div>
          <div class="text-h6 font-weight-medium text-high-emphasis">
            {{ conversation.name }}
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

      <div class="d-flex align-center gap-1">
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
</style>
