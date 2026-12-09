<!--
  =====================================================================
  CHỨC NĂNG FILE: Form dùng chung cho trang Tạo mới và Chỉnh sửa khách hàng.
  =====================================================================

  Tuân thủ bố cục chuẩn Vuexy 2 cột (8 / 4) khớp chính xác schema 8 cột
  của bảng `customers`:
  - Cột chính (`md="8"`): `name`, `phone`, `address`, `note`.
  - Cột phụ (`md="4"`): `is_active` (đang hoạt động / ngưng) và `last_order` (thời gian đơn hàng gần nhất).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - toLocalDateTimeString(iso): chuyển chuỗi ISO sang `YYYY-MM-DD HH:mm` cho picker.
  - hydrateFromInitial(data): đồng bộ dữ liệu ban đầu vào form ở chế độ Edit.
  - buildPayload(): chuẩn hóa payload snake_case gửi lên API Laravel.
  - handleSubmit(): kiểm tra validation phía client và emit `submit(payload)`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mode` ('create' | 'edit'), `initialData`, `saving`, `errors`.
  - OUTPUT: emit `submit(payload)`, `cancel()`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { reactive, ref, watch } from 'vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit', 'cancel'])

const formRef = ref(null)

const form = reactive({
  name: '',
  phone: '',
  address: '',
  note: '',
  is_active: true,
  last_order: '',
})

/**
 * CHỨC NĂNG: Chuyển timestamp ISO sang chuỗi `YYYY-MM-DD HH:mm` theo giờ local.
 * INPUT: iso (string|null). OUTPUT: string.
 */
function toLocalDateTimeString(iso) {
  if (!iso)
    return ''

  const date = new Date(iso)
  if (Number.isNaN(date.getTime()))
    return ''

  const pad = n => String(n).padStart(2, '0')

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/**
 * CHỨC NĂNG: Nạp dữ liệu ban đầu vào form khi mở trang Edit hoặc thay đổi bản ghi.
 * INPUT: data (Object|null). OUTPUT: void.
 */
function hydrateFromInitial(data) {
  if (!data)
    return

  form.name = data.name || ''
  form.phone = data.phone || ''
  form.address = data.address || ''
  form.note = data.note || ''
  form.is_active = data.is_active !== undefined ? Boolean(data.is_active) : true
  form.last_order = toLocalDateTimeString(data.last_order)
}

watch(
  () => props.initialData,
  val => hydrateFromInitial(val),
  { immediate: true },
)

/**
 * CHỨC NĂNG: Chuẩn hóa dữ liệu form thành payload gửi API.
 * INPUT: không. OUTPUT: Object.
 */
function buildPayload() {
  return {
    name: form.name.trim(),
    phone: form.phone.trim(),
    address: form.address.trim() || null,
    note: form.note.trim() || null,
    is_active: Boolean(form.is_active),
    last_order: form.last_order ? form.last_order.trim() : null,
  }
}

/**
 * CHỨC NĂNG: Kiểm tra validation phía client và phát `submit(payload)` lên trang cha.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleSubmit() {
  const result = await formRef.value?.validate()
  if (result && !result.valid)
    return

  emit('submit', buildPayload())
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
                md="7"
              >
                <AppTextField
                  v-model="form.name"
                  label="Tên khách hàng *"
                  placeholder="Nhập tên khách hàng (VD: ZL. Chị Lan - Bình Dương)"
                  maxlength="191"
                  :rules="[v => !!(v && v.trim()) || 'Vui lòng nhập tên khách hàng']"
                  :error-messages="props.errors.name"
                />
              </VCol>

              <VCol
                cols="12"
                md="5"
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
              placeholder="YYYY-MM-DD HH:mm"
              :config="{ enableTime: true, dateFormat: 'Y-m-d H:i', time_24hr: true }"
              clearable
              :error-messages="props.errors.last_order"
            />
          </VCardText>
        </VCard>

        <slot name="extra-right" />
      </VCol>
    </VRow>
  </VForm>
</template>
