<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang quản lý tài khoản nhân sự nội bộ (Users).
  =====================================================================

  Hiển thị danh sách User (`VDataTableServer`), lọc theo từ khóa/vai trò,
  dialog 3 vùng `AppDialogLayout` tạo mới hoặc cập nhật thông tin, mật khẩu,
  vai trò (`roles`) và nhóm kênh phụ trách (`channel_group_ids`), cùng dialog
  xác nhận xóa an toàn.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadUsers(): tải danh sách nhân sự phân trang từ API `/v1/admin/identity/users`.
  - loadOptions(): tải danh sách vai trò và nhóm kênh phục vụ bộ lọc & form.
  - openCreate() / openEdit(user) / openDelete(user): mở dialog tương ứng.
  - saveUser(): validate form và gọi API tạo mới / cập nhật nhân sự.
  - confirmDelete(): gọi API xóa nhân sự đã chọn.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : API module Identity (`/v1/admin/identity/users`).
  - OUTPUT: UI quản trị User & phân quyền nhóm kênh đầy đủ Light/Dark mode.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, reactive, ref, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { identityApi } from '../../../services/identityApi'

definePage({ meta: { layout: 'default' } })

const snackbar = useSnackbar()
const currentUserData = useCookie('userData')

const users = ref([])
const usersLength = ref(0)
const loading = ref(false)
const search = ref('')
const roleFilter = ref('')
const tableOptions = ref({ page: 1, itemsPerPage: 10 })

const roleOptions = ref([])
const channelGroupOptions = ref([])

const dialogOpen = ref(false)
const saving = ref(false)
const editingUser = ref(null)
const formRef = ref(null)
const formErrors = ref({})
const showPassword = ref(false)
const formId = useId()

const deleteDialog = ref(false)
const deletingUser = ref(null)
const deleting = ref(false)

const form = reactive({
  name: '',
  email: '',
  password: '',
  roles: [],
  channel_group_ids: [],
})

const headers = [
  { title: 'Nhân sự', key: 'name' },
  { title: 'Vai trò', key: 'roles', sortable: false },
  { title: 'Nhóm kênh', key: 'channel_groups', sortable: false },
  { title: 'Ngày tạo', key: 'created_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

const roleFilterItems = computed(() => [
  { title: 'Tất cả vai trò', value: '' },
  ...roleOptions.value.map(r => ({ title: r.name, value: r.name })),
])

const roleSelectItems = computed(() => roleOptions.value.map(r => ({
  title: r.name,
  value: r.name,
})))

const channelGroupSelectItems = computed(() => channelGroupOptions.value.map(g => ({
  title: g.name,
  value: g.id,
})))

/**
 * CHỨC NĂNG: Tải danh sách tài khoản nhân sự phân trang từ Identity API.
 * INPUT: không (đọc `search`, `roleFilter`, `tableOptions`).
 * OUTPUT: Promise<void>.
 */
async function loadUsers() {
  loading.value = true
  try {
    const res = await identityApi.users({
      search: search.value || undefined,
      role: roleFilter.value || undefined,
      page: tableOptions.value.page,
      itemsPerPage: tableOptions.value.itemsPerPage,
    })

    users.value = res?.items ?? []
    usersLength.value = res?.itemsLength ?? 0
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không tải được danh sách User.')
  } finally {
    loading.value = false
  }
}

/**
 * CHỨC NĂNG: Tải tùy chọn vai trò và nhóm kênh cho form và bộ lọc.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function loadOptions() {
  try {
    const res = await identityApi.userOptions()

    roleOptions.value = Array.isArray(res?.roles) ? res.roles : []
    channelGroupOptions.value = Array.isArray(res?.channel_groups) ? res.channel_groups : []
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không tải được danh sách vai trò.')
  }
}

/**
 * CHỨC NĂNG: Mở dialog tạo mới tài khoản nhân sự.
 * INPUT: không. OUTPUT: void.
 */
function openCreate() {
  editingUser.value = null
  form.name = ''
  form.email = ''
  form.password = ''
  form.roles = []
  form.channel_group_ids = []
  formErrors.value = {}
  showPassword.value = false
  dialogOpen.value = true
}

/**
 * CHỨC NĂNG: Mở dialog chỉnh sửa thông tin, vai trò & nhóm kênh của User.
 * INPUT: user (Object). OUTPUT: void.
 */
function openEdit(user) {
  editingUser.value = user
  form.name = user.name || ''
  form.email = user.email || ''
  form.password = ''
  form.roles = Array.isArray(user.roles) ? [...user.roles] : []
  form.channel_group_ids = Array.isArray(user.channel_groups)
    ? user.channel_groups.map(g => g.id)
    : []
  formErrors.value = {}
  showPassword.value = false
  dialogOpen.value = true
}

/**
 * CHỨC NĂNG: Mở dialog xác nhận trước khi xóa tài khoản nhân sự.
 * INPUT: user (Object). OUTPUT: void.
 */
function openDelete(user) {
  deletingUser.value = user
  deleteDialog.value = true
}

/**
 * CHỨC NĂNG: Dọn trạng thái lỗi và password tạm sau khi dialog đóng hoàn tất.
 * INPUT: không. OUTPUT: void.
 */
function resetAfterLeave() {
  if (dialogOpen.value)
    return

  formErrors.value = {}
  form.password = ''
  formRef.value?.resetValidation()
}

/**
 * CHỨC NĂNG: Lưu thông tin tạo mới hoặc cập nhật nhân sự qua API.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function saveUser() {
  formErrors.value = {}
  const validation = await formRef.value?.validate()
  if (validation && !validation.valid)
    return

  saving.value = true
  try {
    const payload = {
      name: form.name.trim(),
      email: form.email.trim(),
      roles: form.roles,
      channel_group_ids: form.channel_group_ids,
    }

    if (form.password.trim())
      payload.password = form.password.trim()

    if (editingUser.value?.id) {
      await identityApi.updateUser(editingUser.value.id, payload)
      snackbar.success('Đã cập nhật thông tin User.')
    } else {
      await identityApi.createUser(payload)
      snackbar.success('Đã tạo tài khoản User mới.')
    }

    dialogOpen.value = false
    await loadUsers()
  } catch (err) {
    formErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể lưu thông tin User.')
  } finally {
    saving.value = false
  }
}

/**
 * CHỨC NĂNG: Xác nhận xóa tài khoản nhân sự đang chọn qua API.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function confirmDelete() {
  if (!deletingUser.value?.id || deleting.value)
    return

  deleting.value = true
  try {
    await identityApi.deleteUser(deletingUser.value.id)
    snackbar.success(`Đã xóa tài khoản "${deletingUser.value.name}".`)
    deleteDialog.value = false
    deletingUser.value = null
    await loadUsers()
  } catch (err) {
    snackbar.error(firstErrorMessage(err) || 'Không thể xóa tài khoản.')
  } finally {
    deleting.value = false
  }
}

/**
 * CHỨC NĂNG: Tạo chữ cái viết tắt cho avatar khi User chưa có ảnh đại diện.
 * INPUT: name (string). OUTPUT: string.
 */
function initials(name) {
  return String(name || 'U')
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map(part => part[0]?.toUpperCase() || '')
    .join('')
}

/**
 * CHỨC NĂNG: Định dạng ngày tạo sang tiếng Việt.
 * INPUT: iso (string|null). OUTPUT: string.
 */
function formatDate(iso) {
  if (!iso)
    return '—'

  return new Date(iso).toLocaleDateString('vi-VN')
}

watch(
  () => [tableOptions.value.page, tableOptions.value.itemsPerPage],
  loadUsers,
)

watch(
  () => [search.value, roleFilter.value],
  () => {
    if (tableOptions.value.page !== 1) {
      tableOptions.value.page = 1

      return
    }
    loadUsers()
  },
)

onMounted(async () => {
  await Promise.allSettled([
    loadOptions(),
    loadUsers(),
  ])
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Quản lý User
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý tài khoản nhân sự nội bộ, vai trò phân quyền và nhóm kênh phụ trách
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          color="primary"
          prepend-icon="tabler-user-plus"
          @click="openCreate"
        >
          Thêm User
        </VBtn>
      </div>
    </div>

    <!-- Bộ lọc -->
    <VCard class="mb-6">
      <VCardText>
        <VRow class="align-center">
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="search"
              placeholder="Tìm theo tên hoặc email nhân sự..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="roleFilter"
              :items="roleFilterItems"
              placeholder="Lọc theo vai trò"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            md="2"
            class="d-flex justify-end"
          >
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-refresh"
              :loading="loading"
              @click="loadUsers"
            >
              Tải lại
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Bảng danh sách User -->
    <VCard>
      <VDataTableServer
        v-model:page="tableOptions.page"
        v-model:items-per-page="tableOptions.itemsPerPage"
        :headers="headers"
        :items="users"
        :items-length="usersLength"
        :loading="loading"
        class="text-no-wrap"
      >
        <template #item.name="{ item }">
          <div class="d-flex align-center gap-x-3 py-2">
            <VAvatar
              color="primary"
              variant="tonal"
              size="38"
            >
              <VImg
                v-if="item.avatar"
                :src="item.avatar"
                :alt="item.name"
                cover
              />
              <span
                v-else
                class="text-sm font-weight-medium"
              >
                {{ initials(item.name) }}
              </span>
            </VAvatar>

            <div>
              <RouterLink
                :to="{ name: 'admin-identity-users-edit-id', params: { id: item.id } }"
                class="text-body-1 font-weight-medium text-high-emphasis text-decoration-none"
              >
                {{ item.name }}
              </RouterLink>
              <div class="text-caption text-medium-emphasis">
                {{ item.email }}
              </div>
            </div>
          </div>
        </template>

        <template #item.roles="{ item }">
          <div class="d-flex align-center flex-wrap gap-1">
            <VChip
              v-for="r in item.roles || []"
              :key="r"
              size="small"
              :color="r === 'super-admin' ? 'error' : 'primary'"
              variant="tonal"
              label
            >
              {{ r }}
            </VChip>
            <span
              v-if="!(item.roles && item.roles.length)"
              class="text-caption text-disabled"
            >
              Chưa gán vai trò
            </span>
          </div>
        </template>

        <template #item.channel_groups="{ item }">
          <div class="d-flex align-center flex-wrap gap-1">
            <VChip
              v-for="grp in item.channel_groups || []"
              :key="grp.id"
              size="small"
              color="info"
              variant="tonal"
              label
            >
              {{ grp.name }}
            </VChip>
            <span
              v-if="!(item.channel_groups && item.channel_groups.length)"
              class="text-caption text-disabled"
            >
              Toàn hệ thống / Chưa gán
            </span>
          </div>
        </template>

        <template #item.created_at="{ item }">
          {{ formatDate(item.created_at) }}
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              :to="{ name: 'admin-identity-users-edit-id', params: { id: item.id } }"
              aria-label="Mở trang chỉnh sửa User"
            >
              <VIcon icon="tabler-external-link" />
            </IconBtn>
            <IconBtn
              size="small"
              aria-label="Sửa nhanh User"
              @click="openEdit(item)"
            >
              <VIcon icon="tabler-edit" />
            </IconBtn>
            <IconBtn
              v-if="currentUserData?.id !== item.id"
              size="small"
              color="error"
              aria-label="Xóa User"
              @click="openDelete(item)"
            >
              <VIcon icon="tabler-trash" />
            </IconBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <!-- Dialog Thêm / Sửa User -->
    <VDialog
      v-model="dialogOpen"
      max-width="640"
      scrollable
      :persistent="saving"
      @after-leave="resetAfterLeave"
    >
      <AppDialogLayout
        :title="editingUser ? `Chỉnh sửa: ${editingUser.name}` : 'Thêm User mới'"
        subtitle="Thiết lập thông tin đăng nhập, vai trò phân quyền và nhóm kênh phụ trách"
        :close-disabled="saving"
        close-label="Đóng hộp thoại thông tin User"
        @close="dialogOpen = false"
      >
        <VCardText>
          <VForm
            :id="formId"
            ref="formRef"
            @submit.prevent="saveUser"
          >
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.name"
                  label="Họ và tên *"
                  placeholder="Ví dụ: Nguyễn Văn A"
                  :rules="[v => !!v?.trim() || 'Vui lòng nhập họ tên']"
                  :error-messages="formErrors.name"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.email"
                  label="Email đăng nhập *"
                  placeholder="nhanvien@congty.vn"
                  type="email"
                  :rules="[v => !!v?.trim() || 'Vui lòng nhập email']"
                  :error-messages="formErrors.email"
                />
              </VCol>

              <VCol cols="12">
                <AppTextField
                  v-model="form.password"
                  :label="editingUser ? 'Mật khẩu mới (để trống nếu giữ nguyên)' : 'Mật khẩu *'"
                  placeholder="Tối thiểu 6 ký tự"
                  :type="showPassword ? 'text' : 'password'"
                  :append-inner-icon="showPassword ? 'tabler-eye-off' : 'tabler-eye'"
                  :rules="editingUser ? [] : [v => !!v?.trim() || 'Vui lòng nhập mật khẩu', v => (v && v.length >= 6) || 'Mật khẩu tối thiểu 6 ký tự']"
                  :error-messages="formErrors.password"
                  @click:append-inner="showPassword = !showPassword"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppSelect
                  v-model="form.roles"
                  label="Vai trò (Roles)"
                  placeholder="Chọn vai trò"
                  :items="roleSelectItems"
                  multiple
                  chips
                  closable-chips
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppSelect
                  v-model="form.channel_group_ids"
                  label="Nhóm kênh phụ trách"
                  placeholder="Chọn nhóm kênh"
                  :items="channelGroupSelectItems"
                  multiple
                  chips
                  closable-chips
                />
              </VCol>
            </VRow>
          </VForm>
        </VCardText>

        <template #footer>
          <VCardActions class="justify-end">
            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="saving"
              @click="dialogOpen = false"
            >
              Hủy
            </VBtn>
            <VBtn
              type="submit"
              :form="formId"
              variant="flat"
              color="primary"
              prepend-icon="tabler-device-floppy"
              :loading="saving"
            >
              {{ editingUser ? 'Lưu thay đổi' : 'Tạo User' }}
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>

    <!-- Dialog Xác nhận xóa User -->
    <VDialog
      v-model="deleteDialog"
      max-width="460"
      scrollable
      :persistent="deleting"
      @after-leave="deletingUser = null"
    >
      <AppDialogLayout
        v-if="deletingUser"
        title="Xác nhận xóa User"
        :close-disabled="deleting"
        close-label="Đóng hộp thoại xác nhận xóa"
        @close="deleteDialog = false"
      >
        <VCardText>
          <p class="mb-0">
            Bạn có chắc muốn xóa tài khoản <strong>{{ deletingUser.name }}</strong> ({{ deletingUser.email }})?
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
              Xóa User
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </div>
</template>
