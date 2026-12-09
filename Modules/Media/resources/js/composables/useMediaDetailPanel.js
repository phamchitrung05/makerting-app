/**
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý state, API và thao tác cho MediaDetailSidebar.
 * =====================================================================
 * Tách toàn bộ logic nạp chi tiết (`GET /assets/{id}`), stream private blob,
 * lưu metadata (`PUT /assets/{id}`), tải xuống, chia sẻ signed URL, xóa mềm,
 * khôi phục, xóa vĩnh viễn, clipboard & đồng bộ PerfectScrollbar.
 *
 * INPUT: `{ props, emit, tabScrollRef }`
 * OUTPUT: state reactive, computed metadata, và các action cho MediaDetailSidebar & 2 tab con.
 * =====================================================================
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { $api, fieldErrors, firstErrorMessage, isValidationError } from '@/utils/api'
import { MEDIA_AI_STYLE_LABELS } from '../data/mediaAiStaticData'
import { mediaApi } from '../services/mediaApi'
import { useMediaAssetStore } from '../stores/mediaAsset'
import { deriveAspectRatio, fmtDuration, fmtSize, previewOf } from '../utils/mediaFormat'

function normalizeTagList(tags) {
  return Array.isArray(tags)
    ? tags.map(item => String(item ?? '').trim()).filter(Boolean)
    : []
}

function legacyCopy(text) {
  if (typeof document === 'undefined')
    return false

  const field = document.createElement('textarea')

  field.value = text
  field.setAttribute('readonly', '')
  field.style.cssText = 'position:fixed;inset-block-start:0;opacity:0'
  document.body.append(field)
  field.select()

  try {
    return document.execCommand('copy')
  } catch {
    return false
  } finally {
    field.remove()
  }
}

function toAbsoluteUrl(url) {
  if (!url)
    return ''

  if (typeof window === 'undefined')
    return url

  try {
    return new URL(url, window.location.origin).href
  } catch {
    return url
  }
}

export function useMediaDetailPanel({ props, emit, tabScrollRef }) {
  const store = useMediaAssetStore()
  const snackbar = useSnackbar()

  const effectiveAsset = computed(() => (props.useStore ? store.selectedAsset : props.asset))
  const effectiveCanPrev = computed(() => (props.useStore ? store.canSelectPrev : props.canPrev))
  const effectiveCanNext = computed(() => (props.useStore ? store.canSelectNext : props.canNext))
  const effectiveTrashed = computed(() => (props.useStore ? store.isTrashMode : props.trashed))

  const liveAsset = ref(null)
  const previewTab = ref('info')
  const copiedKey = ref('')
  const saving = ref(false)
  const deleting = ref(false)
  const restoring = ref(false)
  const isForceDeleteConfirmOpen = ref(false)
  const downloading = ref(false)
  const sharing = ref(false)
  const previewFailed = ref(false)
  const privateObjectUrl = ref('')
  const folderSearch = ref('root')

  let tabScrollObserver = null
  let detailSeq = 0
  let streamSeq = 0
  let copyResetTimer = null

  const formErrors = reactive({
    title: '',
    folder: '',
    visibility: '',
    altText: '',
    description: '',
    tags: '',
  })

  const detailForm = reactive({
    title: '',
    folder: 'root',
    visibility: 'public',
    altText: '',
    description: '',
    tags: [],
  })

  const promptForm = reactive({
    aiModel: '',
    stylePreset: '',
    styleCode: '',
    prompt: '',
    negativePrompt: '',
    aspectRatio: '',
    qualityTags: [],
  })

  const aiMeta = computed(() => {
    const raw = liveAsset.value?.ai_generation

    return raw && typeof raw === 'object' ? raw : null
  })

  const hasAiMetadata = computed(() => Boolean(
    aiMeta.value && (
      aiMeta.value.prompt
      || aiMeta.value.prompt_used
      || aiMeta.value.model
      || aiMeta.value.model_label
      || aiMeta.value.ai_model
      || aiMeta.value.source
    ),
  ))

  const isAiGeneratedImage = computed(() => Boolean(
    liveAsset.value?.kind === 'image' && hasAiMetadata.value,
  ))

  const folderSuggestions = computed(() => {
    const names = (store.folders || []).map(f => f.name).filter(Boolean)
    if (detailForm.folder && !names.includes(detailForm.folder))
      names.unshift(detailForm.folder)

    return names.length ? names : ['root']
  })

  const resolvedPreviewUrl = computed(() => {
    const asset = liveAsset.value
    if (!asset)
      return null

    if (asset.visibility === 'private')
      return privateObjectUrl.value || null

    if (asset.kind === 'image')
      return previewOf(asset)

    return asset.url || null
  })

  const canZoomPreview = computed(() => Boolean(
    liveAsset.value?.kind === 'image'
    && resolvedPreviewUrl.value
    && !previewFailed.value,
  ))

  const resolvedFullscreenUrl = computed(() => {
    const asset = liveAsset.value
    if (!asset || asset.kind !== 'image')
      return null

    if (asset.visibility === 'private')
      return privateObjectUrl.value || null

    return asset.url || previewOf(asset) || null
  })

  const resolvedPathText = computed(() => {
    const asset = liveAsset.value
    if (!asset)
      return ''

    return asset.url || mediaApi.streamUrl(asset.id)
  })

  const normalizedFolder = computed(() => String(folderSearch.value ?? '').trim() || 'root')

  const isMetadataDirty = computed(() => {
    const asset = liveAsset.value
    if (!asset)
      return false

    const currentTags = normalizeTagList(detailForm.tags)
    const savedTags = normalizeTagList(asset.tags)

    return (
      detailForm.title.trim() !== (asset.title || '').trim()
      || (detailForm.altText || '') !== (asset.alt_text || '')
      || normalizedFolder.value !== (asset.folder || 'root')
      || detailForm.visibility !== (asset.visibility || 'public')
      || (detailForm.description || '').trim() !== (asset.description || '').trim()
      || JSON.stringify(currentTags) !== JSON.stringify(savedTags)
    )
  })

  const dimensionsText = computed(() => {
    const asset = liveAsset.value
    if (!asset)
      return '—'

    if (asset.width && asset.height)
      return `${asset.width} × ${asset.height}`

    return fmtDuration(asset.duration_ms) || '—'
  })

  const sizeDetailText = computed(() => {
    const asset = liveAsset.value
    if (!asset || asset.size === null || asset.size === undefined)
      return '—'

    return `${fmtSize(asset.size)} (${Number(asset.size).toLocaleString('vi-VN')} bytes)`
  })

  function notify(text, color = 'success') {
    snackbar.show(text, { color })
  }

  function clearFormErrors() {
    formErrors.title = ''
    formErrors.folder = ''
    formErrors.visibility = ''
    formErrors.altText = ''
    formErrors.description = ''
    formErrors.tags = ''
  }

  function revokePrivateUrl() {
    if (!privateObjectUrl.value)
      return

    URL.revokeObjectURL(privateObjectUrl.value)
    privateObjectUrl.value = ''
  }

  function syncTabScroll() {
    const el = tabScrollRef.value?.$el
    if (!el)
      return

    if (typeof ResizeObserver !== 'undefined') {
      if (!tabScrollObserver) {
        tabScrollObserver = new ResizeObserver(() => {
          tabScrollRef.value?.ps?.update()
        })
      }
      else {
        tabScrollObserver.disconnect()
      }

      tabScrollObserver.observe(el)
      for (const child of el.children) {
        if (!child.classList.contains('ps__rail-x') && !child.classList.contains('ps__rail-y'))
          tabScrollObserver.observe(child)
      }
    }

    tabScrollRef.value?.ps?.update()
  }

  function hydratePromptForm() {
    const ai = aiMeta.value
    const asset = liveAsset.value
    const rawStyle = ai?.style || ai?.style_preset || ai?.stylePreset || ai?.style_name || ai?.purpose || ''

    promptForm.aiModel = ai?.model_label || ai?.model || ai?.ai_model || ai?.provider_key || ai?.provider || ''
    promptForm.styleCode = typeof rawStyle === 'string' && MEDIA_AI_STYLE_LABELS[rawStyle] ? rawStyle : ''
    promptForm.stylePreset = rawStyle ? (MEDIA_AI_STYLE_LABELS[rawStyle] || rawStyle) : ''
    promptForm.prompt = ai?.prompt || ai?.prompt_used || ''
    promptForm.negativePrompt = ai?.negative_prompt || ai?.negativePrompt || ''
    promptForm.aspectRatio = ai?.aspect_ratio || ai?.aspectRatio || deriveAspectRatio(asset?.width, asset?.height) || ''
    promptForm.qualityTags = Array.isArray(ai?.quality_tags)
      ? ai.quality_tags.filter(Boolean)
      : []
  }

  function hydrateFromAsset(asset) {
    liveAsset.value = asset || null
    previewFailed.value = false
    clearFormErrors()

    if (!asset) {
      detailForm.title = ''
      detailForm.folder = 'root'
      folderSearch.value = 'root'
      detailForm.visibility = 'public'
      detailForm.altText = ''
      detailForm.description = ''
      detailForm.tags = []
      previewTab.value = 'info'

      return
    }

    detailForm.title = asset.title || ''
    detailForm.folder = asset.folder || 'root'
    folderSearch.value = detailForm.folder
    detailForm.visibility = asset.visibility || 'public'
    detailForm.altText = asset.alt_text || ''
    detailForm.description = asset.description || ''
    detailForm.tags = normalizeTagList(asset.tags)
    hydratePromptForm()

    if (!isAiGeneratedImage.value && previewTab.value === 'prompt')
      previewTab.value = 'info'
  }

  async function refreshPreviewStream(asset) {
    streamSeq += 1

    const seq = streamSeq

    revokePrivateUrl()

    if (!asset || asset.visibility !== 'private')
      return

    if (!['image', 'video', 'audio'].includes(asset.kind))
      return

    try {
      const blob = await $api(`/v1/admin/media/assets/${asset.id}/stream`, {
        params: effectiveTrashed.value ? { trashed: 1 } : undefined,
        responseType: 'blob',
      })

      const nextUrl = URL.createObjectURL(blob)

      if (seq !== streamSeq) {
        URL.revokeObjectURL(nextUrl)

        return
      }

      privateObjectUrl.value = nextUrl
    } catch {
      if (seq === streamSeq)
        previewFailed.value = true
    }
  }

  async function loadAssetDetail(id) {
    detailSeq += 1

    const seq = detailSeq

    try {
      const detail = await mediaApi.asset(id, effectiveTrashed.value ? { trashed: 1 } : {})
      if (seq !== detailSeq || !detail || effectiveAsset.value?.id !== id)
        return

      const needStreamReload = detail.visibility === 'private'
        && detail.visibility !== effectiveAsset.value?.visibility

      if (!isMetadataDirty.value)
        hydrateFromAsset(detail)
      else
        liveAsset.value = detail

      if (needStreamReload)
        refreshPreviewStream(detail)
    } catch {
      // Giữ dữ liệu bản tóm tắt từ grid nếu gọi chi tiết gặp lỗi mạng.
    }
  }

  function updateDetailField(field, value) {
    if (field === 'folderSearch') {
      folderSearch.value = value
      formErrors.folder = ''

      return
    }

    detailForm[field] = value
    if (field in formErrors)
      formErrors[field] = ''
  }

  function addTag(rawTag) {
    if (effectiveTrashed.value)
      return

    const normalized = String(rawTag ?? '').trim().toLowerCase()
    if (normalized && !detailForm.tags.some(item => item.toLowerCase() === normalized)) {
      detailForm.tags = [...detailForm.tags, normalized]
      formErrors.tags = ''
    }

    nextTick(syncTabScroll)
  }

  function removeTag(tag) {
    if (effectiveTrashed.value)
      return

    detailForm.tags = detailForm.tags.filter(item => item !== tag)
    formErrors.tags = ''
  }

  async function saveMetadata() {
    if (!liveAsset.value || effectiveTrashed.value || !isMetadataDirty.value)
      return

    if (!detailForm.title.trim()) {
      formErrors.title = 'Tên tệp không được để trống.'

      return
    }

    clearFormErrors()
    saving.value = true
    try {
      const payload = {
        title: detailForm.title.trim(),
        folder: normalizedFolder.value,
        visibility: detailForm.visibility,
        description: detailForm.description?.trim() || null,
        tags: normalizeTagList(detailForm.tags),
        alt_text: detailForm.altText?.trim() || null, // eslint-disable-line camelcase
      }

      const updated = await store.updateAsset(liveAsset.value.id, payload)

      hydrateFromAsset(updated)
      if (props.useStore)
        await store.handleDetailAssetUpdated(updated)
      else
        emit('updated', updated)
      notify('Đã lưu thông tin tệp thành công')
    } catch (err) {
      if (isValidationError(err)) {
        const errs = fieldErrors(err)

        formErrors.title = errs.title || ''
        formErrors.folder = errs.folder || ''
        formErrors.visibility = errs.visibility || ''
        formErrors.altText = errs.alt_text || errs.altText || ''
        formErrors.description = errs.description || ''
        formErrors.tags = errs.tags || Object.entries(errs).find(([k]) => k.startsWith('tags.'))?.[1] || ''
      }

      notify(firstErrorMessage(err), 'error')
    } finally {
      saving.value = false
    }
  }

  async function downloadCurrentAsset() {
    const asset = liveAsset.value
    if (!asset || effectiveTrashed.value)
      return

    downloading.value = true
    try {
      const blob = await $api(`/v1/admin/media/assets/${asset.id}/stream`, {
        params: { download: 1 },
        responseType: 'blob',
      })

      const objectUrl = URL.createObjectURL(blob)
      const link = document.createElement('a')

      link.href = objectUrl
      link.download = asset.title || `media-${asset.id}`
      document.body.appendChild(link)
      link.click()
      link.remove()
      setTimeout(() => URL.revokeObjectURL(objectUrl), 1000)
    } catch (err) {
      if (asset.visibility === 'public' && asset.url)
        window.open(asset.url, '_blank', 'noopener,noreferrer')
      else
        notify(firstErrorMessage(err), 'error')
    } finally {
      downloading.value = false
    }
  }

  async function deleteCurrentAsset() {
    const asset = liveAsset.value
    if (!asset || effectiveTrashed.value)
      return

    const deletedId = asset.id

    deleting.value = true
    try {
      await store.deleteAsset(deletedId)
      if (props.useStore)
        await store.handleDetailAssetRemoved(deletedId)
      else
        emit('deleted', deletedId)
      notify('Đã chuyển tệp tin vào thùng rác')
    } catch (err) {
      notify(firstErrorMessage(err), 'error')
    } finally {
      deleting.value = false
    }
  }

  async function restoreCurrentAsset() {
    const asset = liveAsset.value
    if (!asset || !effectiveTrashed.value || restoring.value)
      return

    const restoredId = asset.id

    restoring.value = true
    try {
      const restored = await store.restoreAsset(restoredId)

      if (props.useStore)
        await store.handleDetailAssetRemoved(restored?.id || restoredId)
      else
        emit('restored', restored || { id: restoredId })
      notify('Đã khôi phục tệp tin')
    } catch (err) {
      notify(firstErrorMessage(err), 'error')
    } finally {
      restoring.value = false
    }
  }

  async function forceDeleteCurrentAsset() {
    const asset = liveAsset.value
    if (!asset || !effectiveTrashed.value || deleting.value)
      return

    const deletedId = asset.id

    deleting.value = true
    try {
      await store.forceDeleteAsset(deletedId)
      isForceDeleteConfirmOpen.value = false
      if (props.useStore)
        await store.handleDetailAssetRemoved(deletedId)
      else
        emit('deleted', deletedId)
      notify('Đã xóa vĩnh viễn tệp tin')
    } catch (err) {
      notify(firstErrorMessage(err), 'error')
    } finally {
      deleting.value = false
    }
  }

  async function copyFieldValue(key, text) {
    if (!text)
      return false

    let ok = false
    try {
      if (!navigator?.clipboard?.writeText)
        throw new Error('Clipboard API unavailable')

      await navigator.clipboard.writeText(text)
      ok = true
    } catch {
      ok = legacyCopy(text)
    }

    if (!ok) {
      notify('Không thể sao chép vào clipboard', 'error')

      return false
    }

    clearTimeout(copyResetTimer)
    copiedKey.value = key
    copyResetTimer = setTimeout(() => {
      if (copiedKey.value === key)
        copiedKey.value = ''
    }, 1500)

    return true
  }

  async function shareCurrentAsset() {
    const asset = liveAsset.value
    if (!asset || effectiveTrashed.value || sharing.value)
      return

    if (asset.visibility !== 'private' && asset.url) {
      await copyFieldValue('share', toAbsoluteUrl(asset.url))

      return
    }

    sharing.value = true
    try {
      const res = await mediaApi.shareLink(asset.id)
      const signedUrl = toAbsoluteUrl(res?.url)
      if (!signedUrl) {
        notify('Không tạo được liên kết chia sẻ', 'error')

        return
      }

      const copied = await copyFieldValue('share', signedUrl)
      if (copied)
        notify(`Đã sao chép liên kết chia sẻ (hiệu lực ${res?.ttl_minutes || 60} phút)`)
    } catch (err) {
      notify(firstErrorMessage(err), 'error')
    } finally {
      sharing.value = false
    }
  }

  function handlePrev() {
    if (props.useStore)
      store.stepSelectedAsset(-1)
    else
      emit('prev')
  }

  function handleNext() {
    if (props.useStore)
      store.stepSelectedAsset(1)
    else
      emit('next')
  }

  function handleClose() {
    if (props.useStore)
      store.setDetailOpen(false)
    else
      emit('close')
  }

  function handleGenerateFromPrompt() {
    const payload = {
      prompt: promptForm.prompt,
      style: promptForm.styleCode,
      aspectRatio: promptForm.aspectRatio,
    }

    if (props.useStore)
      store.openAiGenerateDialog(payload)
    else
      emit('generateFromPrompt', payload)
  }

  watch(
    [() => effectiveAsset.value?.id, () => effectiveAsset.value?.visibility, effectiveTrashed],
    () => {
      refreshPreviewStream(effectiveAsset.value)
    },
    { immediate: true },
  )

  watch(
    [() => effectiveAsset.value?.id, () => effectiveAsset.value?.updated_at, effectiveTrashed],
    ([id, , trashed], oldVal) => {
      const prevId = oldVal?.[0]
      const prevTrashed = oldVal?.[2]

      hydrateFromAsset(effectiveAsset.value)

      if (id && !trashed && (id !== prevId || trashed !== prevTrashed))
        loadAssetDetail(id)
    },
    { immediate: true },
  )

  watch(isAiGeneratedImage, enabled => {
    if (!enabled && previewTab.value === 'prompt')
      previewTab.value = 'info'
  })

  watch(previewTab, () => {
    nextTick(() => {
      const el = tabScrollRef.value?.$el
      if (el)
        el.scrollTop = 0

      syncTabScroll()
    })
  })

  watch([() => liveAsset.value?.id, () => store.folders.length], () => {
    nextTick(syncTabScroll)
  })

  onMounted(() => {
    nextTick(syncTabScroll)
  })

  onBeforeUnmount(() => {
    clearTimeout(copyResetTimer)
    tabScrollObserver?.disconnect()
    tabScrollObserver = null
    revokePrivateUrl()
  })

  return {
    effectiveCanPrev,
    effectiveCanNext,
    effectiveTrashed,
    liveAsset,
    previewTab,
    copiedKey,
    saving,
    deleting,
    restoring,
    isForceDeleteConfirmOpen,
    downloading,
    sharing,
    previewFailed,
    folderSearch,
    formErrors,
    detailForm,
    promptForm,
    isAiGeneratedImage,
    folderSuggestions,
    resolvedPreviewUrl,
    canZoomPreview,
    resolvedFullscreenUrl,
    resolvedPathText,
    isMetadataDirty,
    dimensionsText,
    sizeDetailText,
    syncTabScroll,
    updateDetailField,
    addTag,
    removeTag,
    saveMetadata,
    downloadCurrentAsset,
    deleteCurrentAsset,
    restoreCurrentAsset,
    forceDeleteCurrentAsset,
    copyFieldValue,
    shareCurrentAsset,
    handlePrev,
    handleNext,
    handleClose,
    handleGenerateFromPrompt,
  }
}
