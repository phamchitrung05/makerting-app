<!--
  =====================================================================
  CHỨC NĂNG FILE: Form dùng chung cho trang Tạo mới và Chỉnh sửa khách hàng.
  =====================================================================

  Tuân thủ bố cục chuẩn Vuexy 2 cột (8 / 4):
  - Cột chính (`md="8"`): Thông tin định danh, liên hệ, địa chỉ và ghi chú tổng quan.
  - Cột phụ (`md="4"`): Trạng thái CRM, nguồn tiếp nhận, phân công phụ trách,
  ảnh đại diện (`MediaSlotField` slot `customer.avatar`) và phân loại (`TaxonomyField`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - hydrateFromInitial(): đồng bộ giá trị từ prop `initialData` khi ở chế độ Edit.
  - buildPayload(): chuẩn hóa payload snake_case gửi lên API Laravel.
  - handleSubmit(): validate form và emit `submit(payload)` lên view cha.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mode` ('create' | 'edit'), `initialData`, `options`, `saving`, `errors`.
  - OUTPUT: emit `submit(payload)` và `cancel()`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, watch } from 'vue'
import MediaSlotField from '@modules/Media/resources/js/components/MediaSlotField.vue'
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  options: { type: Object, default: () => ({}) },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit', 'cancel'])

const formRef = ref(null)

const form = reactive({
  code: '',
  customer_type: 'individual',
  name: '',
  company_name: '',
  tax_code: '',
  phone: '',
  email: '',
  address: '',
  city: '',
  source: 'direct',
  status: 'lead',
  gender: null,
  birthday: '',
  assigned_user_id: null,
  channel_group_id: null,
  avatar_media_id: null,
  category_ids: [],
  tag_ids: [],
  notes: '',
})

const isBusiness = computed(() => form.customer_type === 'business')

const customerTypeItems = computed(() =>
  (props.options?.customer_types || [
    { value: 'individual', label: 'Cá nhân' },
    { value: 'business', label: 'Doanh nghiệp' },
  ]).map(item => ({ title: item.label, value: item.value })),
)

const statusItems = computed(() =>
  (props.options?.statuses || [
    { value: 'lead', label: 'Tiềm năng' },
    { value: 'active', label: 'Đang giao dịch' },
    { value: 'vip', label: 'Khách hàng VIP' },
    { value: 'inactive', label: 'Ngừng theo dõi' },
  ]).map(item => ({ title: item.label, value: item.value })),
)

const sourceItems = computed(() =>
  (props.options?.sources || [
    { value: 'direct', label: 'Trực tiếp' },
    { value: 'facebook', label: 'Facebook' },
    { value: 'zalo', label: 'Zalo OA' },
    { value: 'website', label: 'Website' },
    { value: 'referral', label: 'Giới thiệu' },
    { value: 'other', label: 'Khác' },
  ]).map(item => ({ title: item.label, value: item.value })),
)

const genderItems = [
  { title: 'Nam', value: 'male' },
  { title: 'Nữ', value: 'female' },
  { title: 'Khác', value: 'other' },
]

const userItems = computed(() =>
  (props.options?.users || []).map(u => ({
    title: `${u.name} (${u.email})`,
    value: u.id,
  })),
)

const channelGroupItems = computed(() =>
  (props.options?.channel_groups || []).map(g => ({
    title: g.name,
    value: g.id,
  })),
)

/**
 * CHỨC NĂNG: Nạp dữ liệu ban đầu vào form khi mở trang Edit hoặc thay đổi bản ghi.
 * INPUT: data (Object|null). OUTPUT: void.
 */
function hydrateFromInitial(data) {
  if (!data)
    return

  form.code = data.code || ''
  form.customer_type = data.customer_type || 'individual'
  form.name = data.name || ''
  form.company_name = data.company_name || ''
  form.tax_code = data.tax_code || ''
  form.phone = data.phone || ''
  form.email = data.email || ''
  form.address = data.address || ''
  form.city = data.city || ''
  form.source = data.source || 'direct'
  form.status = data.status || 'lead'
  form.gender = data.gender || null
  form.birthday = data.birthday || ''
  form.assigned_user_id = data.assigned_user_id ?? null
  form.channel_group_id = data.channel_group_id ?? null
  form.avatar_media_id = data.avatar_media_id ?? null
  form.category_ids = Array.isArray(data.categories) ? data.categories.map(c => c.id) : []
  form.tag_ids = Array.isArray(data.tags) ? data.tags.map(t => t.id) : []
  form.notes = data.notes || ''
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
  const payload = {
    customer_type: form.customer_type,
    name: form.name.trim(),
    company_name: form.company_name.trim() || null,
    tax_code: form.tax_code.trim() || null,
    phone: form.phone.trim() || null,
    email: form.email.trim() || null,
    address: form.address.trim() || null,
    city: form.city.trim() || null,
    source: form.source,
    status: form.status,
    gender: form.gender || null,
    birthday: form.birthday || null,
    assigned_user_id: form.assigned_user_id || null,
    channel_group_id: form.channel_group_id || null,
    avatar_media_id: form.avatar_media_id || null,
    category_ids: form.category_ids,
    tag_ids: form.tag_ids,
    notes: form.notes.trim() || null,
  }

  if (form.code.trim())
    payload.code = form.code.trim().toUpperCase()

  return payload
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
                md="6"
              >
                <AppSelect
                  v-model="form.customer_type"
                  label="Loại khách hàng"
                  :items="customerTypeItems"
                  :error-messages="props.errors.customer_type"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.code"
                  label="Mã khách hàng"
                  placeholder="Để trống để hệ thống tự sinh (VD: KH-000001)"
                  :error-messages="props.errors.code"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.name"
                  label="Tên khách hàng / Người đại diện *"
                  placeholder="Nhập họ tên khách hàng"
                  :rules="[v => !!(v && v.trim()) || 'Vui lòng nhập tên khách hàng']"
                  :error-messages="props.errors.name"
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
                  :error-messages="props.errors.phone"
                />
              </VCol>

              <VCol
                cols="12"
                md="6"
              >
                <AppTextField
                  v-model="form.email"
                  label="Email"
                  placeholder="khachhang@example.com"
                  :error-messages="props.errors.email"
                />
              </VCol>

              <VCol
                cols="12"
                md="3"
              >
                <AppSelect
                  v-model="form.gender"
                  label="Giới tính"
                  :items="genderItems"
                  clearable
                  :error-messages="props.errors.gender"
                />
              </VCol>

              <VCol
                cols="12"
                md="3"
              >
                <AppDateTimePicker
                  v-model="form.birthday"
                  label="Ngày sinh"
                  placeholder="YYYY-MM-DD"
                  clearable
                  :error-messages="props.errors.birthday"
                />
              </VCol>

              <VCol
                v-if="isBusiness"
                cols="12"
                md="8"
              >
                <AppTextField
                  v-model="form.company_name"
                  label="Tên công ty / Doanh nghiệp"
                  placeholder="Công ty TNHH..."
                  :error-messages="props.errors.company_name"
                />
              </VCol>

              <VCol
                v-if="isBusiness"
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="form.tax_code"
                  label="Mã số thuế"
                  placeholder="010xxxxxxx"
                  :error-messages="props.errors.tax_code"
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <VCard
          title="Địa chỉ & Ghi chú"
          class="mb-6"
        >
          <VCardText>
            <VRow>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="form.city"
                  label="Tỉnh / Thành phố"
                  placeholder="TP. Hồ Chí Minh, Hà Nội..."
                  :error-messages="props.errors.city"
                />
              </VCol>

              <VCol
                cols="12"
                md="8"
              >
                <AppTextField
                  v-model="form.address"
                  label="Địa chỉ chi tiết"
                  placeholder="Số nhà, đường, phường/xã, quận/huyện..."
                  :error-messages="props.errors.address"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="form.notes"
                  label="Ghi chú tổng quan"
                  placeholder="Thông tin lưu ý chung về sở thích, nhu cầu sản phẩm, chiết khấu..."
                  rows="4"
                  auto-grow
                  :error-messages="props.errors.notes"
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
          title="Trạng thái & Phân công"
          class="mb-6"
        >
          <VCardText class="d-flex flex-column gap-4">
            <AppSelect
              v-model="form.status"
              label="Trạng thái CRM"
              :items="statusItems"
              :error-messages="props.errors.status"
            />

            <AppSelect
              v-model="form.source"
              label="Nguồn tiếp nhận"
              :items="sourceItems"
              :error-messages="props.errors.source"
            />

            <AppSelect
              v-model="form.assigned_user_id"
              label="Nhân viên phụ trách"
              :items="userItems"
              clearable
              placeholder="Chọn nhân viên phụ trách"
              :error-messages="props.errors.assigned_user_id"
            />

            <AppSelect
              v-model="form.channel_group_id"
              label="Nhóm kênh / Ngách"
              :items="channelGroupItems"
              clearable
              placeholder="Chọn nhóm kênh"
              :error-messages="props.errors.channel_group_id"
            />
          </VCardText>
        </VCard>

        <VCard
          title="Ảnh đại diện & Phân loại"
          class="mb-6"
        >
          <VCardText class="d-flex flex-column gap-4">
            <MediaSlotField
              v-model="form.avatar_media_id"
              v-bind="{ slot: 'customer.avatar' }"
              label="Ảnh đại diện khách hàng"
              :channel-group-id="form.channel_group_id"
            />

            <TaxonomyField
              v-model="form.category_ids"
              type="category"
              scope="customer"
              label="Nhóm khách hàng (Danh mục)"
            />

            <TaxonomyField
              v-model="form.tag_ids"
              type="tag"
              scope="customer"
              label="Thẻ phân loại (Tags)"
            />
          </VCardText>
        </VCard>

        <slot name="extra-right" />
      </VCol>
    </VRow>
  </VForm>
</template>
