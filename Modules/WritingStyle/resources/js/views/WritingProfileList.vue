<!--
  =====================================================================
  CHỨC NĂNG FILE: View khởi tạo trang danh sách Writing Profile (module mới).
  =====================================================================

  Cung cấp bề mặt giao diện chuẩn Vuexy cho mục menu `Writing Profile` sau khi
  reset module `WritingStyle` về trạng thái mới:
  - Page Header chuẩn kèm tiêu đề, mô tả và 2 nút CTA điều hướng sang trang
    tạo Writing Profile (`admin-writing-style-writing-profiles-create`).
  - Thẻ trạng thái rỗng sạch sẽ kèm nút khởi tạo nhanh.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - goToCreate(): Điều hướng tới trang tạo mới kèm chế độ Agent (`standard` | `deep`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Không nhận prop.
  - OUTPUT: Render giao diện khởi đầu chuẩn Vuexy và điều hướng sang trang tạo mới.
  =====================================================================
-->
<script setup>
const router = useRouter()

/*
 * CHỨC NĂNG: Điều hướng sang trang tạo mới Writing Profile kèm chế độ Agent ban đầu.
 * INPUT: mode ('standard' | 'deep').
 * OUTPUT: Promise điều hướng qua Vue Router.
 */
function goToCreate(mode = 'standard') {
  router.push({
    name: 'admin-writing-style-writing-profiles-create',
    query: { mode },
  })
}
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Writing Profile
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý hồ sơ DNA văn phong và Agent phân tích giọng viết từ bài mẫu
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-sparkles"
          @click="goToCreate('deep')"
        >
          Phân tích với Agent
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate('standard')"
        >
          Tạo Writing Profile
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
            icon="tabler-dna"
            size="32"
          />
        </VAvatar>

        <div class="text-subtitle-1 font-weight-medium mb-2">
          Chưa có hồ sơ Writing Profile nào
        </div>
        <div class="text-body-2 text-medium-emphasis mb-6">
          Bắt đầu tạo Writing Profile đầu tiên và nạp 1–5 bài mẫu để Agent phân tích giọng văn.
        </div>

        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate('standard')"
        >
          Tạo Writing Profile
        </VBtn>
      </VCardText>
    </VCard>
  </div>
</template>
