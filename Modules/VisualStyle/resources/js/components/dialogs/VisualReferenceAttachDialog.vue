<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog gắn ảnh tham chiếu & chọn vai trò học, nguồn ảnh,
  mã họ ảnh chống nhân trọng số cho Visual Style V2.
  =====================================================================
-->
<script setup>
defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  form: {
    type: Object,
    required: true,
  },
  roleOptions: {
    type: Array,
    default: () => [],
  },
  sourceOptions: {
    type: Array,
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'confirm'])
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="520"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard title="Gắn ảnh tham chiếu vào Visual Style">
      <VCardText>
        <AppSelect
          v-model="form.role"
          :items="roleOptions"
          item-title="title"
          item-value="value"
          label="Vai trò học của ảnh này"
          class="mb-3"
        />
        <AppSelect
          v-model="form.source_type"
          :items="sourceOptions"
          item-title="title"
          item-value="value"
          label="Nguồn ảnh"
          class="mb-3"
        />
        <AppTextField
          v-model="form.duplicate_family_key"
          label="Mã họ ảnh cùng mẫu (tùy chọn — tránh nhân trọng số bản đổi màu)"
          placeholder="VD: coffee-label-01"
          class="mb-3"
        />
        <VSwitch
          v-model="form.run_analysis"
          color="primary"
          inset
          label="Tự chạy giải mã 8 DNA V2 & đo màu Python ngay sau khi thêm"
        />
      </VCardText>
      <VCardActions class="justify-end pa-4 pt-0">
        <VBtn
          variant="tonal"
          color="secondary"
          @click="emit('update:modelValue', false)"
        >
          Hủy
        </VBtn>
        <VBtn
          color="primary"
          :loading="loading"
          @click="emit('confirm')"
        >
          Xác nhận thêm
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
