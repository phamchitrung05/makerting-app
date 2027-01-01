<!--
  =====================================================================
  CHỨC NĂNG FILE: Form nhập yêu cầu thiết kế lập công thức đa phương án
  (`VisualExplorationFormCard`). Tự ẩn ô khách hàng nếu API trả 403 và
  tự sinh `case_id` ẩn cho mỗi yêu cầu mới.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: Danh mục thiết kế, tỷ lệ, mô hình, tìm và chọn khách,
  generateCaseId, chọn bảng màu, useVisualColorIntent và handleSubmit chờ xác nhận màu trước khi lập.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Danh mục, trạng thái lập → phát customerChange và submit.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, reactive, ref, shallowRef } from 'vue'
import { customerApi } from '@modules/Customer/resources/js/services/customerApi'
import { useVisualColorIntent } from '../../composables/useVisualColorIntent'
import { visualStyleV2Api } from '../../services/visualStyleV2Api'
import VisualExplorationPaletteSelect from './VisualExplorationPaletteSelect.vue'
import VisualColorIntentCard from '../visual-color/VisualColorIntentCard.vue'

const props = defineProps({
  briefColors: { type: Array, default: () => [] },
  colorRoleLabels: { type: Object, default: () => ({}) },
  designTypePresets: { type: Object, default: () => ({}) },
  imageModels: { type: Array, default: () => [] },
  aspectRatios: { type: Array, default: () => [] },
  planning: { type: Boolean, default: false },
})

const emit = defineEmits(['submit', 'customerChange'])
const STRATEGY_OPTIONS = [{ value: 'quick_3', label: '3 mẫu nhanh' }, { value: 'balanced_4', label: '4 mẫu chuẩn (nên dùng)' }, { value: 'wide_6', label: '6 mẫu mở rộng' }]

const DEFAULT_DESIGN_TYPES = [
  { title: 'Tem nhãn / Decal in (2D)', value: 'print_label' },
  { title: 'Logo thương hiệu (2D)', value: 'logo' },
  { title: 'In lụa ly nhựa / ly giấy', value: 'cup_screen_print' },
  { title: 'Minh họa / Nhân vật 2D', value: 'illustration' },
  { title: 'Bao bì / Menu / Hộp', value: 'packaging_menu' },
  { title: 'Chụp ảnh sản phẩm / Mockup', value: 'product_photo' },
]

const form = reactive({
  brief_text: '',
  design_type: 'print_label',
  brand_name: '',
  product_name: '',
  phone: '',
  width_mm: 40,
  height_mm: 70,
  strategy: 'balanced_4',
  aspect_ratio: null,
  image_model_id: null,
  color_palette_reference_id: null,
})

const colorIntent = useVisualColorIntent(() => form.brief_text, visualStyleV2Api.readColorIntent)
const { state: colorState } = colorIntent
const preparing = shallowRef(false)
const showAdvanced = shallowRef(false)
const selectedCustomer = ref(null)
const customerItems = ref([])
const loadingCustomers = shallowRef(false)
const customerForbidden = shallowRef(false)
let searchTimer = null
let searchController = null

const designTypeOptions = computed(() => {
  const entries = Object.entries(props.designTypePresets || {})

  return entries.length ? entries.map(([key, cfg]) => ({ title: cfg?.label || key, value: key })) : DEFAULT_DESIGN_TYPES
})

const aspectRatioOptions = computed(() => [
  { title: 'Tự chọn theo khổ in', value: null },
  ...(props.aspectRatios || []).map(i => (typeof i === 'string'
    ? { title: i, value: i }
    : { title: i?.label && i.label !== i.value ? `${i.value} — ${i.label}` : (i?.label || i?.value), value: i?.value ?? i?.id ?? null })).filter(i => Boolean(i.value)),
])

const imageModelOptions = computed(() => [
  { title: 'Mặc định hệ thống', value: null },
  ...(props.imageModels || []).map(i => ({ title: i?.label || i?.name || i?.title || i?.model_name || `#${i?.id ?? i?.value}`, value: i?.id ?? i?.value ?? null })).filter(i => i.value !== null && i.value !== undefined),
])

const mergedCustomerItems = computed(() => (selectedCustomer.value && !customerItems.value.some(i => Number(i.id) === Number(selectedCustomer.value.id))
  ? [selectedCustomer.value, ...customerItems.value]
  : customerItems.value))

/** Tạo nhãn hiển thị gồm tên và số điện thoại cho mỗi khách hàng. */
function formatCustomerTitle(c) {
  return c ? (c.phone ? `${c.name || c.brand_name || `Khách #${c.id}`} — ${c.phone}` : (c.name || c.brand_name || `Khách #${c.id}`)) : ''
}

/** Sinh mã phiên yêu cầu nội bộ `px-YYYYMMDD-<8 ký tự ngẫu nhiên>`. */
function generateCaseId() {
  const d = new Date()
  const ymd = [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('')

  return `px-${ymd}-${(Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2)).slice(0, 8)}`
}

/** Tìm khách hàng trên server; tự ẩn ô chọn nếu API trả 403. */
async function fetchCustomers(search = '') {
  if (customerForbidden.value)
    return
  searchController?.abort()

  const controller = new AbortController()

  searchController = controller
  loadingCustomers.value = true
  try {
    const params = search.trim() ? { itemsPerPage: 15, search: search.trim() } : { itemsPerPage: 15 }
    const data = await customerApi.list(params, { signal: controller.signal })
    if (searchController === controller)
      customerItems.value = Array.isArray(data?.items) ? data.items : []
  }
  catch (err) {
    if (err?.name !== 'AbortError' && err?.cause?.name !== 'AbortError' && (err?.status ?? err?.statusCode ?? err?.response?.status) === 403)
      customerForbidden.value = true
  }
  finally {
    if (searchController === controller)
      loadingCustomers.value = false
  }
}

/** Debounce 300ms khi gõ tìm khách hàng. */
function handleCustomerSearch(keyword) {
  const text = String(keyword ?? '')
  if (selectedCustomer.value && text === formatCustomerTitle(selectedCustomer.value))
    return
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => fetchCustomers(text), 300)
}

/** Cập nhật khách hàng đang chọn và phát ID lên component cha. */
function handleCustomerChange(customer) {
  selectedCustomer.value = customer || null
  emit('customerChange', customer?.id ?? null)
}

/** INPUT: Dữ liệu form. OUTPUT: Phát submit một lần sau khi chờ màu, bỏ qua lượt đã đổi câu. */
async function handleSubmit() {
  if (!form.brief_text.trim() || props.planning || preparing.value)
    return
  const pick = obj => Object.fromEntries(Object.entries(obj).filter(([, v]) => v !== '' && v !== null && v !== undefined))
  const brief = pick({ brand_name: form.brand_name.trim(), product_name: form.product_name.trim(), phone: form.phone.trim() })
  const w = Number(form.width_mm)
  const h = Number(form.height_mm)
  const printProfile = pick({ width_mm: Number.isFinite(w) && w > 0 ? w : null, height_mm: Number.isFinite(h) && h > 0 ? h : null })

  preparing.value = true

  const payload = await colorIntent.preparePayload(pick({
    case_id: generateCaseId(),
    brief_text: form.brief_text.trim(),
    design_type: form.design_type,
    customer_id: selectedCustomer.value?.id ?? null,
    strategy: form.strategy,
    aspect_ratio: form.aspect_ratio,
    image_model_id: form.image_model_id,
    color_palette_reference_id: form.color_palette_reference_id,
    brief: Object.keys(brief).length ? brief : null,
    print_profile: Object.keys(printProfile).length ? printProfile : null,
  }))

  preparing.value = false
  if (payload)
    emit('submit', payload)
}

onMounted(() => fetchCustomers(''))
onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  searchController?.abort()
})
</script>

<template>
  <VCard>
    <VCardItem
      prepend-icon="tabler-wand"
      title="Nhập yêu cầu thiết kế"
      subtitle="Lập nhiều phương án để chọn trước khi tạo ảnh"
    />
    <VDivider />
    <VCardText>
      <form
        class="d-flex flex-column gap-4"
        @submit.prevent="handleSubmit"
      >
        <AppTextarea
          v-model="form.brief_text"
          label="Yêu cầu của khách *"
          placeholder="VD: Tem trà xoài tươi mát, nền kem nhẹ, chữ thương hiệu nổi bật..."
          rows="3"
          auto-grow
          @blur="colorIntent.read()"
        />
        <VisualColorIntentCard
          :state="colorState"
          :colors="briefColors"
          :role-labels="colorRoleLabels"
          @read="colorIntent.read(true)"
          @edit="colorIntent.edit"
        />
        <VisualExplorationPaletteSelect
          v-model="form.color_palette_reference_id"
          :customer-colors="Boolean(colorState.intent?.roles?.length)"
        />
        <AppSelect
          v-model="form.design_type"
          :items="designTypeOptions"
          label="Loại ấn phẩm"
        />
        <AppAutocomplete
          v-if="!customerForbidden"
          :model-value="selectedCustomer"
          :items="mergedCustomerItems"
          :loading="loadingCustomers"
          :item-title="formatCustomerTitle"
          item-value="id"
          return-object
          no-filter
          clearable
          label="Khách hàng"
          placeholder="Tìm theo tên hoặc số điện thoại"
          @update:search="handleCustomerSearch"
          @update:model-value="handleCustomerChange"
        />
        <VRow dense>
          <VCol cols="6">
            <AppTextField
              v-model="form.brand_name"
              label="Tên thương hiệu"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model="form.product_name"
              label="Tên sản phẩm"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model="form.phone"
              label="Số điện thoại in trên tem"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.width_mm"
              type="number"
              min="1"
              label="Khổ rộng (mm)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.height_mm"
              type="number"
              min="1"
              label="Khổ cao (mm)"
            />
          </VCol>
        </VRow>
        <div>
          <VLabel class="text-body-2 mb-1">
            Số mẫu
          </VLabel>
          <div class="d-flex flex-wrap gap-1 pa-1 rounded border">
            <VBtn
              v-for="opt in STRATEGY_OPTIONS"
              :key="opt.value"
              type="button"
              size="small"
              class="flex-grow-1"
              :variant="form.strategy === opt.value ? 'flat' : 'text'"
              :color="form.strategy === opt.value ? 'primary' : 'secondary'"
              @click="form.strategy = opt.value"
            >
              {{ opt.label }}
            </VBtn>
          </div>
        </div>
        <div>
          <VBtn
            type="button"
            variant="text"
            color="secondary"
            size="small"
            :prepend-icon="showAdvanced ? 'tabler-chevron-up' : 'tabler-chevron-down'"
            @click="showAdvanced = !showAdvanced"
          >
            Tùy chọn thêm
          </VBtn>
          <VExpandTransition>
            <div v-show="showAdvanced">
              <AppSelect
                v-model="form.aspect_ratio"
                :items="aspectRatioOptions"
                label="Tỷ lệ ảnh"
                class="pt-3"
              />
              <AppSelect
                v-model="form.image_model_id"
                :items="imageModelOptions"
                label="Model tạo ảnh"
                class="pt-4"
              />
            </div>
          </VExpandTransition>
        </div>
        <VBtn
          type="submit"
          color="primary"
          variant="flat"
          block
          prepend-icon="tabler-sparkles"
          :loading="planning || preparing"
          :disabled="!form.brief_text.trim() || planning || preparing"
        >
          Lập công thức
        </VBtn>
        <div class="text-caption text-medium-emphasis text-center">
          Bước này chưa tốn phí tạo ảnh.
        </div>
      </form>
    </VCardText>
  </VCard>
</template>
