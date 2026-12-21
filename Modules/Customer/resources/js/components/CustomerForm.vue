<!--
  =====================================================================
  CHỨC NĂNG FILE: Form dùng chung cho trang Tạo mới và Chỉnh sửa khách hàng.
  =====================================================================

  Tuân thủ bố cục chuẩn Vuexy 2 cột (8 / 4) khớp chính xác schema 8 cột
  của bảng `customers`:
  - Cột chính (`md="8"`): `name`, `phone`, `address`, `note`.
  - Cột phụ (`md="4"`): `is_active` (đang hoạt động / ngưng) và `last_order` (thời gian đơn hàng gần nhất).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - hydrateFromInitial(data): đồng bộ dữ liệu ban đầu vào form theo `site.date_format`.
  - buildPayload(avatarMediaId): chuẩn hóa payload snake_case (`last_order` dạng ISO `YYYY-MM-DD`) gửi API Laravel.
  - handleSubmit(): kiểm tra validation phía client, upload avatar (nếu có) và emit `submit(payload)`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mode` ('create' | 'edit'), `initialData`, `saving`, `errors`.
  - OUTPUT: emit `submit(payload)`, `cancel()`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onMounted, reactive, ref, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { customerApi } from '../services/customerApi'
import CustomerAvatarCard from './CustomerAvatarCard.vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit', 'cancel'])

const snackbar = useSnackbar()
const formRef = ref(null)
const pendingAvatarFile = ref(null)
const uploadingAvatar = ref(false)
const { dateFormat, flatpickrDateFormat, ensureSiteDateFormat, formatDate, toIsoDate } = useSiteDateFormat()

const form = reactive({
  name: '',
  brand_name: '',
  phone: '',
  address: '',
  note: '',
  is_active: true,
  last_order: '',
  avatar_media_id: null,
  avatar_url: '',
})

function hydrateFromInitial(data) {
  if (!data)
    return

  form.name = data.name || ''
  form.brand_name = data.brand_name || ''
  form.phone = data.phone || ''
  form.address = data.address || ''
  form.note = data.note || ''
  form.is_active = data.is_active !== undefined ? Boolean(data.is_active) : true
  form.last_order = formatDate(data.last_order, '')
  form.avatar_media_id = data.avatar_media_id ?? null
  form.avatar_url = data.avatar_url || ''
  pendingAvatarFile.value = null
}

watch(
  () => props.initialData,
  val => hydrateFromInitial(val),
  { immediate: true },
)

watch(dateFormat, () => {
  if (props.initialData?.last_order)
    form.last_order = formatDate(props.initialData.last_order, '')
})

onMounted(() => {
  ensureSiteDateFormat()
})

/**
 * CHỨC NĂNG: Chuẩn hóa dữ liệu form thành payload gửi API.
 * INPUT: avatarMediaId (number|null). OUTPUT: Object.
 */
function buildPayload(avatarMediaId) {
  return {
    name: form.name.trim(),
    brand_name: form.brand_name.trim() || null,
    phone: form.phone.trim(),
    address: form.address.trim() || null,
    note: form.note.trim() || null,
    is_active: Boolean(form.is_active),
    last_order: toIsoDate(form.last_order),
    avatar_media_id: avatarMediaId ?? null,
  }
}

/**
 * CHỨC NĂNG: Kiểm tra validation phía client, upload avatar mới (nếu có) và phát `submit(payload)`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleSubmit() {
  const result = await formRef.value?.validate()
  if (result && !result.valid)
    return

  let avatarMediaId = form.avatar_media_id ? Number(form.avatar_media_id) : null
  if (pendingAvatarFile.value) {
    uploadingAvatar.value = true
    try {
      const uploaded = await customerApi.uploadAvatar(pendingAvatarFile.value, form.name)

      avatarMediaId = uploaded?.id ? Number(uploaded.id) : null
      form.avatar_media_id = avatarMediaId
      form.avatar_url = uploaded?.conversions?.thumb || uploaded?.url || ''
      pendingAvatarFile.value = null
    } catch (error) {
      snackbar.error(firstErrorMessage(error))

      return
    } finally {
      uploadingAvatar.value = false
    }
  }

  emit('submit', buildPayload(avatarMediaId))
}

defineExpose({ submit: handleSubmit })
</script>

<template>
  <VForm
    ref="formRef"
    @submit.prevent="handleSubmit"
  >
    <VRow>
      <VCol
        cols="12"
        md="8"
      >
        <VCard
          title="Thông tin khách hàng"
          class="mb-6"
        >
          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.name"
                  label="Tên khách hàng *"
                  placeholder="Nhập tên người liên hệ (VD: Chị Thùy)"
                  maxlength="191"
                  :rules="[v => !!(v && v.trim()) || 'Vui lòng nhập tên khách hàng']"
                  :error-messages="props.errors.name"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.brand_name"
                  label="Thương hiệu / Tên quán"
                  placeholder="VD: Ship Coffee"
                  maxlength="191"
                  :error-messages="props.errors.brand_name"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.phone"
                  label="Số điện thoại"
                  placeholder="09xx xxx xxx"
                  maxlength="30"
                  :error-messages="props.errors.phone"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="form.address"
                  label="Địa chỉ"
                  placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành..."
                  persistent-placeholder
                  rows="2"
                  auto-grow
                  :error-messages="props.errors.address"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="form.note"
                  label="Ghi chú"
                  placeholder="Thông tin lưu ý về đơn hàng, sản phẩm quan tâm, sở thích..."
                  persistent-placeholder
                  rows="4"
                  auto-grow
                  :error-messages="props.errors.note"
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <slot name="extra-left" />
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <VCard
          title="Trạng thái & Đơn hàng"
          class="mb-6"
        >
          <VCardText class="d-flex flex-column gap-4">
            <div class="d-flex align-center justify-space-between">
              <div>
                <div class="text-body-1 font-weight-medium">
                  Trạng thái hoạt động
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ form.is_active ? 'Đang hoạt động' : 'Ngưng hoạt động' }}
                </div>
              </div>
              <VSwitch
                v-model="form.is_active"
                color="success"
                hide-details
              />
            </div>

            <AppDateTimePicker
              v-model="form.last_order"
              label="Đơn hàng gần nhất"
              :placeholder="dateFormat"
              :config="{ dateFormat: flatpickrDateFormat }"
              clearable
              :error-messages="props.errors.last_order"
            />
          </VCardText>
        </VCard>

        <CustomerAvatarCard
          v-model="form.avatar_media_id"
          v-model:pending-file="pendingAvatarFile"
          :preview-url="form.avatar_url"
          :error-message="props.errors.avatar_media_id"
          :disabled="props.saving || uploadingAvatar"
        />

        <slot name="extra-right" />
      </VCol>
    </VRow>
  </VForm>
</template>
