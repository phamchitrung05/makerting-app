<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ trạng thái Tài khoản Pinterest đang liên kết &
  các nút Ủy quyền OAuth 2.0 / Đồng bộ qua Token / Ngắt kết nối.
  =====================================================================
  PROPS : statusData, authMode, connecting, disconnecting, syncingBoards.
  EMITS : connectOauth, connectToken, refreshBoards, disconnect.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  statusData: { type: Object, default: null },
  authMode: { type: String, default: 'oauth2' },
  connecting: { type: Boolean, default: false },
  disconnecting: { type: Boolean, default: false },
  syncingBoards: { type: Boolean, default: false },
})

const emit = defineEmits([
  'connectOauth',
  'connectToken',
  'refreshBoards',
  'disconnect',
])

const isConnected = computed(() => Boolean(props.statusData?.connected && props.statusData?.connection))
const connection = computed(() => props.statusData?.connection || null)
const boardsCount = computed(() => Number(props.statusData?.boards_count || 0))
</script>

<template>
  <VCard variant="outlined">
    <VCardText class="d-flex flex-wrap align-center justify-space-between gap-4">
      <div class="d-flex align-center gap-3">
        <VAvatar
          :color="isConnected ? 'error' : 'secondary'"
          variant="tonal"
          size="44"
          rounded
        >
          <VImg
            v-if="connection?.avatar_url"
            :src="connection.avatar_url"
            :alt="connection.account_name || connection.username || 'Pinterest'"
          />
          <VIcon
            v-else
            icon="tabler-brand-pinterest"
            size="24"
          />
        </VAvatar>

        <div>
          <div class="d-flex align-center flex-wrap gap-2">
            <span class="text-subtitle-1 font-weight-medium">
              {{ isConnected ? (connection.account_name || connection.username || 'Tài khoản Pinterest') : 'Chưa liên kết tài khoản Pinterest' }}
            </span>
            <VChip
              size="x-small"
              :color="isConnected ? 'success' : 'warning'"
              variant="tonal"
            >
              {{ isConnected ? 'Đã kết nối' : 'Chưa ủy quyền' }}
            </VChip>
          </div>

          <div
            v-if="isConnected"
            class="text-caption text-medium-emphasis mt-1"
          >
            <span v-if="connection.username">@{{ connection.username }} · </span>
            <span>Đã đồng bộ <b>{{ boardsCount }}</b> Board cá nhân</span>
          </div>
          <div
            v-else
            class="text-caption text-medium-emphasis mt-1"
          >
            Lưu thông tin xác thực bên dưới, sau đó bấm nút kết nối để nạp toàn bộ Board &amp; Secret Board của bạn.
          </div>
        </div>
      </div>

      <div class="d-flex flex-wrap align-center gap-2">
        <VBtn
          v-if="authMode === 'oauth2'"
          type="button"
          color="error"
          variant="flat"
          size="small"
          prepend-icon="tabler-brand-pinterest"
          :loading="connecting"
          @click="emit('connectOauth')"
        >
          {{ isConnected ? 'Kết nối lại OAuth 2.0' : 'Kết nối OAuth 2.0 với Pinterest' }}
        </VBtn>

        <VBtn
          v-else
          type="button"
          color="error"
          variant="flat"
          size="small"
          prepend-icon="tabler-link"
          :loading="connecting"
          @click="emit('connectToken')"
        >
          Liên kết &amp; tải Board bằng Token
        </VBtn>

        <VBtn
          v-if="isConnected"
          type="button"
          color="primary"
          variant="tonal"
          size="small"
          prepend-icon="tabler-refresh"
          :loading="syncingBoards"
          @click="emit('refreshBoards')"
        >
          Làm mới Board
        </VBtn>

        <VBtn
          v-if="isConnected"
          type="button"
          color="secondary"
          variant="tonal"
          size="small"
          prepend-icon="tabler-plug-connected-x"
          :loading="disconnecting"
          @click="emit('disconnect')"
        >
          Ngắt kết nối
        </VBtn>
      </div>
    </VCardText>
  </VCard>
</template>
