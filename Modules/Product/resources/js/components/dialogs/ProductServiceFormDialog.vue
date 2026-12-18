<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Tạo mới / Chỉnh sửa Loại hình Dịch vụ (`ProductServiceFormDialog`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, watch } from 'vue'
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
const formErrors = ref({})

const form = reactive({
  name: '',
  price: 0,
  category_ids: [],
  sort_order: 0,
  is_active: true,
})

const isEdit = computed(() => Boolean(props.service?.id))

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

watch(open, isOpen => {
  if (isOpen)
    resetForm()
})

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
    persistent
  >
    <VCard>
      <VCardItem>
        <VCardTitle>{{ isEdit ? 'Chỉnh sửa dịch vụ' : 'Thêm loại hình dịch vụ' }}</VCardTitle>
        <VCardSubtitle>
          Dịch vụ sẽ tự động lọc theo danh mục sản phẩm khi tạo đơn hàng
        </VCardSubtitle>
        <template #append>
          <VBtn
            icon="tabler-x"
            size="small"
            variant="text"
            @click="open = false"
          />
        </template>
      </VCardItem>

      <VDivider />

      <VForm
        ref="formRef"
        @submit.prevent="handleSubmit"
      >
        <VCardText class="d-flex flex-column gap-4">
          <AppTextField
            v-model="form.name"
            label="Tên dịch vụ *"
            placeholder="Ví dụ: In ly 1 màu, In lụa túi giấy..."
            :rules="[v => Boolean(String(v || '').trim()) || 'Vui lòng nhập tên dịch vụ']"
            :error-messages="formErrors.name"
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
          />

          <TaxonomyField
            v-model="form.category_ids"
            type="category"
            scope="product"
            label="Danh mục áp dụng *"
            :rules="[v => (Array.isArray(v) && v.length > 0) || 'Vui lòng chọn ít nhất 1 danh mục áp dụng']"
            :error-messages="formErrors.category_ids"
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
              />
            </VCol>
          </VRow>
        </VCardText>

        <VDivider />

        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="store.saving"
            @click="open = false"
          >
            Hủy bỏ
          </VBtn>
          <VBtn
            type="submit"
            color="primary"
            variant="flat"
            prepend-icon="tabler-device-floppy"
            :loading="store.saving"
          >
            {{ isEdit ? 'Lưu cập nhật' : 'Tạo dịch vụ' }}
          </VBtn>
        </VCardActions>
      </VForm>
    </VCard>
  </VDialog>
</template>
