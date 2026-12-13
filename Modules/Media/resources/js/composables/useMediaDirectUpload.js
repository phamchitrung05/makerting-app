/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable validate phần mở rộng & upload trực tiếp lên Media.
 * =====================================================================
 * - Dùng chung cho MediaUploadZone và MediaAttachmentListField.
 * - Hỗ trợ `allowedKinds`, `multiple`, `folder`, `channelGroupId`, `maxRemaining`.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, ref, toValue } from 'vue'
import { useMediaAssetStore } from '../stores/mediaAsset'

export const MEDIA_KIND_EXTENSIONS = {
  image: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico'],
  video: ['mp4', 'mov', 'webm', 'mkv', 'avi', 'm4v', 'mpg', 'mpeg'],
  audio: ['mp3', 'wav', 'm4a', 'aac', 'ogg', 'flac', 'opus'],
  document: ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'md', 'json', 'xml'],
  archive: ['zip', 'rar', '7z', 'gz', 'tar', 'bz2'],
}

function getExtension(name) {
  const clean = String(name || '')
  const idx = clean.lastIndexOf('.')

  return idx >= 0 ? clean.slice(idx + 1).toLowerCase() : ''
}

export function useMediaDirectUpload(options = {}) {
  const store = useMediaAssetStore()
  const uploading = ref(false)
  const uploadError = ref('')

  const allowedKindsList = computed(() => {
    const val = toValue(options.allowedKinds)

    return Array.isArray(val) ? val : []
  })

  const allowedExts = computed(() => {
    if (!allowedKindsList.value.length)
      return []

    return allowedKindsList.value.flatMap(kind => MEDIA_KIND_EXTENSIONS[kind] || [])
  })

  const acceptAttr = computed(() => {
    if (!allowedExts.value.length)
      return ''

    return allowedExts.value.map(ext => `.${ext}`).join(',')
  })

  function validateFile(file) {
    const ext = getExtension(file?.name)
    if (allowedExts.value.length && !allowedExts.value.includes(ext))
      return `Đuôi .${ext || '(không rõ)'} không được phép (cho phép: ${allowedExts.value.join(', ')})`

    return null
  }

  function clearUploadError() {
    uploadError.value = ''
  }

  async function uploadFiles(fileList) {
    const multiple = Boolean(toValue(options.multiple) ?? true)
    const autoUpload = toValue(options.autoUpload) ?? true
    const maxRemaining = Number(toValue(options.maxRemaining) ?? 0)

    let list = [...(fileList || [])]
    if (!multiple && list.length > 1)
      list = list.slice(0, 1)

    if (maxRemaining > 0 && list.length > maxRemaining)
      list = list.slice(0, maxRemaining)

    if (!list.length)
      return []

    const valid = []
    for (const file of list) {
      const err = validateFile(file)
      if (err) {
        uploadError.value = err
        options.onError?.(err)

        return []
      }
      valid.push(file)
    }

    if (!valid.length || !autoUpload)
      return []

    uploading.value = true
    uploadError.value = ''
    try {
      const opts = {
        folder: toValue(options.folder) || 'root',
      }

      const channelGroupId = toValue(options.channelGroupId)
      if (channelGroupId)
        opts.channel_group_id = channelGroupId

      if (allowedKindsList.value.length)
        opts.allowed_kinds = allowedKindsList.value

      const assets = multiple
        ? await store.uploadMany(valid, opts)
        : [await store.upload(valid[0], opts)]

      options.onUploaded?.(assets)

      return assets
    } catch (err) {
      const message = err?.message || 'Tải lên thất bại'

      uploadError.value = message
      options.onError?.(message)

      return []
    } finally {
      uploading.value = false
    }
  }

  return {
    allowedExts,
    acceptAttr,
    uploading,
    uploadError,
    clearUploadError,
    uploadFiles,
  }
}
