<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang quản lý các kênh kết nối OmniInbox (Facebook
  Messenger trong Phase 1, sẵn sàng mở rộng Zalo OA & Website Widget).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import ChannelConnectDialog from '../components/ChannelConnectDialog.vue'
import { useOmniInboxStore } from '../stores/omniInbox'

const router = useRouter()
const snackbar = useSnackbar()
const store = useOmniInboxStore()

const searchQuery = ref('')
const selectedPlatform = ref('')
const dialogOpen = ref(false)
const editingChannel = ref(null)
const testingId = ref(null)

const deleteDialog = ref(false)
const deletingChannel = ref(null)
const deleting = ref(false)

const filteredChannels = computed(() => {
  const term = searchQuery.value.trim().toLowerCase()

  return store.channels.filter(ch => {
    if (selectedPlatform.value && ch.platform !== selectedPlatform.value)
      return false
    if (!term)
      return true

    return [ch.name, ch.code, ch.external_channel_id]
      .filter(Boolean)
      .some(v => String(v).toLowerCase().includes(term))
  })
})

const kpiCards = computed(() => {
  const total = store.channels.length
  const active = store.channels.filter(c => c.status === 'active').length
  const fbCount = store.channels.filter(c => c.platform === 'facebook_messenger').length
  const convTotal = store.channels.reduce((sum, c) => sum + Number(c.conversations_count || 0), 0)

  return [
    { label: 'Tổng kênh kết nối', value: total, color: 'primary', icon: 'tabler-plug-connected' },
    { label: 'Đang hoạt động', value: active, color: 'success', icon: 'tabler-circle-check' },
    { label: 'Facebook Fanpage', value: fbCount, color: 'info', icon: 'tabler-brand-messenger' },
    { label: 'Hội thoại đã tiếp nhận', value: convTotal, color: 'warning', icon: 'tabler-messages' },
  ]
})

function openCreateDialog() {
  editingChannel.value = null
  dialogOpen.value = true
}

function openEditDialog(channel) {
  editingChannel.value = channel
  dialogOpen.value = true
}

function openDeleteDialog(channel) {
  deletingChannel.value = channel
  deleteDialog.value = true
}

async function copyWebhookUrl(url) {
  try {
    await navigator.clipboard.writeText(url)
    snackbar.success('Đã sao chép Webhook URL vào clipboard.')
  } catch {
    snackbar.warning('Không thể tự sao chép, hãy bôi đen và copy thủ công.')
  }
}

async function handleTestConnection(channel) {
  if (!channel?.id || testingId.value)
    return

  testingId.value = channel.id
  try {
    const res = await store.testChannel(channel.id)
    snackbar.success(res?.test_result?.message || `Kết nối "${channel.name}" thành công.`)
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || `Không thể kiểm tra kết nối kênh "${channel.name}".`)
  } finally {
    testingId.value = null
  }
}

async function confirmDelete() {
  if (!deletingChannel.value || deleting.value)
    return

  deleting.value = true
  try {
    await store.deleteChannel(deletingChannel.value.id)
    snackbar.success(`Đã xóa kênh "${deletingChannel.value.name}".`)
    deleteDialog.value = false
    deletingChannel.value = null
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể xóa kênh.')
  } finally {
    deleting.value = false
  }
}

function statusMeta(status) {
  return {
    active: { label: 'Hoạt động', color: 'success' },
    paused: { label: 'Tạm dừng', color: 'warning' },
    token_expired: { label: 'Hết hạn Token', color: 'error' },
    disconnected: { label: 'Ngắt kết nối', color: 'secondary' },
  }[status] || { label: status, color: 'secondary' }
}

function aiModeLabel(mode) {
  return {
    ai_auto: 'AI Tự động 24/7',
    ai_draft: 'AI Soạn nháp',
    human_takeover: 'Nhân viên trực tiếp',
  }[mode] || mode
}

onMounted(async () => {
  await Promise.allSettled([
    store.fetchOptions(),
    store.fetchChannels(),
  ])
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Kênh kết nối OmniInbox
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý cấu hình Webhook &amp; Token cho Facebook Messenger (Zalo OA &amp; Website Chat sẽ mở ở Phase tiếp theo)
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-messages"
          @click="router.push({ name: 'admin-omni-inbox-conversations' })"
        >
          Mở Hộp thư trực tuyến
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreateDialog"
        >
          Kết nối nền tảng
        </VBtn>
      </div>
    </div>

    <!-- KPI Cards -->
    <VRow class="mb-6">
      <VCol
        v-for="kpi in kpiCards"
        :key="kpi.label"
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-body-2 text-medium-emphasis mb-1">
                {{ kpi.label }}
              </div>
              <div class="text-h4 font-weight-medium">
                {{ kpi.value }}
              </div>
            </div>
            <VAvatar
              :color="kpi.color"
              variant="tonal"
              size="44"
            >
              <VIcon
                :icon="kpi.icon"
                size="24"
              />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Filter Bar -->
    <VCard class="mb-6">
      <VCardText>
        <VRow align="center">
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm theo tên kênh, mã code hoặc Page ID..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>
          <VCol
            cols="12"
            md="3"
          >
            <AppSelect
              v-model="selectedPlatform"
              placeholder="Tất cả nền tảng"
              clearable
              :items="[
                { title: 'Facebook Messenger', value: 'facebook_messenger' },
                { title: 'Zalo OA', value: 'zalo_oa' },
                { title: 'Website Chat', value: 'web_widget' },
              ]"
            />
          </VCol>
          <VCol
            cols="12"
            md="3"
            class="d-flex justify-end"
          >
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-refresh"
              :loading="store.channelsLoading"
              @click="store.fetchChannels()"
            >
              Tải lại
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Channel List -->
    <VCard>
      <VProgressLinear
        v-if="store.channelsLoading"
        indeterminate
        color="primary"
      />

      <VCardText v-if="!store.channelsLoading && !filteredChannels.length">
        <div class="text-center py-10">
          <VAvatar
            color="info"
            variant="tonal"
            size="60"
            class="mb-4"
          >
            <VIcon
              icon="tabler-brand-messenger"
              size="30"
            />
          </VAvatar>
          <div class="text-h6 mb-2">
            Chưa có kênh kết nối nào
          </div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            Hãy kết nối nền tảng đầu tiên để lấy Webhook URL và bắt đầu tiếp nhận tin nhắn thật.
          </div>
          <VBtn
            color="primary"
            prepend-icon="tabler-plus"
            @click="openCreateDialog"
          >
            Kết nối nền tảng
          </VBtn>
        </div>
      </VCardText>

      <VTable v-else>
        <thead>
          <tr>
            <th>Kênh &amp; Nền tảng</th>
            <th>Webhook URL (Gắn vào Meta App)</th>
            <th>Chế độ AI</th>
            <th>Trạng thái</th>
            <th>Hội thoại</th>
            <th class="text-end">
              Thao tác
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="ch in filteredChannels"
            :key="ch.id"
          >
            <td class="py-3">
              <div class="d-flex align-center gap-3">
                <VAvatar
                  :color="ch.platform_color || 'info'"
                  variant="tonal"
                  size="40"
                >
                  <VImg
                    v-if="ch.avatar_url"
                    :src="ch.avatar_url"
                  />
                  <VIcon
                    v-else
                    :icon="ch.platform_icon || 'tabler-brand-messenger'"
                  />
                </VAvatar>
                <div>
                  <div class="font-weight-medium">
                    {{ ch.name }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ ch.platform_label }}
                    <span v-if="ch.external_channel_id"> • ID: {{ ch.external_channel_id }}</span>
                  </div>
                </div>
              </div>
            </td>

            <td>
              <div class="d-flex align-center gap-2">
                <code class="text-caption text-truncate webhook-code">{{ ch.webhook_url }}</code>
                <VBtn
                  icon="tabler-copy"
                  size="x-small"
                  variant="text"
                  color="secondary"
                  @click="copyWebhookUrl(ch.webhook_url)"
                />
              </div>
              <div
                v-if="ch.credentials_masked?.verify_token"
                class="text-caption text-medium-emphasis"
              >
                Verify Token: {{ ch.credentials_masked.verify_token }}
              </div>
            </td>

            <td>
              <VChip
                size="small"
                variant="tonal"
                color="primary"
              >
                {{ aiModeLabel(ch.default_ai_mode) }}
              </VChip>
            </td>

            <td>
              <VChip
                size="small"
                :color="statusMeta(ch.status).color"
                variant="tonal"
              >
                {{ statusMeta(ch.status).label }}
              </VChip>
            </td>

            <td>
              <span class="font-weight-medium">{{ ch.conversations_count ?? 0 }}</span>
            </td>

            <td class="text-end">
              <div class="d-flex justify-end gap-1">
                <VBtn
                  size="small"
                  variant="tonal"
                  color="info"
                  prepend-icon="tabler-plug-connected"
                  :loading="testingId === ch.id"
                  @click="handleTestConnection(ch)"
                >
                  Kiểm tra
                </VBtn>
                <VBtn
                  icon="tabler-edit"
                  size="small"
                  variant="text"
                  @click="openEditDialog(ch)"
                />
                <VBtn
                  icon="tabler-trash"
                  size="small"
                  variant="text"
                  color="error"
                  @click="openDeleteDialog(ch)"
                />
              </div>
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCard>

    <ChannelConnectDialog
      v-model="dialogOpen"
      :channel="editingChannel"
      @saved="store.fetchChannels()"
    />

    <!-- Dialog xác nhận xóa -->
    <VDialog
      v-model="deleteDialog"
      max-width="460"
      scrollable
      :persistent="deleting"
      @after-leave="deletingChannel = null"
    >
      <AppDialogLayout
        v-if="deletingChannel"
        title="Xác nhận xóa kênh kết nối"
        :close-disabled="deleting"
        close-label="Đóng hộp thoại xác nhận xóa"
        @close="deleteDialog = false"
      >
        <VCardText>
          <p class="mb-0">
            Bạn có chắc muốn gỡ kênh <strong>{{ deletingChannel.name }}</strong>? Webhook của kênh này sẽ ngừng tiếp nhận tin nhắn mới.
          </p>
        </VCardText>
        <template #footer>
          <VCardActions class="justify-end">
            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="deleting"
              @click="deleteDialog = false"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="error"
              :loading="deleting"
              @click="confirmDelete"
            >
              Xóa kênh
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </div>
</template>

<style scoped>
.webhook-code {
  max-inline-size: 260px;
}
</style>
