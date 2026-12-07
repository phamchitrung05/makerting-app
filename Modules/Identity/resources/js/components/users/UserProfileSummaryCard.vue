<!--
  =====================================================================
  CHỨC NĂNG FILE: Card tóm tắt hồ sơ người dùng (cột trái `lg="3"`) trên
  màn hình Chỉnh sửa người dùng.
  =====================================================================

  Tuân thủ chuẩn Vuexy & Dark Mode (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`):
  - Dùng theme gradient `rgba(var(--v-theme-primary), ...)` cho ảnh bìa.
  - Viền avatar sử dụng `rgb(var(--v-theme-surface))` thay vì mã màu cứng.
  - Dùng icon `tabler-*`, typography `text-h5` / `text-subtitle-1` / `text-body-2` / `text-caption`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : props `userState` (Object), `activityStats` (Array).
  - OUTPUT: emit `copyId` (sao chép ID), `changeAvatar` (đổi ảnh đại diện).
  =====================================================================
-->
<script setup>
defineProps({
  userState: {
    type: Object,
    required: true,
  },
  activityStats: {
    type: Array,
    required: true,
  },
})

const emit = defineEmits([
  'copyId',
  'changeAvatar',
])
</script>

<template>
  <VCard class="overflow-hidden">
    <div class="user-profile-cover" />

    <VCardText class="pt-0">
      <div class="d-flex flex-column align-center text-center user-profile-avatar-wrap">
        <div class="position-relative d-inline-block">
          <VAvatar
            size="96"
            color="primary"
            variant="tonal"
            class="user-profile-avatar-ring"
          >
            <VImg
              v-if="userState.avatar"
              :src="userState.avatar"
              :alt="userState.general.fullName"
              cover
            />
            <VIcon
              v-else
              icon="tabler-user"
              size="40"
            />
          </VAvatar>

          <VBtn
            icon
            variant="flat"
            color="primary"
            size="x-small"
            class="user-profile-avatar-btn"
            aria-label="Đổi ảnh đại diện"
            @click="emit('changeAvatar')"
          >
            <VIcon
              icon="tabler-camera"
              size="14"
            />
            <VTooltip
              activator="parent"
              location="top"
            >
              Đổi ảnh đại diện
            </VTooltip>
          </VBtn>
        </div>

        <div class="d-flex align-center justify-center gap-1 mt-4">
          <h5 class="text-h5 font-weight-medium text-high-emphasis">
            {{ userState.general.fullName || 'Chưa cập nhật tên' }}
          </h5>
          <VIcon
            v-if="userState.isVerified"
            icon="tabler-discount-check-filled"
            color="primary"
            size="18"
          />
        </div>

        <p class="text-body-2 text-medium-emphasis mt-1 mb-3">
          @{{ userState.general.nickname || 'user' }}
        </p>

        <VChip
          :color="userState.general.isActive ? 'success' : 'secondary'"
          variant="tonal"
          size="small"
          label
        >
          {{ userState.general.isActive ? 'Đang hoạt động' : 'Tạm khóa' }}
        </VChip>
      </div>

      <VDivider class="my-5" />

      <div class="d-flex flex-column gap-3">
        <div class="d-flex align-center justify-space-between gap-2">
          <span class="text-body-2 text-medium-emphasis">ID tài khoản</span>
          <div class="d-flex align-center gap-1">
            <span class="text-body-2 font-weight-medium text-high-emphasis">
              {{ userState.accountId }}
            </span>
            <VBtn
              icon
              variant="text"
              color="secondary"
              size="x-small"
              aria-label="Sao chép ID tài khoản"
              @click="emit('copyId')"
            >
              <VIcon
                icon="tabler-copy"
                size="16"
              />
            </VBtn>
          </div>
        </div>

        <div class="d-flex align-center justify-space-between gap-2">
          <span class="text-body-2 text-medium-emphasis">Ngày tạo</span>
          <span class="text-body-2 text-high-emphasis">{{ userState.createdAt }}</span>
        </div>

        <div class="d-flex align-center justify-space-between gap-2">
          <span class="text-body-2 text-medium-emphasis">Cập nhật gần nhất</span>
          <span class="text-body-2 text-high-emphasis">{{ userState.updatedAt }}</span>
        </div>
      </div>

      <VDivider class="my-5" />

      <h6 class="text-subtitle-1 font-weight-medium text-high-emphasis mb-3">
        Thống kê hoạt động
      </h6>

      <VRow dense>
        <VCol
          v-for="stat in activityStats"
          :key="stat.key"
          cols="6"
        >
          <div class="pa-3 rounded border d-flex align-center gap-3">
            <VAvatar
              :color="stat.color"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                :icon="stat.icon"
                size="20"
              />
            </VAvatar>

            <div class="overflow-hidden">
              <div class="text-body-1 font-weight-medium text-high-emphasis">
                {{ stat.value }}
              </div>
              <div class="text-caption text-medium-emphasis text-truncate">
                {{ stat.label }}
              </div>
            </div>
          </div>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.user-profile-cover {
  height: 112px;
  background: linear-gradient(135deg, rgba(var(--v-theme-primary), 0.16) 0%, rgba(var(--v-theme-primary), 0.34) 100%);
}

.user-profile-avatar-wrap {
  margin-block-start: -48px;
}

.user-profile-avatar-ring {
  border: 4px solid rgb(var(--v-theme-surface));
}

.user-profile-avatar-btn {
  position: absolute;
  border: 2px solid rgb(var(--v-theme-surface));
  inset-block-end: 0;
  inset-inline-end: 0;
}
</style>
