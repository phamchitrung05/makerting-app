<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Tạo mới / Chỉnh sửa Loại hình Dịch vụ (`ProductServiceFormDialog`).
  =====================================================================

  Dùng `AppDialogLayout` chuẩn 3 vùng (header / body / footer) để tạo mới
  hoặc cập nhật loại hình dịch vụ sản phẩm theo danh mục áp dụng.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - isEdit: xác định chế độ chỉnh sửa hay tạo mới theo `props.service`.
  - resetForm(): đồng bộ form theo bản ghi cần sửa hoặc reset trắng.
  - requestClose(): đóng dialog an toàn khi không đang lưu.
  - resetAfterLeave(): xóa lỗi validation sau khi dialog đóng hoàn toàn.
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

defineOptions({ name: 'ProductServiceFormDialog' })

const props = defineProps({
  service: { type: Object, default: null },
})

const emit = defineEmits(['saved', 'categoryCreated'])
const open = defineModel('open', { type: Boolean, default: false })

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
 * CHỨC NĂNG: Đồng bộ dữ liệu form từ `props.service` hoặc khởi tạo mặc định.
 * INPUT: không. OUTPUT: void.
 */
function resetForm() {
  formErrors.value = {}
  const target = props.service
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
 * CHỨC NĂNG: Reset trạng thái lỗi sau khi dialog đóng hoàn toàn.
 * INPUT: không. OUTPUT: void.
 */
function resetAfterLeave() {
  if (open.value)
    return

  formErrors.value = {}
}

watch(open, isOpen => {
  if (isOpen)
    resetForm()
})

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
    max-width="540"
    scrollable
    :persistent="store.saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="isEdit ? 'Chỉnh sửa dịch vụ' : 'Thêm loại hình dịch vụ'"
      subtitle="Dịch vụ sẽ tự động lọc theo danh mục sản phẩm khi tạo đơn hàng"
      :close-disabled="store.saving"
      @close="requestClose"
    >
      <VCardText>
        <VForm
          :id="formId"
          ref="formRef"
          class="d-flex flex-column gap-4"
          @submit.prevent="handleSubmit"
        >
          <AppTextField
            v-model="form.name"
            label="Tên dịch vụ *"
            placeholder="Ví dụ: In ly 1 màu, In lụa túi giấy..."
            :rules="[v => Boolean(String(v || '').trim()) || 'Vui lòng nhập tên dịch vụ']"
            :error-messages="formErrors.name"
            :disabled="store.saving"
          />

          <AppTextField
            v-model.number="form.price"
            type="number"
            min="0"
            step="10"
            label="Tiền dịch vụ (VNĐ / sản phẩm) *"
            placeholder="Ví dụ: 170"
            hint="Tổng tiền dịch vụ = Tiền dịch vụ × Số lượng sản phẩm trên đơn hàng"
            persistent-hint
            :rules="[v => Number(v) >= 0 || 'Tiền dịch vụ không được âm']"
            :error-messages="formErrors.price"
            :disabled="store.saving"
          />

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

          <VRow>
            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model.number="form.sort_order"
                type="number"
                min="0"
                step="1"
                label="Thứ tự hiển thị"
                :error-messages="formErrors.sort_order"
                :disabled="store.saving"
              />
            </VCol>
            <VCol
              cols="12"
              sm="6"
              class="d-flex align-center"
            >
              <VSwitch
                v-model="form.is_active"
                color="success"
                label="Đang áp dụng"
                hide-details
                :disabled="store.saving"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <template #footer>
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="store.saving"
          @click="requestClose"
        >
          Hủy bỏ
        </VBtn>
        <VBtn
          type="submit"
          :form="formId"
          color="primary"
          variant="flat"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
        >
          {{ isEdit ? 'Lưu cập nhật' : 'Tạo dịch vụ' }}
        </VBtn>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
