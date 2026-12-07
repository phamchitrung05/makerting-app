<!--
  =====================================================================
  CHỨC NĂNG FILE: Card 5 tab chi tiết người dùng (cột giữa `lg="5"`) gồm:
  Thông tin chung, Liên hệ, Cài đặt tài khoản, Bảo mật và Ghi chú.
  =====================================================================

  Tuân thủ chuẩn Vuexy (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`):
  - Sử dụng `AppTextField`, `AppSelect`, `AppTextarea` (Mục 3.4 & 3.5c).
  - Không dùng `elevation="0"`, `rounded="xl"`, `border` trên `VCard`.
  - Dùng `VWindow.disable-tab-transition` kết hợp thanh nút phân đoạn.
  - Cập nhật dữ liệu bất biến qua `emit('update:modelValue', ...)`.

  CÁC HÀM TRONG FILE:
  - updateNestedField(section, field, value): cập nhật thuộc tính trong section.
  - updateTopField(field, value): cập nhật thuộc tính cấp cao của state.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : props `modelValue`, `tabs`, `apiErrors`.
  - OUTPUT: emit `update:modelValue` khi người dùng thay đổi giá trị form.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'

const props = defineProps({
  modelValue: {
    type: Object,
    required: true,
  },
  tabs: {
    type: Array,
    required: true,
  },
  apiErrors: {
    type: Object,
    default: () => ({}),
  },
})

const emit = defineEmits(['update:modelValue'])

const activeTab = ref('general')
const showNewPassword = ref(false)
const showConfirmPassword = ref(false)

const requiredRule = val => Boolean(String(val ?? '').trim()) || 'Trường này là bắt buộc.'
const emailRule = val => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(val ?? '').trim()) || 'Email chưa đúng định dạng.'
const passwordMinRule = val => !val || String(val).length >= 6 || 'Mật khẩu mới phải có ít nhất 6 ký tự.'

/**
 * Cập nhật một trường bên trong nhóm dữ liệu con của `userState`.
 */
function updateNestedField(section, field, value) {
  emit('update:modelValue', {
    ...props.modelValue,
    [section]: {
      ...props.modelValue[section],
      [field]: value,
    },
  })
}

/**
 * Cập nhật một trường ở cấp gốc của `userState`.
 */
function updateTopField(field, value) {
  emit('update:modelValue', {
    ...props.modelValue,
    [field]: value,
  })
}
</script>

<template>
  <VCard>
    <VCardText>
      <div class="d-flex flex-wrap gap-2">
        <VBtn
          v-for="tab in tabs"
          :key="tab.value"
          :variant="activeTab === tab.value ? 'flat' : 'tonal'"
          :color="activeTab === tab.value ? 'primary' : 'secondary'"
          :prepend-icon="tab.icon"
          @click="activeTab = tab.value"
        >
          {{ tab.title }}
        </VBtn>
      </div>

      <VDivider class="my-5" />

      <VWindow
        v-model="activeTab"
        class="disable-tab-transition"
      >
        <!-- Tab 1: Thông tin chung -->
        <VWindowItem value="general">
          <h6 class="text-subtitle-1 font-weight-medium text-high-emphasis mb-4">
            Thông tin cơ bản
          </h6>

          <VRow>
            <VCol cols="12">
              <AppTextField
                :model-value="modelValue.general.fullName"
                label="Họ và tên *"
                placeholder="Nhập họ và tên"
                :rules="[requiredRule]"
                :error-messages="apiErrors.name"
                @update:model-value="updateNestedField('general', 'fullName', $event)"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                :model-value="modelValue.general.email"
                label="Email *"
                type="email"
                placeholder="email@example.com"
                :rules="[requiredRule, emailRule]"
                :error-messages="apiErrors.email"
                @update:model-value="updateNestedField('general', 'email', $event)"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                :model-value="modelValue.general.phone"
                label="Số điện thoại"
                placeholder="0912 345 678"
                @update:model-value="updateNestedField('general', 'phone', $event)"
              />
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- Tab 2: Liên hệ -->
        <VWindowItem value="contact">
          <h6 class="text-subtitle-1 font-weight-medium text-high-emphasis mb-4">
            Thông tin liên hệ công việc
          </h6>

          <VRow>
            <VCol cols="12">
              <AppTextField
                :model-value="modelValue.contactDetails.address"
                label="Địa chỉ liên hệ chi tiết"
                placeholder="Số nhà, tên đường, phường/xã..."
                @update:model-value="updateNestedField('contactDetails', 'address', $event)"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                :model-value="modelValue.contactDetails.city"
                label="Tỉnh / Thành phố"
                placeholder="Hà Nội"
                @update:model-value="updateNestedField('contactDetails', 'city', $event)"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                :model-value="modelValue.contactDetails.workSocial"
                label="Zalo / Telegram liên hệ công việc"
                placeholder="@username hoặc số Zalo"
                @update:model-value="updateNestedField('contactDetails', 'workSocial', $event)"
              />
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- Tab 3: Cài đặt tài khoản -->
        <VWindowItem value="account-settings">
          <h6 class="text-subtitle-1 font-weight-medium text-high-emphasis mb-4">
            Cài đặt thông báo &amp; phân công
          </h6>

          <div class="d-flex flex-column gap-4">
            <div class="pa-4 rounded border d-flex align-center justify-space-between gap-4">
              <div>
                <div class="text-body-1 font-weight-medium text-high-emphasis">
                  Nhận thông báo qua Email khi có bình luận mới
                </div>
                <div class="text-body-2 text-medium-emphasis mt-1">
                  Gửi thông báo tổng hợp khi chiến dịch hoặc bài viết phát sinh tương tác mới.
                </div>
              </div>

              <VSwitch
                :model-value="modelValue.accountPrefs.notifyEmailOnComment"
                color="primary"
                hide-details
                @update:model-value="updateNestedField('accountPrefs', 'notifyEmailOnComment', Boolean($event))"
              />
            </div>

            <div class="pa-4 rounded border d-flex align-center justify-space-between gap-4">
              <div>
                <div class="text-body-1 font-weight-medium text-high-emphasis">
                  Tự động gán hội thoại Inbox mới
                </div>
                <div class="text-body-2 text-medium-emphasis mt-1">
                  Tự động điều phối hội thoại khách hàng mới về tài khoản này khi trực tuyến.
                </div>
              </div>

              <VSwitch
                :model-value="modelValue.accountPrefs.autoAssignInbox"
                color="primary"
                hide-details
                @update:model-value="updateNestedField('accountPrefs', 'autoAssignInbox', Boolean($event))"
              />
            </div>
          </div>
        </VWindowItem>

        <!-- Tab 4: Bảo mật -->
        <VWindowItem value="security">
          <h6 class="text-subtitle-1 font-weight-medium text-high-emphasis mb-4">
            Bảo mật đăng nhập
          </h6>

          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                :model-value="modelValue.security.newPassword"
                label="Mật khẩu mới"
                placeholder="Để trống nếu không đổi"
                :type="showNewPassword ? 'text' : 'password'"
                :append-inner-icon="showNewPassword ? 'tabler-eye-off' : 'tabler-eye'"
                :rules="[passwordMinRule]"
                :error-messages="apiErrors.password"
                @click:append-inner="showNewPassword = !showNewPassword"
                @update:model-value="updateNestedField('security', 'newPassword', $event)"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                :model-value="modelValue.security.confirmPassword"
                label="Xác nhận mật khẩu mới"
                placeholder="Nhập lại mật khẩu mới"
                :type="showConfirmPassword ? 'text' : 'password'"
                :append-inner-icon="showConfirmPassword ? 'tabler-eye-off' : 'tabler-eye'"
                @click:append-inner="showConfirmPassword = !showConfirmPassword"
                @update:model-value="updateNestedField('security', 'confirmPassword', $event)"
              />
            </VCol>

            <VCol cols="12">
              <div class="pa-4 rounded border d-flex align-center justify-space-between gap-4">
                <div>
                  <div class="text-body-1 font-weight-medium text-high-emphasis">
                    Xác thực hai yếu tố (2FA)
                  </div>
                  <div class="text-body-2 text-medium-emphasis mt-1">
                    Bảo vệ tài khoản bằng mã xác thực OTP khi đăng nhập từ thiết bị lạ.
                  </div>
                </div>

                <VSwitch
                  :model-value="modelValue.security.twoFactorEnabled"
                  color="primary"
                  hide-details
                  @update:model-value="updateNestedField('security', 'twoFactorEnabled', Boolean($event))"
                />
              </div>
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- Tab 5: Ghi chú -->
        <VWindowItem value="notes-tab">
          <h6 class="text-subtitle-1 font-weight-medium text-high-emphasis mb-4">
            Lịch sử ghi chú quản trị viên
          </h6>

          <AppTextarea
            :model-value="modelValue.adminNotesHistory"
            label="Lịch sử ghi chú quản trị viên"
            placeholder="Nhập lịch sử xử lý hoặc lưu ý từ quản trị viên..."
            rows="6"
            @update:model-value="updateTopField('adminNotesHistory', $event)"
          />
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>
