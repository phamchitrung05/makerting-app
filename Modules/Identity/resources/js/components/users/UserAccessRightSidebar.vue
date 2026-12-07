<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột phải (`lg="4"`) gồm 3 Card xếp chồng trên màn hình
  Chỉnh sửa người dùng:
  1. Vai trò & Quyền hạn
  2. Kết nối tài khoản mạng xã hội
  3. Ghi chú nội bộ
  =====================================================================

  Tuân thủ chuẩn Vuexy (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`):
  - Dùng `VCard` mặc định (không `elevation="0"`, không `border`, không `rounded="xl"`).
  - Khoảng cách giữa các card dùng `mb-6` (Mục 3.3).
  - Dùng `AppSelect`, `AppTextarea`, `tabler-*` icons và theme colors.

  CÁC HÀM TRONG FILE:
  - updateTopField(field, value): cập nhật mảng vai trò hoặc ghi chú nội bộ.
  - togglePermission(key, enabled): bật/tắt nhóm quyền tương ứng.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : props `modelValue` (Object), `availableRoles` (Array).
  - OUTPUT: emit `update:modelValue`, emit `toggleSocial`.
  =====================================================================
-->
<script setup>
const props = defineProps({
  modelValue: {
    type: Object,
    required: true,
  },
  availableRoles: {
    type: Array,
    required: true,
  },
})

const emit = defineEmits([
  'update:modelValue',
  'toggleSocial',
])

/**
 * Cập nhật một trường ở cấp gốc của `userState`.
 */
function updateTopField(field, value) {
  emit('update:modelValue', {
    ...props.modelValue,
    [field]: value,
  })
}

/**
 * Bật/tắt trạng thái được cấp của một nhóm quyền.
 */
function togglePermission(key, enabled) {
  const updatedGroups = props.modelValue.permissionGroups.map(group => (
    group.key === key
      ? { ...group, enabled: Boolean(enabled) }
      : group
  ))

  updateTopField('permissionGroups', updatedGroups)
}
</script>

<template>
  <div>
    <!-- Card 1: Vai trò & Quyền hạn -->
    <VCard class="mb-6">
      <VCardItem>
        <VCardTitle class="text-subtitle-1 font-weight-medium">
          Vai trò &amp; Quyền hạn
        </VCardTitle>
        <VCardSubtitle class="text-body-2">
          Phân vai trò và nhóm quyền thao tác trên hệ thống
        </VCardSubtitle>
      </VCardItem>

      <VCardText>
        <AppSelect
          :model-value="modelValue.selectedRoles"
          label="Vai trò"
          :items="availableRoles"
          placeholder="Chọn vai trò"
          multiple
          chips
          closable-chips
          @update:model-value="updateTopField('selectedRoles', $event)"
        />

        <VDivider class="my-5" />

        <div class="text-body-2 font-weight-medium text-high-emphasis mb-3">
          Nhóm quyền
        </div>

        <div class="d-flex flex-column gap-3">
          <div
            v-for="perm in modelValue.permissionGroups"
            :key="perm.key"
            class="pa-3 rounded border d-flex align-start justify-space-between gap-3 cursor-pointer"
            @click="togglePermission(perm.key, !perm.enabled)"
          >
            <div>
              <div class="text-body-2 font-weight-medium text-high-emphasis">
                {{ perm.title }}
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                {{ perm.description }}
              </div>
            </div>

            <VCheckbox
              :model-value="perm.enabled"
              color="primary"
              density="compact"
              hide-details
              @click.stop
              @update:model-value="togglePermission(perm.key, $event)"
            />
          </div>
        </div>
      </VCardText>
    </VCard>

    <!-- Card 2: Kết nối tài khoản -->
    <VCard class="mb-6">
      <VCardItem>
        <VCardTitle class="text-subtitle-1 font-weight-medium">
          Kết nối tài khoản
        </VCardTitle>

        <template #append>
          <VBtn
            variant="tonal"
            color="primary"
            size="small"
            prepend-icon="tabler-link"
            @click="emit('toggleSocial', null)"
          >
            Kết nối
          </VBtn>
        </template>
      </VCardItem>

      <VCardText class="d-flex flex-column gap-3">
        <div
          v-for="social in modelValue.connectedSocials"
          :key="social.key"
          class="pa-3 rounded border d-flex align-center justify-space-between gap-2"
        >
          <div class="d-flex align-center gap-3 overflow-hidden">
            <VAvatar
              :color="social.color"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                :icon="social.icon"
                size="20"
              />
            </VAvatar>

            <div class="overflow-hidden">
              <div class="text-body-2 font-weight-medium text-high-emphasis">
                {{ social.name }}
              </div>
              <div class="text-caption text-medium-emphasis text-truncate">
                {{ social.handle }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center gap-2 flex-shrink-0">
            <VChip
              :color="social.connected ? 'success' : 'secondary'"
              variant="tonal"
              size="x-small"
              label
            >
              {{ social.connected ? 'Đã kết nối' : 'Chưa kết nối' }}
            </VChip>

            <VBtn
              variant="tonal"
              :color="social.connected ? 'secondary' : 'primary'"
              size="x-small"
              @click="emit('toggleSocial', social.key)"
            >
              {{ social.connected ? 'Ngắt' : 'Kết nối' }}
            </VBtn>
          </div>
        </div>
      </VCardText>
    </VCard>

    <!-- Card 3: Ghi chú nội bộ -->
    <VCard>
      <VCardItem>
        <VCardTitle class="text-subtitle-1 font-weight-medium">
          Ghi chú nội bộ
        </VCardTitle>
      </VCardItem>

      <VCardText>
        <AppTextarea
          :model-value="modelValue.internalNote"
          label="Ghi chú nội bộ"
          placeholder="Nhập ghi chú dành cho quản trị viên..."
          rows="4"
          maxlength="500"
          counter
          @update:model-value="updateTopField('internalNote', $event)"
        />
      </VCardText>
    </VCard>
  </div>
</template>
