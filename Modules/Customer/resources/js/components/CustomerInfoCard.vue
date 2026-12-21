<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ nhập thông tin cơ bản khách hàng (Cột trái).
  =====================================================================

  Hiển thị 4 trường thông tin cốt lõi khớp bảng `customers`:
  `Tên khách hàng *`, `Số điện thoại`, `Địa chỉ` và `Ghi chú`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (bind hai chiều trực tiếp qua `defineModel('form')`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `errors` (422 từ API), model `form` (`defineModel('form')`).
  - OUTPUT: cập nhật trực tiếp model `form`.
  =====================================================================
-->
<script setup>
const props = defineProps({
  errors: { type: Object, default: () => ({}) },
})

const form = defineModel('form', { type: Object, required: true })
</script>

<template>
  <VCard
    title="Thông tin khách hàng"
    subtitle="Nhập tên, số điện thoại, địa chỉ và ghi chú chăm sóc khách hàng"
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
            prepend-inner-icon="tabler-user"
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
            prepend-inner-icon="tabler-building-store"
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
            prepend-inner-icon="tabler-phone"
            maxlength="30"
            :error-messages="props.errors.phone"
          />
        </VCol>

        <VCol cols="12">
          <AppTextarea
            v-model="form.address"
            label="Địa chỉ"
            placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành..."
            prepend-inner-icon="tabler-map-pin"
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
            prepend-inner-icon="tabler-notes"
            persistent-placeholder
            rows="4"
            maxlength="10000"
            auto-grow
            :error-messages="props.errors.note"
          />
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
