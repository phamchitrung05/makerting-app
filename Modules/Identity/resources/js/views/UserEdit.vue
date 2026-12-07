<!--
  =====================================================================
  CHỨC NĂNG FILE: View điều phối trang Chỉnh sửa người dùng theo chuẩn
  kiến trúc `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`.
  =====================================================================

  Tuân thủ phân tầng chuẩn của project:
  - Page Surface (`pages/users/edit/[id].vue`) chỉ khai báo `definePage`
    và nhúng View này.
  - Nạp dữ liệu động từ Identity API (`identityApi.user`, `identityApi.userOptions`)
    kết hợp fallback dữ liệu tĩnh từ `../data/userEditStaticData.js`: trường
    nào API có dữ liệu thì đổ vào giao diện, trường chưa có thì giữ dữ liệu tĩnh.
  - Ghép nối 3 component con trong `../components/users/`:
    1. `UserProfileSummaryCard`: tóm tắt hồ sơ & thống kê hoạt động.
    2. `UserDetailTabsCard`: 5 tab thông tin chi tiết & bảo mật.
    3. `UserAccessRightSidebar`: vai trò, kết nối mạng xã hội & ghi chú.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - userId: đọc tham số `id` từ route hiện tại.
  - loadUserDetail(): gọi API chi tiết người dùng và danh sách vai trò.
  - resetFormState(): đặt lại state theo bản API mới nhất (hoặc mẫu tĩnh).
  - handleSave(): validate form và cập nhật thông tin người dùng qua API.
  - handleCopyId(): sao chép ID tài khoản vào clipboard.
  - handleChangeAvatar(): thông báo thao tác chọn ảnh đại diện.
  - handleToggleSocial(key): bật/tắt trạng thái kết nối mạng xã hội mẫu.
  - goBackToList(): điều hướng về trang danh sách `admin-identity-users-list`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : Route param `id` từ `useRoute()`, API Identity và hằng số tĩnh.
  - OUTPUT: Giao diện trang Chỉnh sửa người dùng 3 cột chuẩn Vuexy.
  =====================================================================
-->
<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import UserAccessRightSidebar from '../components/users/UserAccessRightSidebar.vue'
import UserDetailTabsCard from '../components/users/UserDetailTabsCard.vue'
import UserProfileSummaryCard from '../components/users/UserProfileSummaryCard.vue'
import {
  USER_ACTIVITY_STATS,
  USER_AVAILABLE_ROLES,
  USER_CENTER_TABS,
  mergeUserWithStaticDefaults,
} from '../data/userEditStaticData'
import { identityApi } from '../services/identityApi'

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()

const formRef = ref(null)
const loading = ref(false)
const saving = ref(false)
const apiErrors = ref({})
const loadedApiUser = ref(null)
const hasApiRoles = ref(false)
const availableRoles = ref([...USER_AVAILABLE_ROLES])
const formState = ref(mergeUserWithStaticDefaults(null))

const userId = computed(() => String(route.params.id ?? ''))

/**
 * Tải thông tin chi tiết người dùng và danh sách vai trò từ API Identity;
 * những trường API chưa trả về sẽ tự động giữ nguyên giá trị tĩnh mặc định.
 */
async function loadUserDetail() {
  const numericId = Number(userId.value)
  if (!numericId || Number.isNaN(numericId)) {
    loadedApiUser.value = null
    hasApiRoles.value = false
    availableRoles.value = [...USER_AVAILABLE_ROLES]
    formState.value = mergeUserWithStaticDefaults(null)

    return
  }

  loading.value = true
  apiErrors.value = {}
  try {
    const [userRes, optionsRes] = await Promise.all([
      identityApi.user(numericId),
      identityApi.userOptions().catch(() => null),
    ])

    const optionRoleNames = Array.isArray(optionsRes?.roles)
      ? optionsRes.roles.map(role => role.name).filter(Boolean)
      : []

    if (optionRoleNames.length > 0) {
      hasApiRoles.value = true
      availableRoles.value = optionRoleNames
    }
    else {
      hasApiRoles.value = false
      availableRoles.value = [...USER_AVAILABLE_ROLES]
    }

    loadedApiUser.value = userRes ?? null
    formState.value = mergeUserWithStaticDefaults(loadedApiUser.value)
    formRef.value?.resetValidation()
  }
  catch (err) {
    loadedApiUser.value = null
    hasApiRoles.value = false
    availableRoles.value = [...USER_AVAILABLE_ROLES]
    formState.value = mergeUserWithStaticDefaults(null)
    snackbar.error(firstErrorMessage(err) || `Không tải được người dùng #${userId.value}, đang hiển thị dữ liệu tĩnh.`)
  }
  finally {
    loading.value = false
  }
}

/**
 * Khôi phục toàn bộ dữ liệu biểu mẫu về bản dữ liệu API đã tải (hoặc mẫu tĩnh).
 */
function resetFormState() {
  apiErrors.value = {}
  formState.value = mergeUserWithStaticDefaults(loadedApiUser.value)
  formRef.value?.resetValidation()
}

/**
 * Kiểm tra hợp lệ biểu mẫu và lưu các trường đã nối API (họ tên, email, mật khẩu, vai trò).
 */
async function handleSave() {
  apiErrors.value = {}
  const validation = await formRef.value?.validate()
  if (validation && !validation.valid)
    return

  if (
    formState.value.security.newPassword
    && formState.value.security.newPassword !== formState.value.security.confirmPassword
  ) {
    snackbar.error('Mật khẩu xác nhận chưa trùng khớp.')

    return
  }

  if (!loadedApiUser.value?.id) {
    snackbar.info(`Đã kiểm tra thông tin người dùng #${userId.value || 'mẫu'} (chế độ dữ liệu tĩnh).`)

    return
  }

  saving.value = true
  try {
    const payload = {
      name: String(formState.value.general.fullName ?? '').trim(),
      email: String(formState.value.general.email ?? '').trim(),
    }

    if (hasApiRoles.value)
      payload.roles = Array.isArray(formState.value.selectedRoles) ? [...formState.value.selectedRoles] : []

    if (String(formState.value.security.newPassword ?? '').trim())
      payload.password = String(formState.value.security.newPassword).trim()

    const updatedUser = await identityApi.updateUser(loadedApiUser.value.id, payload)

    loadedApiUser.value = updatedUser ?? loadedApiUser.value
    formState.value = {
      ...mergeUserWithStaticDefaults(loadedApiUser.value),
      general: {
        ...formState.value.general,
        fullName: updatedUser?.fullName || updatedUser?.name || formState.value.general.fullName,
        email: updatedUser?.email || formState.value.general.email,
      },
      contactDetails: { ...formState.value.contactDetails },
      accountPrefs: { ...formState.value.accountPrefs },
      adminNotesHistory: formState.value.adminNotesHistory,
      permissionGroups: formState.value.permissionGroups.map(item => ({ ...item })),
      connectedSocials: formState.value.connectedSocials.map(item => ({ ...item })),
      internalNote: formState.value.internalNote,
      security: {
        ...formState.value.security,
        newPassword: '',
        confirmPassword: '',
      },
    }

    formRef.value?.resetValidation()
    snackbar.success(`Đã cập nhật thông tin người dùng #${loadedApiUser.value.id}.`)
  }
  catch (err) {
    apiErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể lưu thông tin người dùng.')
  }
  finally {
    saving.value = false
  }
}

/**
 * Sao chép mã định danh tài khoản vào clipboard.
 */
async function handleCopyId() {
  try {
    await navigator.clipboard?.writeText(formState.value.accountId)
    snackbar.success(`Đã sao chép ${formState.value.accountId}.`)
  }
  catch {
    snackbar.info(`Mã tài khoản: ${formState.value.accountId}`)
  }
}

/**
 * Hiển thị thông báo mô phỏng thao tác thay đổi ảnh đại diện.
 */
function handleChangeAvatar() {
  snackbar.info('Tính năng tải ảnh đại diện sẽ được gắn API ở bước sau.')
}

/**
 * Bật/tắt trạng thái kết nối mẫu cho tài khoản mạng xã hội được chọn.
 */
function handleToggleSocial(socialKey) {
  if (!socialKey) {
    snackbar.info('Chọn từng nền tảng bên dưới để mô phỏng kết nối.')

    return
  }

  formState.value = {
    ...formState.value,
    connectedSocials: formState.value.connectedSocials.map(item => {
      if (item.key !== socialKey)
        return item

      const nextConnected = !item.connected

      return {
        ...item,
        connected: nextConnected,
        handle: nextConnected ? `@${formState.value.general.nickname || 'user'}.${item.key}` : 'Chưa liên kết tài khoản',
      }
    }),
  }
}

/**
 * Điều hướng quay lại trang danh sách người dùng.
 */
function goBackToList() {
  router.push({ name: 'admin-identity-users-list' })
}

onMounted(loadUserDetail)
watch(userId, loadUserDetail)
</script>

<template>
  <div>
    <!-- Page Header chuẩn Mục 3.1 -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Chỉnh sửa người dùng #{{ userId || '1024' }}
        </h4>

        <div class="text-body-1">
          Cập nhật hồ sơ cá nhân, bảo mật đăng nhập, phân quyền và kênh kết nối của tài khoản
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :disabled="saving"
          @click="goBackToList"
        >
          Quay lại
        </VBtn>

        <VBtn
          variant="tonal"
          color="primary"
          prepend-icon="tabler-refresh"
          :disabled="loading || saving"
          @click="resetFormState"
        >
          Đặt lại
        </VBtn>

        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          :disabled="loading"
          @click="handleSave"
        >
          Lưu thay đổi
        </VBtn>
      </div>
    </div>

    <VProgressLinear
      v-if="loading"
      indeterminate
      color="primary"
      class="mb-4"
    />

    <!-- Bố cục 3 cột chuẩn (3 / 5 / 4) -->
    <VForm
      ref="formRef"
      @submit.prevent="handleSave"
    >
      <VRow>
        <VCol
          cols="12"
          lg="3"
        >
          <UserProfileSummaryCard
            :user-state="formState"
            :activity-stats="USER_ACTIVITY_STATS"
            @copy-id="handleCopyId"
            @change-avatar="handleChangeAvatar"
          />
        </VCol>

        <VCol
          cols="12"
          lg="5"
        >
          <UserDetailTabsCard
            v-model="formState"
            :tabs="USER_CENTER_TABS"
            :api-errors="apiErrors"
          />
        </VCol>

        <VCol
          cols="12"
          lg="4"
        >
          <UserAccessRightSidebar
            v-model="formState"
            :available-roles="availableRoles"
            @toggle-social="handleToggleSocial"
          />
        </VCol>
      </VRow>
    </VForm>
  </div>
</template>
