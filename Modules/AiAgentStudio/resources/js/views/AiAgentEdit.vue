<!--
  =====================================================================
  CHỨC NĂNG FILE: View chi tiết & chỉnh sửa AI Agent theo ID (AiAgentStudio).
  =====================================================================

  Cung cấp khung giao diện chuẩn Vuexy cho route chỉnh sửa Agent theo tham số
  `route.params.id`, sẵn sàng nạp dữ liệu từ API `/api/v1/admin/ai-agent-studio/agents/{id}`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - agentId(): Đọc tham số `id` hiện tại từ Vue Router.
  - goBackToList(): Điều hướng về trang danh sách `admin-ai-agent-studio-agents-list`.
  - handlePendingUpdate(): Thông báo snackbar ở trạng thái khung khởi tạo.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id`.
  - OUTPUT: Render giao diện chỉnh sửa AI Agent chuẩn Vuexy.
  =====================================================================
-->
<script setup>
import { useSnackbar } from '@/composables/useSnackbar'

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()

/*
 * CHỨC NĂNG: Lấy ID Agent từ tham số route hiện tại.
 * INPUT: route.params.id.
 * OUTPUT: string ID của Agent.
 */
const agentId = computed(() => String(route.params.id ?? ''))

/*
 * CHỨC NĂNG: Điều hướng quay lại trang danh sách Agent.
 * INPUT: không có tham số.
 * OUTPUT: Promise điều hướng router.
 */
function goBackToList() {
  router.push({ name: 'admin-ai-agent-studio-agents-list' })
}

/*
 * CHỨC NĂNG: Thông báo snackbar cho thao tác cập nhật ở trạng thái khung khởi tạo.
 * INPUT: không có tham số.
 * OUTPUT: void.
 */
function handlePendingUpdate() {
  snackbar.info(`Cập nhật AI Agent #${agentId.value} sẽ được nối API ở bước phát triển tiếp theo.`)
}
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-4">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Chỉnh sửa Agent #{{ agentId }}
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Cập nhật cấu hình, lịch sử chạy và thử nghiệm trực tiếp AI Agent
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          @click="goBackToList"
        >
          Quay lại danh sách
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-device-floppy"
          @click="handlePendingUpdate"
        >
          Cập nhật Agent
        </VBtn>
      </div>
    </div>

    <VCard>
      <VCardText class="text-center py-12">
        <VAvatar
          color="primary"
          variant="tonal"
          size="64"
          rounded
          class="mb-4"
        >
          <VIcon
            icon="tabler-robot"
            size="32"
          />
        </VAvatar>

        <div class="text-subtitle-1 font-weight-medium mb-2">
          Chi tiết AI Agent #{{ agentId }}
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Route `/admin/ai-agent-studio/agents/edit/{{ agentId }}` đã sẵn sàng kết nối API quản lý và chạy thử Agent.
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
