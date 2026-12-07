<!--
  =====================================================================
  CHỨC NĂNG FILE: View chi tiết & chỉnh sửa Vai trò + ma trận Permission
  (`/admin/identity/roles/edit/:id`).
  =====================================================================

  Hiển thị form chỉnh sửa tên vai trò và ma trận checkbox quyền hạn theo
  từng module (`identityApi.permissionMatrix()` + `identityApi.role(id)`),
  sẵn sàng mở rộng giao diện chi tiết sau này.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadData(): tải thông tin vai trò theo `route.params.id` và ma trận quyền.
  - checked(perm) / toggle(perm): kiểm tra và bật/tắt quyền hạn.
  - saveRole(): lưu vai trò qua `identityApi.updateRole(roleId, payload)`.
  - goBack(): quay lại trang danh sách vai trò (`admin-identity-roles-list`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` từ `useRoute()`.
  - OUTPUT: Giao diện trang Edit Role kết nối API thật.
  =====================================================================
-->
<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { identityApi } from '../services/identityApi'

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()

const roleId = computed(() => Number(route.params.id || 0))
const loading = ref(true)
const saving = ref(false)
const roleDetail = ref(null)
const matrix = ref({})
const formErrors = ref({})

const form = reactive({
  name: '',
  permissions: [],
})

const isSuperAdmin = computed(() => roleDetail.value?.name === 'super-admin')

const moduleList = computed(() =>
  Object.entries(matrix.value).map(([key, mod]) => ({
    key,
    label: mod.label,
    permissions: Object.entries(mod.permissions || {}).map(([name, label]) => ({ name, label })),
  })),
)

/**
 * CHỨC NĂNG: Tải chi tiết vai trò và ma trận quyền theo module.
 * INPUT: không (đọc `roleId.value`). OUTPUT: Promise<void>.
 */
async function loadData() {
  if (!roleId.value)
    return

  loading.value = true
  try {
    const [matrixRes, roleRes] = await Promise.all([
      identityApi.permissionMatrix(),
      identityApi.role(roleId.value),
    ])

    matrix.value = matrixRes?.modules ?? {}
    roleDetail.value = roleRes
    form.name = roleRes?.name || ''
    form.permissions = Array.isArray(roleRes?.permissions) ? [...roleRes.permissions] : []
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không tải được thông tin vai trò.')
  } finally {
    loading.value = false
  }
}

/**
 * CHỨC NĂNG: Kiểm tra quyền đang được chọn trong vai trò.
 * INPUT: perm (string). OUTPUT: bool.
 */
function checked(perm) {
  return form.permissions.includes(perm)
}

/**
 * CHỨC NĂNG: Bật hoặc tắt một quyền trong danh sách `form.permissions`.
 * INPUT: perm (string). OUTPUT: void.
 */
function toggle(perm) {
  const idx = form.permissions.indexOf(perm)
  if (idx === -1)
    form.permissions.push(perm)
  else
    form.permissions.splice(idx, 1)
}

/**
 * CHỨC NĂNG: Lưu thông tin chỉnh sửa vai trò và quyền hạn lên API.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function saveRole() {
  if (!roleId.value || saving.value)
    return

  formErrors.value = {}
  saving.value = true
  try {
    const updated = await identityApi.updateRole(roleId.value, {
      name: form.name.trim(),
      permissions: form.permissions,
    })

    roleDetail.value = updated
    snackbar.success('Đã cập nhật vai trò và quyền hạn.')
  } catch (err) {
    formErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể lưu vai trò.')
  } finally {
    saving.value = false
  }
}

/**
 * CHỨC NĂNG: Quay về trang danh sách Vai trò & Phân quyền.
 * INPUT: không. OUTPUT: void.
 */
function goBack() {
  router.push({ name: 'admin-identity-roles-list' })
}

onMounted(loadData)
</script>

<template>
  <div>
    <div class="d-flex flex-wrap justify-space-between align-center gap-4 mb-6">
      <div class="d-flex align-center gap-3">
        <VBtn
          variant="tonal"
          color="secondary"
          icon="tabler-arrow-left"
          aria-label="Quay lại danh sách vai trò"
          @click="goBack"
        />
        <div>
          <h4 class="text-h4 font-weight-medium mb-1">
            {{ roleDetail?.name ? `Chỉnh sửa vai trò: ${roleDetail.name}` : 'Chỉnh sửa vai trò' }}
          </h4>
          <div class="text-body-2 text-medium-emphasis">
            Cấu hình tên vai trò và danh sách quyền theo từng module
          </div>
        </div>
      </div>

      <div class="d-flex gap-2">
        <VBtn
          variant="tonal"
          color="secondary"
          @click="goBack"
        >
          Quay lại
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          :disabled="loading || isSuperAdmin"
          @click="saveRole"
        >
          Lưu thay đổi
        </VBtn>
      </div>
    </div>

    <VCard>
      <VProgressLinear
        v-if="loading"
        indeterminate
        color="primary"
      />

      <VCardText v-if="!loading && roleDetail">
        <VAlert
          v-if="isSuperAdmin"
          type="warning"
          variant="tonal"
          class="mb-6"
        >
          Vai trò <strong>super-admin</strong> được bảo vệ toàn quyền hệ thống và không cho phép chỉnh sửa.
        </VAlert>

        <AppTextField
          v-model="form.name"
          label="Tên vai trò"
          placeholder="vd: editor, reviewer"
          :disabled="isSuperAdmin"
          :error-messages="formErrors.name"
          class="mb-6"
        />

        <div class="text-subtitle-1 font-weight-medium mb-3">
          Quyền hạn theo module
        </div>

        <div
          v-for="mod in moduleList"
          :key="mod.key"
          class="mb-5"
        >
          <div class="text-body-1 font-weight-medium mb-2">
            {{ mod.label }}
          </div>
          <VRow dense>
            <VCol
              v-for="perm in mod.permissions"
              :key="perm.name"
              cols="12"
              sm="6"
              md="4"
            >
              <VCheckbox
                :model-value="checked(perm.name)"
                :label="perm.label"
                :disabled="isSuperAdmin"
                density="compact"
                hide-details
                @update:model-value="toggle(perm.name)"
              />
            </VCol>
          </VRow>
          <VDivider class="mt-3" />
        </div>
      </VCardText>

      <VCardText
        v-else-if="!loading && !roleDetail"
        class="text-center py-10 text-medium-emphasis"
      >
        Không tìm thấy vai trò.
      </VCardText>
    </VCard>
  </div>
</template>
