<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Tệp đính kèm trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewAttachmentsTab`).
  =====================================================================

  Hiển thị danh sách ảnh/tệp đính kèm của đơn hàng VÀ tệp đính kèm riêng
  của từng dòng sản phẩm (`order_item.attachments`) theo từng hàng ngang
  kèm dung lượng, nút mở xem và nút tải xuống.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - formatFileSize(bytes): chuyển dung lượng byte sang B / KB / MB.
  - resolveFileIcon(file): trả icon Tabler phù hợp theo loại tệp.
  - resolveDownloadName(file): dựng tên tệp kèm phần mở rộng khi tải xuống.
  - handleDownload(file, key): tải tệp qua Blob để giữ đúng tên tệp (fallback mở tab mới nếu lỗi CORS).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `attachments` (Array<Object>), `items` (Array<Object>).
  - OUTPUT: Render danh sách hàng tệp đính kèm đơn hàng & theo sản phẩm hoặc trạng thái rỗng.
  =====================================================================
-->
<script setup>
import { computed, shallowRef } from 'vue'
import OrderStatusChip from '../OrderStatusChip.vue'

const props = defineProps({
  attachments: { type: Array, default: () => [] },
  items: { type: Array, default: () => [] },
})

defineOptions({ name: 'OrderQuickViewAttachmentsTab' })

const downloadingKey = shallowRef('')

const itemAttachmentGroups = computed(() =>
  props.items
    .map((item, idx) => {
      const files = Array.isArray(item.attachments) ? item.attachments : []

      return {
        key: item.id || idx,
        productName: item.product_name || `Sản phẩm #${idx + 1}`,
        variantName: item.variant_name || '',
        sku: item.sku || '',
        files,
      }
    })
    .filter(group => group.files.length > 0),
)

const hasAnyAttachments = computed(
  () => props.attachments.length > 0 || itemAttachmentGroups.value.length > 0,
)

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

/**
 * CHỨC NĂNG: Xác định tên tệp kèm phần mở rộng để trình duyệt lưu đúng định dạng.
 * INPUT: file (Object). OUTPUT: string.
 */
function resolveDownloadName(file) {
  const rawTitle = String(file?.title || '').trim()
  let urlExt = ''

  try {
    const pathname = new URL(file?.url || '', window.location.origin).pathname
    const base = pathname.split('/').pop() || ''
    const dotIdx = base.lastIndexOf('.')
    if (dotIdx > 0 && dotIdx < base.length - 1)
      urlExt = base.slice(dotIdx)
  } catch {
    urlExt = ''
  }

  if (rawTitle) {
    if (urlExt && !rawTitle.toLowerCase().endsWith(urlExt.toLowerCase()))
      return `${rawTitle}${urlExt}`

    return rawTitle
  }

  return `tep-${file?.id || 'download'}${urlExt}`
}

/**
 * CHỨC NĂNG: Tải trực tiếp tệp đính kèm về máy (ưu tiên Blob để ép tải xuống đúng tên).
 * INPUT: file (Object), key (string). OUTPUT: Promise<void>.
 */
async function handleDownload(file, key) {
  if (!file?.url || downloadingKey.value === key)
    return

  const filename = resolveDownloadName(file)

  downloadingKey.value = key
  try {
    const response = await fetch(file.url, { credentials: 'same-origin' })
    if (!response.ok)
      throw new Error(`HTTP ${response.status}`)

    const blob = await response.blob()
    const blobUrl = URL.createObjectURL(blob)
    const link = document.createElement('a')

    link.href = blobUrl
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(blobUrl), 1000)
  } catch {
    window.open(file.url, '_blank', 'noopener,noreferrer')
  } finally {
    downloadingKey.value = ''
  }
}
</script>

<template>
  <div>
    <div
      v-if="hasAnyAttachments"
      class="d-flex flex-column gap-5"
    >
      <!-- Nhóm 1: Tệp đính kèm chung của đơn hàng -->
      <div v-if="props.attachments.length">
        <div class="d-flex align-center justify-space-between gap-2 mb-3 flex-wrap">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-file-description"
              size="18"
              color="primary"
            />
            <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
              Tệp đính kèm đơn hàng
            </span>
          </div>
          <OrderStatusChip
            color="primary"
            size="x-small"
            :label="`${props.attachments.length} tệp`"
          />
        </div>

        <div class="d-flex flex-column gap-3">
          <div
            v-for="(file, idx) in props.attachments"
            :key="`order-${file.id}-${idx}`"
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
                :download="resolveDownloadName(file)"
                variant="tonal"
                color="primary"
                size="small"
                prepend-icon="tabler-download"
                :loading="downloadingKey === `order-${file.id}-${idx}`"
                @click.prevent="handleDownload(file, `order-${file.id}-${idx}`)"
              >
                Tải xuống
              </VBtn>
            </div>
          </div>
        </div>
      </div>

      <!-- Nhóm 2: Tệp đính kèm theo từng sản phẩm -->
      <div v-if="itemAttachmentGroups.length">
        <div class="d-flex align-center justify-space-between gap-2 mb-3 flex-wrap">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-package"
              size="18"
              color="info"
            />
            <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
              Tệp đính kèm theo sản phẩm
            </span>
          </div>
          <OrderStatusChip
            color="info"
            size="x-small"
            :label="`${itemAttachmentGroups.length} sản phẩm`"
          />
        </div>

        <div class="d-flex flex-column gap-4">
          <div
            v-for="group in itemAttachmentGroups"
            :key="group.key"
            class="order-qv-box pa-4 rounded-lg"
          >
            <div class="d-flex align-center justify-space-between gap-2 mb-3 flex-wrap">
              <div class="d-flex align-center flex-wrap gap-2">
                <span class="text-body-2 font-weight-semibold text-high-emphasis">
                  {{ group.productName }}
                </span>
                <span
                  v-if="group.variantName"
                  class="text-caption text-medium-emphasis"
                >
                  • {{ group.variantName }}
                </span>
                <OrderStatusChip
                  v-if="group.sku"
                  color="secondary"
                  size="x-small"
                  :label="group.sku"
                />
              </div>
              <OrderStatusChip
                color="primary"
                size="x-small"
                :label="`${group.files.length} tệp`"
              />
            </div>

            <div class="d-flex flex-column gap-2">
              <div
                v-for="(file, idx) in group.files"
                :key="`item-${group.key}-${file.id}-${idx}`"
                class="order-qv-item-file px-3 py-2 rounded-lg d-flex align-center gap-3"
              >
                <span class="text-caption text-disabled font-weight-medium flex-shrink-0">
                  #{{ idx + 1 }}
                </span>

                <VAvatar
                  color="info"
                  variant="tonal"
                  size="40"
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
                    size="18"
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
                    :download="resolveDownloadName(file)"
                    variant="tonal"
                    color="primary"
                    size="small"
                    prepend-icon="tabler-download"
                    :loading="downloadingKey === `item-${group.key}-${file.id}-${idx}`"
                    @click.prevent="handleDownload(file, `item-${group.key}-${file.id}-${idx}`)"
                  >
                    Tải xuống
                  </VBtn>
                </div>
              </div>
            </div>
          </div>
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

<style scoped lang="scss">
.order-qv-item-file {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
