<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Tệp đính kèm trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewAttachmentsTab`).
  =====================================================================

  Hiển thị danh sách ảnh/tệp đính kèm của đơn hàng theo từng hàng ngang
  (mỗi tệp một hàng) kèm dung lượng, nút mở xem và nút tải xuống.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - formatFileSize(bytes): chuyển dung lượng byte sang B / KB / MB.
  - resolveFileIcon(file): trả icon Tabler phù hợp theo loại tệp.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `attachments` (Array<Object>).
  - OUTPUT: Render danh sách hàng tệp đính kèm hoặc trạng thái rỗng.
  =====================================================================
-->
<script setup>
const props = defineProps({
  attachments: { type: Array, default: () => [] },
})

defineOptions({ name: 'OrderQuickViewAttachmentsTab' })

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

/**
 * CHỨC NĂNG: Chọn icon Tabler tương ứng với loại tệp đính kèm.
 * INPUT: file (Object). OUTPUT: string.
 */
function resolveFileIcon(file) {
  const kind = String(file?.kind || '').toLowerCase()
  if (kind === 'image')
    return 'tabler-photo'
  if (kind === 'video')
    return 'tabler-video'
  if (kind === 'archive')
    return 'tabler-file-zip'
  if (kind === 'document')
    return 'tabler-file-text'

  return 'tabler-file'
}
</script>

<template>
  <div>
    <div
      v-if="props.attachments.length"
      class="d-flex flex-column gap-3"
    >
      <div
        v-for="(file, idx) in props.attachments"
        :key="file.id"
        class="order-qv-box px-4 py-3 rounded-lg d-flex align-center gap-3"
      >
        <span class="text-caption text-disabled font-weight-medium flex-shrink-0">
          #{{ idx + 1 }}
        </span>

        <VAvatar
          color="primary"
          variant="tonal"
          size="44"
          rounded="md"
          class="flex-shrink-0"
        >
          <VImg
            v-if="file.thumb_url && file.kind === 'image'"
            :src="file.thumb_url"
            cover
          />
          <VIcon
            v-else
            :icon="resolveFileIcon(file)"
            size="20"
          />
        </VAvatar>

        <div class="flex-grow-1 min-w-0">
          <div class="text-body-2 font-weight-medium text-truncate text-high-emphasis">
            {{ file.title || `Tệp #${file.id}` }}
          </div>
          <div class="text-caption text-medium-emphasis text-truncate">
            {{ [formatFileSize(file.size), file.mime].filter(Boolean).join(' • ') || '-' }}
          </div>
        </div>

        <div
          v-if="file.url"
          class="d-flex align-center gap-2 flex-shrink-0"
        >
          <VBtn
            :href="file.url"
            target="_blank"
            rel="noopener noreferrer"
            icon="tabler-external-link"
            size="small"
            variant="text"
            color="secondary"
          >
            <VIcon
              icon="tabler-external-link"
              size="18"
            />
            <VTooltip
              activator="parent"
              location="top"
            >
              Mở xem tệp
            </VTooltip>
          </VBtn>

          <VBtn
            :href="file.url"
            download
            variant="tonal"
            color="primary"
            size="small"
            prepend-icon="tabler-download"
          >
            Tải xuống
          </VBtn>
        </div>
      </div>
    </div>

    <div
      v-else
      class="order-qv-box text-center py-8 text-medium-emphasis rounded-lg"
    >
      Chưa có tệp đính kèm nào cho đơn hàng này.
    </div>
  </div>
</template>
