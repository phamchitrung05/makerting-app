<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh tiêu đề đầu cột giữa trang Thư viện Media gồm
  tiêu đề trang, nút "Tạo ảnh bằng AI" và nút "Tải lên".
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (component thuần hiển thị, phát sự kiện trực tiếp lên cha).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `uploading` (Boolean).
  - OUTPUT: emits `openAiGenerate`, `uploadClick`.
  =====================================================================
-->
<script setup>
defineProps({
  uploading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['openAiGenerate', 'uploadClick'])
</script>

<template>
  <div class="d-flex flex-wrap justify-start justify-sm-space-between align-center gap-y-4 gap-x-6 pa-4 flex-shrink-0">
    <h4 class="text-h4 font-weight-medium">
      Thư viện media
    </h4>
    <div class="d-flex gap-3 align-center flex-wrap">
      <VBtn
        variant="tonal"
        color="primary"
        prepend-icon="tabler-wand"
        @click="emit('openAiGenerate')"
      >
        Tạo ảnh bằng AI
      </VBtn>
      <VBtn
        color="primary"
        prepend-icon="tabler-upload"
        :loading="uploading"
        @click="emit('uploadClick')"
      >
        Tải lên
      </VBtn>
    </div>
  </div>
</template>
