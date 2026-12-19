<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Tạo mới / Chỉnh sửa Loại hình Dịch vụ (`ProductServiceFormDialog`).
  =====================================================================

  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`), `useId()`, `VForm`,
  `@after-leave` và cập nhật dữ liệu tập trung qua `useProductServiceStore`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - isEdit: xác định chế độ chỉnh sửa hay tạo mới theo `props.service`.
  - hydrateForm(): đồng bộ form theo bản ghi cần sửa hoặc reset trắng.
  - requestClose(): đóng dialog an toàn khi không đang lưu.
  - resetAfterLeave(): xóa lỗi validation và dọn state sau khi đóng hoàn toàn.
  - handleSubmit(): kiểm tra form và gọi `store.createService` / `store.updateService`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `open`, prop `service`.
  - OUTPUT: Emit `saved`, `categoryCreated` và phản hồi snackbar.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'
import { useProductServiceStore } from '../../stores/productService'

const props = defineProps({
  service: { type: Object, default: null },
})

const emit = defineEmits(['saved', 'categoryCreated'])
const open = defineModel('open', { type: Boolean, default: false })

defineOptions({ name: 'ProductServiceFormDialog' })

const snackbar = useSnackbar()
const store = useProductServiceStore()
const formRef = ref(null)
const formId = useId()
const formErrors = ref({})

const form = reactive({
  name: '',
  price: 0,
  category_ids: [],
  sort_order: 0,
  is_active: true,
})

const isEdit = computed(() => Boolean(props.service?.id))

/**
 * CHỨC NĂNG: Đồng bộ dữ liệu form từ `target` hoặc khởi tạo mặc định.
 * INPUT: ?Object target. OUTPUT: void.
 */
function hydrateForm(target = props.service) {
  formErrors.value = {}
  if (target?.id) {
    form.name = target.name || ''
    form.price = Number(target.price ?? 0)
    form.category_ids = Array.isArray(target.category_ids) ? target.category_ids.map(Number) : []
    form.sort_order = Number(target.sort_order ?? 0)
    form.is_active = target.is_active !== false
  } else {
    form.name = ''
    form.price = 0
    form.category_ids = []
    form.sort_order = 0
    form.is_active = true
  }
}

/**
 * CHỨC NĂNG: Đóng dialog an toàn khi không ở trạng thái đang lưu.
 * INPUT: không. OUTPUT: void.
 */
function requestClose() {
  if (!store.saving)
    open.value = false
}

/**
 * CHỨC NĂNG: Dọn dữ liệu form và lỗi validation sau khi dialog đóng hoàn toàn.
 * INPUT: không. OUTPUT: void.
 */
function resetAfterLeave() {
  if (open.value)
    return

  hydrateForm(null)
  formRef.value?.resetValidation()
}

watch(
  () => [open.value, props.service?.id],
  ([isOpen]) => {
    if (isOpen)
      hydrateForm(props.service)
  },
  { immediate: true },
)

/**
 * CHỨC NĂNG: Validate và gọi API tạo mới / cập nhật loại hình dịch vụ.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleSubmit() {
  formErrors.value = {}

  const validation = await formRef.value?.validate()
  if (validation && validation.valid === false)
    return

  const payload = {
    name: String(form.name || '').trim(),
    price: Math.max(0, Number(form.price || 0)),
    category_ids: (form.category_ids || []).map(Number).filter(id => id > 0),
    sort_order: Math.max(0, Number(form.sort_order || 0)),
    is_active: Boolean(form.is_active),
  }

  try {
    if (isEdit.value) {
      await store.updateService(props.service.id, payload)
      snackbar.success('Đã cập nhật loại hình dịch vụ')
    } else {
      await store.createService(payload)
      snackbar.success('Đã thêm loại hình dịch vụ mới')
    }

    open.value = false
    emit('saved')
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}
</script>

<template>
  <VDialog
    v-model="open"
    max-width="640"
    scrollable
    :persistent="store.saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :close-label="isEdit ? 'Đóng hộp thoại chỉnh sửa dịch vụ' : 'Đóng hộp thoại thêm loại hình dịch vụ'"
      :close-disabled="store.saving"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                :icon="isEdit ? 'tabler-edit' : 'tabler-tools'"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle class="text-h5 font-weight-semibold">
            {{ isEdit ? 'Chỉnh sửa loại hình dịch vụ' : 'Thêm loại hình dịch vụ' }}
          </VCardTitle>
          <VCardSubtitle>
            Dịch vụ sẽ tự động lọc theo danh mục sản phẩm khi tạo đơn hàng
          </VCardSubtitle>
        </VCardItem>
      </template>

      <VCardText>
        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="form.name"
                label="Tên dịch vụ *"
                placeholder="Ví dụ: In ly 1 màu, In lụa túi giấy..."
                maxlength="191"
                :rules="[v => Boolean(String(v || '').trim()) || 'Vui lòng nhập tên dịch vụ']"
                :error-messages="formErrors.name"
                :disabled="store.saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="7"
            >
              <AppTextField
                v-model.number="form.price"
                type="number"
                min="0"
                step="10"
                suffix="đ"
                label="Tiền dịch vụ (VNĐ / sản phẩm) *"
                placeholder="Ví dụ: 170"
                hint="Tổng tiền dịch vụ = Tiền dịch vụ × Số lượng sản phẩm"
                persistent-hint
                :rules="[v => v !== '' && v !== null && !Number.isNaN(Number(v)) && Number(v) >= 0 || 'Tiền dịch vụ phải từ 0 trở lên']"
                :error-messages="formErrors.price"
                :disabled="store.saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="5"
            >
              <AppTextField
                v-model.number="form.sort_order"
                type="number"
                min="0"
                step="1"
                label="Thứ tự hiển thị"
                hint="Số nhỏ hiển thị trước"
                persistent-hint
                :rules="[v => v === '' || v === null || (!Number.isNaN(Number(v)) && Number(v) >= 0) || 'Thứ tự không được âm']"
                :error-messages="formErrors.sort_order"
                :disabled="store.saving"
              />
            </VCol>

            <VCol cols="12">
              <TaxonomyField
                v-model="form.category_ids"
                type="category"
                scope="product"
                label="Danh mục áp dụng *"
                :rules="[v => (Array.isArray(v) && v.length > 0) || 'Vui lòng chọn ít nhất 1 danh mục áp dụng']"
                :error-messages="formErrors.category_ids"
                :disabled="store.saving"
                @created="emit('categoryCreated')"
              />
            </VCol>

            <VCol cols="12">
              <VSwitch
                v-model="form.is_active"
                color="success"
                inset
                label="Đang áp dụng (hiển thị khi lên đơn hàng)"
                hide-details
                :disabled="store.saving"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end w-100">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="store.saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            color="primary"
            variant="flat"
            :prepend-icon="isEdit ? 'tabler-device-floppy' : 'tabler-plus'"
            :loading="store.saving"
          >
            {{ isEdit ? 'Lưu thay đổi' : 'Tạo dịch vụ' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
