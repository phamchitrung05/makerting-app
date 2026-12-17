<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab quản lý danh mục Tài xế / Nhà xe (`ShippingDriversDirectoryTab`).
  =====================================================================

  Hỗ trợ tìm nhanh theo tên, SĐT, chỉnh sửa thông tin tài xế,
  bật/tắt hoạt động hoặc xóa mềm mà vẫn bảo toàn snapshot ở đơn & phiếu cũ.
  (Chỉ tạo tài xế mới qua nút tạo nhanh trên Đơn hàng.)

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Danh sách `store.drivers` và `store.methods`.
  - OUTPUT: Đồng bộ cập nhật / bật tắt / xóa tài xế qua `useShippingStore`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { useShippingStore } from '../../stores/shipping'

defineOptions({ name: 'ShippingDriversDirectoryTab' })

const snackbar = useSnackbar()
const store = useShippingStore()

const formRef = ref(null)
const saving = shallowRef(false)
const editingId = shallowRef(null)
const searchKeyword = shallowRef('')
const errors = ref({})

const form = reactive({
  shipping_method_id: null,
  name: '',
  phone: '',
  note: '',
  is_active: true,
})

const filteredDrivers = computed(() => {
  const clean = searchKeyword.value.trim().toLowerCase()
  if (!clean)
    return store.drivers

  return store.drivers.filter(d => (
    `${d.name || ''} ${d.phone || ''}`
      .toLowerCase()
      .includes(clean)
  ))
})

function resetForm() {
  editingId.value = null
  form.shipping_method_id = null
  form.name = ''
  form.phone = ''
  form.note = ''
  form.is_active = true
  errors.value = {}
}

function startEdit(item) {
  editingId.value = Number(item.id)
  form.shipping_method_id = item.shipping_method_id ? Number(item.shipping_method_id) : null
  form.name = item.name || ''
  form.phone = item.phone || ''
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
    shipping_method_id: form.shipping_method_id || null,
    name: form.name.trim(),
    phone: form.phone.trim(),
    note: form.note.trim() || null,
    is_active: Boolean(form.is_active),
  }

  try {
    await store.updateDriver(editingId.value, payload)
    snackbar.success('Đã cập nhật thông tin tài xế')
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
    await store.updateDriver(item.id, { is_active: !item.is_active })
    snackbar.success(!item.is_active ? `Đã kích hoạt "${item.name}"` : `Đã tạm ẩn "${item.name}"`)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

async function handleDelete(item) {
  try {
    await store.deleteDriver(item.id)
    if (editingId.value === Number(item.id))
      resetForm()
    snackbar.success(`Đã xóa tài xế "${item.name}"`)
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
            Chỉnh sửa hồ sơ tài xế / nhà xe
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
              sm="6"
              md="4"
            >
              <AppTextField
                v-model="form.name"
                label="Tên tài xế / Nhà xe"
                placeholder="VD: Anh Ba"
                :rules="[v => !!String(v || '').trim() || 'Nhập tên tài xế']"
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
                v-model="form.phone"
                label="Số điện thoại"
                placeholder="0909..."
                :rules="[v => !!String(v || '').trim() || 'Nhập SĐT']"
                :error-messages="errors.phone"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="3"
            >
              <AppSelect
                v-model="form.shipping_method_id"
                label="Phương thức thường chạy"
                :items="store.methods"
                item-title="name"
                item-value="id"
                clearable
                :error-messages="errors.shipping_method_id"
                :disabled="saving"
              />
            </VCol>

            <VCol
              cols="12"
              md="2"
              class="d-flex align-end pb-1"
            >
              <VBtn
                type="submit"
                variant="flat"
                color="primary"
                size="small"
                block
                :loading="saving"
              >
                Cập nhật
              </VBtn>
            </VCol>
          </VRow>
        </VForm>
      </VCardText>
    </VCard>

    <div class="mb-3">
      <AppTextField
        v-model="searchKeyword"
        placeholder="Tìm theo tên tài xế, SĐT..."
        prepend-inner-icon="tabler-search"
        clearable
      />
    </div>

    <VTable density="comfortable">
      <thead>
        <tr>
          <th>Tên tài xế / Nhà xe</th>
          <th>Số điện thoại</th>
          <th>Phương thức gắn</th>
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
          v-for="item in filteredDrivers"
          :key="item.id"
        >
          <td class="font-weight-medium">
            {{ item.name }}
          </td>
          <td>{{ item.phone }}</td>
          <td class="text-caption">
            {{ item.shipping_method_name || 'Dùng chung' }}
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
            <IconBtn
              size="small"
              color="error"
              @click="handleDelete(item)"
            >
              <VIcon
                icon="tabler-trash"
                size="18"
              />
            </IconBtn>
          </td>
        </tr>
        <tr v-if="!filteredDrivers.length">
          <td
            colspan="5"
            class="text-center py-6 text-medium-emphasis"
          >
            Không có tài xế / nhà xe phù hợp.
          </td>
        </tr>
      </tbody>
    </VTable>
  </div>
</template>
