<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog tạo nhanh Danh mục (`TaxonomyQuickCreateCategoryDialog`).
  =====================================================================
  Dùng khi nhấn nút `+` cạnh `<TaxonomyField type="category" scope="..." />`:
  - Tự động mặc định & khóa cứng phân vùng (`scope`) theo module đang mở.
  - Tạo xong tự emit `created` kèm danh mục mới để field cha tự chọn luôn.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import AppSelect from '@core/components/app-form-elements/AppSelect.vue'
import AppTextField from '@core/components/app-form-elements/AppTextField.vue'
import AppTextarea from '@core/components/app-form-elements/AppTextarea.vue'
import { getTaxonomyScopeLabel } from '../data/taxonomyStaticData'
import { taxonomyApi } from '../services/taxonomyApi'

const props = defineProps({
  scope: { type: String, default: '' },
  parentItems: { type: Array, default: () => [] },
})

const emit = defineEmits(['created'])
const open = defineModel('open', { type: Boolean, default: false })

defineOptions({ name: 'TaxonomyQuickCreateCategoryDialog' })

const snackbar = useSnackbar()
const formRef = ref(null)
const saving = ref(false)
const errors = ref({})

const form = reactive({
  name: '',
  parent_id: null,
  description: '',
  sort_order: 0,
})

const scopeLabel = computed(() => getTaxonomyScopeLabel(props.scope))

const parentSelectItems = computed(() => [
  { id: null, name: '— Danh mục gốc —' },
  ...(Array.isArray(props.parentItems) ? props.parentItems : []),
])

function resetForm() {
  form.name = ''
  form.parent_id = null
  form.description = ''
  form.sort_order = 0
  errors.value = {}
}

watch(open, isOpen => {
  if (isOpen)
    resetForm()
})

async function handleSave() {
  errors.value = {}
  const validation = await formRef.value?.validate()
  if (validation && validation.valid === false)
    return

  saving.value = true
  try {
    const created = await taxonomyApi.createCategory({
      name: String(form.name || '').trim(),
      parent_id: form.parent_id || null,
      scope: props.scope || null,
      description: String(form.description || '').trim() || null,
      sort_order: Number(form.sort_order || 0),
      status: 'active',
    })

    snackbar.success(`Đã tạo danh mục "${created?.name || form.name}"`)
    open.value = false
    emit('created', created)
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="open"
    max-width="520"
    scrollable
    :persistent="saving"
  >
    <AppDialogLayout
      title="Thêm nhanh danh mục"
      :close-disabled="saving"
      @close="open = false"
    >
      <VCardText>
        <VForm
          ref="formRef"
          @submit.prevent="handleSave"
        >
          <div class="d-flex align-center gap-2 mb-4">
            <span class="text-body-2 text-medium-emphasis">Phân vùng áp dụng:</span>
            <VChip
              size="small"
              color="info"
              variant="tonal"
              label
            >
              {{ scopeLabel }}
            </VChip>
          </div>

          <VRow>
            <VCol cols="12">
              <AppTextField
                v-model="form.name"
                label="Tên danh mục *"
                placeholder="Nhập tên danh mục mới..."
                autofocus
                :rules="[v => Boolean(String(v || '').trim()) || 'Vui lòng nhập tên danh mục']"
                :error-messages="errors.name"
              />
            </VCol>

            <VCol
              cols="12"
              sm="8"
            >
              <AppSelect
                v-model="form.parent_id"
                :items="parentSelectItems"
                item-title="name"
                item-value="id"
                label="Danh mục cha"
                :error-messages="errors.parent_id"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="form.sort_order"
                type="number"
                min="0"
                label="Thứ tự"
                :error-messages="errors.sort_order"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.description"
                label="Mô tả"
                rows="2"
                :error-messages="errors.description"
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
            @click="open = false"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-plus"
            :loading="saving"
            @click="handleSave"
          >
            Tạo danh mục
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
