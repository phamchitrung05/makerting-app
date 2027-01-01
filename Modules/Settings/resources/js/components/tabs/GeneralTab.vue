<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Thông tin chung" — nối API thật nhóm 'site'
  (bảng `settings`, `group = 'site'`) qua `useSettingsGroup('site')`.
  =====================================================================
  - Tự động tải giá trị thật từ GET /api/v1/admin/settings/site khi mount.
  - Chọn/upload Logo ứng dụng qua MediaPickerDialog (lưu bảng media_assets
  + gán `logo_media_id` & `logo_url` vào bảng `settings`).
  - Đổi đường dẫn quản trị thì hỏi xác nhận, lưu xong tải lại trang ở địa chỉ mới.
  - Expose saveSettings & resetDefaults cho page header gọi trực tiếp.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onMounted, ref } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import { useSettingsGroup } from '../../composables/useSettingsGroup'
import SettingsAdminPathCard from '../SettingsAdminPathCard.vue'

const {
  form,
  loading,
  saving,
  conflict,
  errors,
  snack,
  load,
  save,
} = useSettingsGroup('site')

const logoPicker = ref(null)
const adminPathCard = ref(null)

const timezoneItems = [
  { title: '(GMT+07:00) Hồ Chí Minh', value: 'Asia/Ho_Chi_Minh' },
  { title: '(GMT+08:00) Singapore', value: 'Asia/Singapore' },
  { title: '(GMT+09:00) Tokyo', value: 'Asia/Tokyo' },
  { title: '(GMT+00:00) UTC', value: 'UTC' },
]

const localeItems = [
  { title: 'Tiếng Việt', value: 'vi' },
  { title: 'English', value: 'en' },
]

const dateFormatItems = ['DD/MM/YYYY', 'YYYY-MM-DD', 'MM/DD/YYYY']

const timeFormatItems = [
  { title: '24 giờ (14:30)', value: '24h' },
  { title: '12 giờ (02:30 PM)', value: '12h' },
]

const numberFormatItems = ['1,234,567.89', '1.234.567,89']

const currencyItems = ['VND', 'USD']

function onSelectLogo(assets) {
  const asset = assets?.[0]
  if (!asset)
    return

  form.value.logo_media_id = asset.id ?? null
  form.value.logo_url = asset.url || asset.thumb_url || null
}

function clearLogo() {
  form.value.logo_media_id = null
  form.value.logo_url = null
}

/*
 * CHỨC NĂNG: Lưu cài đặt chung; nếu đổi đường dẫn quản trị thì hỏi trước rồi mở địa chỉ mới.
 * INPUT: không. OUTPUT: boolean, false khi hủy hoặc lưu lỗi.
 * SIDE EFFECT: gọi API và có thể tải lại trang.
 */
const saveSettings = async () => {
  const changingPath = Boolean(adminPathCard.value?.changed)
  if (changingPath && !await adminPathCard.value.confirmChange())
    return false

  const saved = await save()
  if (saved && changingPath)
    adminPathCard.value.goToNewPath()

  return saved
}

const resetDefaults = () => {
  form.value = {
    ...form.value,
    site_name: 'Makerting',
    site_description: null,
    timezone: 'Asia/Ho_Chi_Minh',
    locale: 'vi',
    contact_email: null,
    tagline: null,
    website_url: null,
    contact_phone: null,
    contact_address: null,
    logo_media_id: null,
    logo_url: null,
    allow_register: true,
    maintenance_mode: false,
    multi_device_login: true,
    show_landing_page: true,
    enable_notifications: true,
    activity_log: true,
    date_format: 'DD/MM/YYYY',
    time_format: '24h',
    number_format: '1,234,567.89',
    currency: 'VND',
  }
}

onMounted(() => {
  load()
})

// Expose cho trang cha (page header) gọi trực tiếp qua ref.
defineExpose({ saveSettings, resetDefaults })
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <VAlert
      v-if="conflict"
      type="warning"
      variant="tonal"
      closable
    >
      Cấu hình Chung vừa được người khác cập nhật. Bấm tải lại để đồng bộ phiên bản mới nhất trước khi lưu.
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          @click="load"
        >
          Tải lại
        </VBtn>
      </template>
    </VAlert>

    <VCard
      title="Thông tin ứng dụng"
      subtitle="Cập nhật các thông tin cơ bản về ứng dụng của bạn."
      :loading="loading"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="3"
          >
            <div class="text-body-2 mb-2">
              Logo ứng dụng
            </div>
            <div
              class="logo-upload-box rounded pa-4 d-flex flex-column align-center justify-center text-center cursor-pointer"
              @click="logoPicker?.open()"
            >
              <VAvatar
                v-if="form.logo_url"
                :image="form.logo_url"
                size="64"
                rounded
                class="mb-3"
              />
              <VIcon
                v-else
                icon="tabler-photo"
                size="40"
                color="secondary"
                class="mb-3"
              />
              <div class="d-flex flex-wrap gap-2 justify-center">
                <VBtn
                  variant="tonal"
                  size="small"
                  color="secondary"
                  prepend-icon="tabler-upload"
                  @click.stop="logoPicker?.open()"
                >
                  {{ form.logo_url ? 'Đổi logo' : 'Chọn logo' }}
                </VBtn>
                <VBtn
                  v-if="form.logo_url"
                  variant="text"
                  size="small"
                  color="error"
                  icon="tabler-x"
                  title="Xóa logo"
                  @click.stop="clearLogo"
                />
              </div>
            </div>
            <div class="text-caption text-disabled mt-2">
              PNG, JPG hoặc SVG qua Thư viện Media.
            </div>
          </VCol>

          <VCol
            cols="12"
            md="9"
          >
            <VRow>
              <VCol
                cols="12"
                sm="6"
              >
                <AppTextField
                  v-model="form.site_name"
                  label="Tên ứng dụng *"
                  :error-messages="errors.site_name"
                  required
                />
              </VCol>
              <VCol
                cols="12"
                sm="6"
              >
                <AppTextField
                  v-model="form.website_url"
                  label="Địa chỉ website"
                  placeholder="https://example.com"
                  :error-messages="errors.website_url"
                />
              </VCol>
              <VCol
                cols="12"
                sm="6"
              >
                <AppTextField
                  v-model="form.tagline"
                  label="Khẩu hiệu / Slogan"
                  :error-messages="errors.tagline"
                />
              </VCol>
              <VCol
                cols="12"
                sm="6"
              >
                <AppTextarea
                  v-model="form.site_description"
                  label="Mô tả ngắn"
                  rows="2"
                  maxlength="500"
                  :error-messages="errors.site_description"
                />
              </VCol>
            </VRow>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VCard
      title="Thông tin liên hệ"
      subtitle="Thông tin liên hệ sẽ hiển thị ở email, thông báo và trang công khai."
      :loading="loading"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            sm="6"
          >
            <AppTextField
              v-model="form.contact_email"
              label="Email liên hệ"
              prepend-inner-icon="tabler-mail"
              :error-messages="errors.contact_email"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <AppTextField
              v-model="form.contact_phone"
              label="Số điện thoại"
              prepend-inner-icon="tabler-phone"
              :error-messages="errors.contact_phone"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <AppTextField
              v-model="form.contact_address"
              label="Địa chỉ công ty"
              prepend-inner-icon="tabler-map-pin"
              :error-messages="errors.contact_address"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <AppSelect
              v-model="form.timezone"
              :items="timezoneItems"
              item-title="title"
              item-value="value"
              label="Múi giờ"
              prepend-inner-icon="tabler-world"
              :error-messages="errors.timezone"
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VCard
      title="Cài đặt cơ bản"
      subtitle="Một số tùy chọn cấu hình chung cho hệ thống."
      :loading="loading"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            sm="6"
          >
            <div class="d-flex flex-column gap-3">
              <div class="d-flex align-start">
                <VSwitch
                  v-model="form.allow_register"
                  color="primary"
                  inset
                  hide-details
                  class="me-3 mt-n1"
                />
                <div>
                  <div class="text-body-2">
                    Cho phép đăng ký tài khoản mới
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Người dùng có thể tự đăng ký tài khoản.
                  </div>
                </div>
              </div>
              <div class="d-flex align-start">
                <VSwitch
                  v-model="form.maintenance_mode"
                  color="primary"
                  inset
                  hide-details
                  class="me-3 mt-n1"
                />
                <div>
                  <div class="text-body-2">
                    Bật chế độ bảo trì
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Tạm thời khóa hệ thống để bảo trì.
                  </div>
                </div>
              </div>
              <div class="d-flex align-start">
                <VSwitch
                  v-model="form.multi_device_login"
                  color="primary"
                  inset
                  hide-details
                  class="me-3 mt-n1"
                />
                <div>
                  <div class="text-body-2">
                    Cho phép đăng nhập nhiều thiết bị
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Người dùng có thể đăng nhập từ nhiều thiết bị.
                  </div>
                </div>
              </div>
            </div>
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <div class="d-flex flex-column gap-3">
              <div class="d-flex align-start">
                <VSwitch
                  v-model="form.show_landing_page"
                  color="primary"
                  inset
                  hide-details
                  class="me-3 mt-n1"
                />
                <div>
                  <div class="text-body-2">
                    Hiển thị trang giới thiệu
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Hiển thị trang giới thiệu công khai.
                  </div>
                </div>
              </div>
              <div class="d-flex align-start">
                <VSwitch
                  v-model="form.enable_notifications"
                  color="primary"
                  inset
                  hide-details
                  class="me-3 mt-n1"
                />
                <div>
                  <div class="text-body-2">
                    Bật thông báo hệ thống
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Gửi thông báo cho người dùng.
                  </div>
                </div>
              </div>
              <div class="d-flex align-start">
                <VSwitch
                  v-model="form.activity_log"
                  color="primary"
                  inset
                  hide-details
                  class="me-3 mt-n1"
                />
                <div>
                  <div class="text-body-2">
                    Ghi nhật ký hoạt động
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Lưu lại các hoạt động quan trọng trong hệ thống.
                  </div>
                </div>
              </div>
            </div>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <SettingsAdminPathCard
      v-if="typeof form.admin_path === 'string'"
      ref="adminPathCard"
      v-model="form.admin_path"
      :error-message="errors['values.admin_path']"
      :disabled="saving"
      :loading="loading"
    />

    <VCard
      title="Ngôn ngữ & Định dạng"
      subtitle="Cấu hình ngôn ngữ, múi giờ và định dạng hiển thị."
      :loading="loading"
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            sm="6"
            md="4"
          >
            <AppSelect
              v-model="form.locale"
              :items="localeItems"
              item-title="title"
              item-value="value"
              label="Ngôn ngữ mặc định"
              :error-messages="errors.locale"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
            md="4"
          >
            <AppSelect
              v-model="form.date_format"
              :items="dateFormatItems"
              label="Định dạng ngày"
              :error-messages="errors.date_format"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
            md="4"
          >
            <AppSelect
              v-model="form.time_format"
              :items="timeFormatItems"
              item-title="title"
              item-value="value"
              label="Định dạng giờ"
              :error-messages="errors.time_format"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
            md="6"
          >
            <AppSelect
              v-model="form.number_format"
              :items="numberFormatItems"
              label="Định dạng số"
              :error-messages="errors.number_format"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
            md="6"
          >
            <AppSelect
              v-model="form.currency"
              :items="currencyItems"
              label="Đơn vị tiền tệ"
              :error-messages="errors.currency"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VCardActions class="justify-end pa-4 pt-0">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          :disabled="loading"
          @click="saveSettings"
        >
          Lưu thông tin chung
        </VBtn>
      </VCardActions>
    </VCard>

    <MediaPickerDialog
      ref="logoPicker"
      :allowed-kinds="['image']"
      title="Chọn hoặc tải lên Logo ứng dụng"
      @select="onSelectLogo"
    />

    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="bottom end"
      timeout="3000"
    >
      {{ snack.text }}
    </VSnackbar>
  </div>
</template>

<style scoped>
.logo-upload-box {
  border: 1.5px dashed rgba(var(--v-border-color), var(--v-border-opacity));
  min-height: 128px;
}
</style>
