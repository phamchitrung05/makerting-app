<!--
  =====================================================================
  CHỨC NĂNG FILE: View khởi tạo trang danh sách Agent (AiAgentStudio).
  =====================================================================

  Cung cấp giao diện chuẩn Vuexy cho mục menu `Agent` dưới nhóm header
  `AI AGENT`, đã nối điều hướng tới trang tạo mới `admin-ai-agent-studio-agents-create`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - goToCreate(): Điều hướng sang trang tạo AI Agent mới.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Không nhận prop.
  - OUTPUT: Render giao diện khởi đầu chuẩn Vuexy và điều hướng sang trang tạo mới.
  =====================================================================
-->
<script setup>
const router = useRouter()

/*
 * CHỨC NĂNG: Điều hướng sang trang tạo AI Agent mới.
 * INPUT: không có tham số.
 * OUTPUT: Promise điều hướng qua Vue Router.
 */
function goToCreate() {
  router.push({ name: 'admin-ai-agent-studio-agents-create' })
}
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-4">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Agent
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý, cấu hình và điều phối hệ thống AI Agent trong AiAgentStudio
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate"
        >
          Tạo Agent
        </VBtn>
      </div>
    </div>

    <!-- Khung nội dung khởi tạo -->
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
          Khu vực quản lý AI Agent
        </div>
        <div class="text-body-2 text-medium-emphasis mb-6">
          Bộ trang danh sách, tạo mới và chỉnh sửa cho AiAgentStudio đã sẵn sàng.
        </div>

        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate"
        >
          Tạo Agent
        </VBtn>
      </VCardText>
    </VCard>
  </div>
</template>
