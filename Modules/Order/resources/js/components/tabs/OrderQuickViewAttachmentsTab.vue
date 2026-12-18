<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Tệp đính kèm trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewAttachmentsTab`).
  =====================================================================

  Hiển thị danh sách ảnh/tệp đính kèm của đơn hàng kèm dung lượng và liên kết mở tệp.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - formatFileSize(bytes): chuyển dung lượng byte sang B / KB / MB.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `attachments` (Array<Object>).
  - OUTPUT: Render lưới tệp đính kèm hoặc trạng thái rỗng.
  =====================================================================
-->
<script setup>
defineOptions({ name: 'OrderQuickViewAttachmentsTab' })

const props = defineProps({
  attachments: { type: Array, default: () => [] },
})

/**
 * CHỨC NĂNG: Định dạng dung lượng tệp dễ đọc (B / KB / MB).
 * INPUT: bytes (number|string). OUTPUT: string.
 */
function formatFileSize(bytes) {
  const num = Number(bytes || 0)
  if (!num)
    return ''
  if (num < 1024)
    return `${num} B`
  if (num < 1024 * 1024)
    return `${(num / 1024).toFixed(1)} KB`

  return `${(num / (1024 * 1024)).toFixed(1)} MB`
}
</script>

<template>
  <div>
    <VRow v-if="props.attachments.length">
      <VCol
        v-for="file in props.attachments"
        :key="file.id"
        cols="12"
        sm="6"
        md="4"
      >
        <div class="order-qv-box pa-3 rounded-lg d-flex align-center gap-3">
          <VAvatar
            color="primary"
            variant="tonal"
            size="48"
            rounded="md"
          >
            <VImg
              v-if="file.thumb_url && file.kind === 'image'"
              :src="file.thumb_url"
              cover
            />
            <VIcon
              v-else
              icon="tabler-file"
              size="22"
            />
          </VAvatar>
          <div class="flex-grow-1 overflow-hidden">
            <div class="text-body-2 font-weight-medium text-truncate text-high-emphasis">
              {{ file.title || `Tệp #${file.id}` }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ formatFileSize(file.size) || file.mime || '-' }}
            </div>
          </div>
          <VBtn
            v-if="file.url"
            :href="file.url"
            target="_blank"
            rel="noopener noreferrer"
            icon="tabler-external-link"
            size="small"
            variant="text"
            color="primary"
          />
        </div>
      </VCol>
    </VRow>
    <div
      v-else
      class="order-qv-box text-center py-8 text-medium-emphasis rounded-lg"
    >
      Chưa có tệp đính kèm nào cho đơn hàng này.
    </div>
  </div>
</template>
