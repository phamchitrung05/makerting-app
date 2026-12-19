<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel hiển thị danh sách tệp đã đính kèm trên trang chỉnh sửa đơn hàng (`OrderAttachmentsPanel`).
  =====================================================================

  Hiển thị danh sách tệp đã lưu gắn với đơn hàng ở cột phải (bên dưới panel
  Thông tin đơn hàng) trong chế độ `edit`, giúp nhân viên xem nhanh, mở xem
  hoặc tải xuống trực tiếp mà vẫn giữ nguyên khung upload `MediaAttachmentListField`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - formatFileSize(bytes): chuyển dung lượng byte sang B / KB / MB.
  - resolveFileIcon(file): trả icon Tabler phù hợp theo loại tệp (`kind` / `mime`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `attachments` (Array<Object>).
  - OUTPUT: Render `VCard` danh sách tệp đã đính kèm hoặc trạng thái rỗng.
  =====================================================================
-->
<script setup>
const props = defineProps({
  attachments: { type: Array, default: () => [] },
})

defineOptions({ name: 'OrderAttachmentsPanel' })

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
  <VCard class="mt-6">
    <VCardItem>
      <template #prepend>
        <VAvatar
          color="primary"
          variant="tonal"
          size="32"
          rounded="md"
        >
          <VIcon
            icon="tabler-paperclip"
            size="18"
          />
        </VAvatar>
      </template>

      <VCardTitle>Tệp đã đính kèm</VCardTitle>
      <VCardSubtitle>
        Danh sách tệp thiết kế, ảnh mẫu đã lưu trong đơn
      </VCardSubtitle>

      <template #append>
        <VChip
          size="small"
          color="primary"
          variant="tonal"
          label
        >
          {{ props.attachments.length }} tệp
        </VChip>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText>
      <div
        v-if="props.attachments.length"
        class="d-flex flex-column gap-3"
      >
        <div
          v-for="file in props.attachments"
          :key="file.id"
          class="d-flex align-center gap-3 pa-2 rounded border"
        >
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
            class="d-flex align-center gap-1 flex-shrink-0"
          >
            <IconBtn
              :href="file.url"
              target="_blank"
              rel="noopener noreferrer"
              size="small"
              color="primary"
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
            </IconBtn>

            <IconBtn
              :href="file.url"
              download
              size="small"
              color="secondary"
            >
              <VIcon
                icon="tabler-download"
                size="18"
              />
              <VTooltip
                activator="parent"
                location="top"
              >
                Tải xuống
              </VTooltip>
            </IconBtn>
          </div>
        </div>
      </div>

      <div
        v-else
        class="text-center py-6 text-body-2 text-medium-emphasis"
      >
        Đơn hàng chưa có tệp đính kèm nào.
      </div>
    </VCardText>
  </VCard>
</template>
