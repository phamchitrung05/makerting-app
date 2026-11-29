<!--
  =====================================================================
  CHỨC NĂNG FILE: View khởi tạo trang Tạo AI Agent mới (AiAgentStudio).
  =====================================================================

  Cung cấp khung giao diện chuẩn Vuexy cho route tạo Agent mới, sẵn sàng
  mở rộng biểu mẫu cấu hình model, system prompt, tools và schema đầu ra.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - goBackToList(): Điều hướng về trang danh sách `admin-ai-agent-studio-agents-list`.
  - handlePendingSave(): Hiển thị snackbar thông báo ở trạng thái khung khởi tạo.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Không nhận prop.
  - OUTPUT: Render giao diện tạo AI Agent chuẩn Vuexy và điều hướng router.
  =====================================================================
-->
<script setup>
import { useSnackbar } from '@/composables/useSnackbar'

const router = useRouter()
const snackbar = useSnackbar()

/*
 * CHỨC NĂNG: Điều hướng quay lại trang danh sách Agent.
 * INPUT: không có tham số.
 * OUTPUT: Promise điều hướng router.
 */
function goBackToList() {
  router.push({ name: 'admin-ai-agent-studio-agents-list' })
}

/*
 * CHỨC NĂNG: Thông báo snackbar cho thao tác lưu ở trạng thái khung khởi tạo.
 * INPUT: không có tham số.
 * OUTPUT: void.
 */
function handlePendingSave() {
  snackbar.info('Biểu mẫu tạo AI Agent sẽ được kết nối API ở bước phát triển tiếp theo.')
}
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-4">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Tạo Agent mới
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Thiết lập tên, vai trò, system prompt, công cụ và đầu ra có cấu trúc cho AI Agent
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
          @click="handlePendingSave"
        >
          Lưu Agent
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
          Trang tạo AI Agent đã sẵn sàng
        </div>
        <div class="text-body-2 text-medium-emphasis">
          Route `/admin/ai-agent-studio/agents/create` đã hoạt động và sẵn sàng bổ sung giao diện cấu hình chi tiết.
        </div>
      </VCardText>
    </VCard>
  </div>
</template>
