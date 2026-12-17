<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab xem & cấu hình 4 Phương thức vận chuyển cố định (`ShippingMethodsDirectoryTab`).
  =====================================================================

  Hiển thị 4 phương thức nền (`express`, `local_courier`, `freight`, `pickup`);
  chỉ cho phép chỉnh sửa tên hiển thị, cước gợi ý, bật/tắt gán tài xế hoặc
  trạng thái hiển thị — không cho tạo thêm hay xóa phương thức mới.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Danh sách `store.methods`.
  - OUTPUT: Cập nhật cấu hình phương thức qua `useShippingStore.updateMethod()`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { reactive, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { formatShippingMoney } from '../../data/shippingStaticData'
import { useShippingStore } from '../../stores/shipping'

defineOptions({ name: 'ShippingMethodsDirectoryTab' })

const snackbar = useSnackbar()
const store = useShippingStore()

const formRef = ref(null)
const saving = shallowRef(false)
const editingId = shallowRef(null)
const errors = ref({})

const form = reactive({
  name: '',
  default_fee: 0,
  requires_driver: true,
  note: '',
  is_active: true,
})

function resetForm() {
  editingId.value = null
  form.name = ''
  form.default_fee = 0
  form.requires_driver = true
  form.note = ''
  form.is_active = true
  errors.value = {}
}

function startEdit(item) {
  editingId.value = Number(item.id)
  form.name = item.name || ''
  form.default_fee = Number(item.default_fee || 0)
  form.requires_driver = Boolean(item.requires_driver)
  form.note = item.note || ''
  form.is_active = item.is_active !== false
  errors.value = {}
}

async function handleSave() {
  if (!editingId.value)
    return

  const validResult = await formRef.value?.validate()
  if (validResult && !validResult.valid)
    return

  errors.value = {}
  saving.value = true

  const payload = {
    name: form.name.trim(),
    default_fee: Math.max(0, Number(form.default_fee) || 0),
    requires_driver: Boolean(form.requires_driver),
    note: form.note.trim() || null,
    is_active: Boolean(form.is_active),
  }

  try {
    await store.updateMethod(editingId.value, payload)
    snackbar.success('Đã cập nhật phương thức vận chuyển')
    resetForm()
  } catch (error) {
    errors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    saving.value = false
  }
}

async function toggleActive(item) {
  try {
    await store.updateMethod(item.id, { is_active: !item.is_active })
    snackbar.success(!item.is_active ? `Đã kích hoạt "${item.name}"` : `Đã tạm ẩn "${item.name}"`)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}
</script>

<template>
  <div>
    <VCard
      v-if="editingId"
      variant="outlined"
      class="mb-4"
    >
      <VCardText>
        <div class="d-flex align-center justify-space-between mb-3">
          <span class="text-subtitle-2 font-weight-semibold">
            Chỉnh sửa cấu hình phương thức vận chuyển
          </span>
          <VBtn
            size="x-small"
            variant="text"
            color="secondary"
            @click="resetForm"
          >
            Hủy sửa
          </VBtn>
        </div>

        <VForm
          ref="formRef"
          @submit.prevent="handleSave"
        >
          <VRow dense>
            <VCol
              cols="12"
              md="5"
            >
              <AppTextField
                v-model="form.name"
                label="Tên hiển thị"
                placeholder="VD: Chành xe / Xe tải"
                :rules="[v => !!String(v || '').trim() || 'Nhập tên phương thức']"
                :error-messages="errors.name"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="3"
            >
              <AppTextField
                v-model="form.default_fee"
                type="number"
                min="0"
                label="Cước gợi ý"
                :error-messages="errors.default_fee"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
              class="d-flex align-end gap-2 pb-1"
            >
              <VSwitch
                v-model="form.requires_driver"
                label="Gán tài xế"
                color="primary"
                hide-details
                density="compact"
                :disabled="saving"
              />
              <VBtn
                type="submit"
                variant="flat"
                color="primary"
                size="small"
                :loading="saving"
                class="ms-auto"
              >
                Cập nhật
              </VBtn>
            </VCol>
          </VRow>
        </VForm>
      </VCardText>
    </VCard>

    <VTable density="comfortable">
      <thead>
        <tr>
          <th>Tên phương thức</th>
          <th>Mã</th>
          <th>Nhóm</th>
          <th class="text-end">
            Cước gợi ý
          </th>
          <th class="text-center">
            Gán tài xế
          </th>
          <th class="text-center">
            Hiển thị
          </th>
          <th class="text-end">
            Thao tác
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="item in store.methods"
          :key="item.id"
        >
          <td class="font-weight-medium">
            <VIcon
              :icon="item.icon || 'tabler-truck'"
              size="16"
              class="me-1"
              :color="item.color || 'primary'"
            />
            {{ item.name }}
          </td>
          <td class="text-caption text-medium-emphasis">
            {{ item.code }}
          </td>
          <td class="text-caption">
            {{ item.group_label }}
          </td>
          <td class="text-end">
            {{ formatShippingMoney(item.default_fee) }}
          </td>
          <td class="text-center">
            <VChip
              size="x-small"
              :color="item.requires_driver ? 'info' : 'secondary'"
              variant="tonal"
              label
            >
              {{ item.requires_driver ? 'Có' : 'Không' }}
            </VChip>
          </td>
          <td class="text-center">
            <VSwitch
              :model-value="Boolean(item.is_active)"
              color="success"
              hide-details
              density="compact"
              class="d-inline-flex"
              @update:model-value="toggleActive(item)"
            />
          </td>
          <td class="text-end">
            <IconBtn
              size="small"
              color="primary"
              @click="startEdit(item)"
            >
              <VIcon
                icon="tabler-edit"
                size="18"
              />
            </IconBtn>
          </td>
        </tr>
        <tr v-if="!store.methods.length">
          <td
            colspan="7"
            class="text-center py-6 text-medium-emphasis"
          >
            Chưa có phương thức vận chuyển nào.
          </td>
        </tr>
      </tbody>
    </VTable>
  </div>
</template>
