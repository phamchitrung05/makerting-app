<!--
  =====================================================================
  CHỨC NĂNG FILE: Lightbox xem ảnh toàn màn hình bằng native modal <dialog>.
  =====================================================================
  Hỗ trợ hiệu ứng trượt zoom từ phần tử preview nguồn, phím Esc và bấm
  nền để đóng an toàn trên cả Chrome/Edge lẫn Firefox/Safari.
  =====================================================================
-->
<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'

const props = defineProps({
  imageUrl: { type: String, default: null },
  previewUrl: { type: String, default: null },
  title: { type: String, default: 'Xem trước ảnh' },
  alt: { type: String, default: '' },
  dimensionsText: { type: String, default: '—' },
  canZoom: { type: Boolean, default: false },
  getOriginEl: { type: Function, default: null },
})

const lightboxRef = ref(null)
const lightboxStageRef = ref(null)
const lightboxOpen = ref(false)

let lightboxPressedBackdrop = false
let supportsDisplayTransitionCache
let preloadedUrl = ''

function isLightboxBackdropTarget(target) {
  return target === lightboxRef.value || target === lightboxStageRef.value
}

function canTransitionDisplay() {
  if (supportsDisplayTransitionCache !== undefined)
    return supportsDisplayTransitionCache

  if (!window.CSS?.supports?.('transition-behavior', 'allow-discrete') || !document.body)
    return false

  const probe = document.createElement('div')

  probe.style.cssText = 'transition: display 1s allow-discrete !important; display: block;'
  document.body.appendChild(probe)
  void probe.offsetHeight
  probe.style.display = 'none'
  supportsDisplayTransitionCache = getComputedStyle(probe).display === 'block'
  probe.remove()

  return supportsDisplayTransitionCache
}

function supportsTopLayerExit() {
  return Boolean(window.CSS?.supports?.('overlay', 'auto') && canTransitionDisplay())
}

function syncZoomOriginVars() {
  const dialog = lightboxRef.value
  const wrap = props.getOriginEl?.()
  if (!dialog || !wrap || typeof window === 'undefined')
    return

  const rect = wrap.getBoundingClientRect()
  const dx = Math.round(rect.left + rect.width / 2 - window.innerWidth / 2)
  const dy = Math.round(rect.top + rect.height / 2 - window.innerHeight / 2)
  const scale = Math.max(0.22, Math.min(0.65, rect.height / Math.max(window.innerHeight, 1)))

  dialog.style.setProperty('--zoom-x', `${dx}px`)
  dialog.style.setProperty('--zoom-y', `${dy}px`)
  dialog.style.setProperty('--zoom-scale', scale.toFixed(3))
}

function preload() {
  const url = props.imageUrl
  if (!url || url === props.previewUrl || url === preloadedUrl || typeof Image === 'undefined')
    return

  preloadedUrl = url

  const img = new Image()

  img.src = url
}

async function open() {
  const dialog = lightboxRef.value
  if (!props.canZoom || !dialog)
    return

  dialog.removeAttribute('data-closing')
  lightboxOpen.value = true
  await nextTick()

  if (!props.canZoom)
    return

  syncZoomOriginVars()
  if (!dialog.open)
    dialog.showModal()
}

async function close() {
  const dialog = lightboxRef.value
  if (!dialog?.open || dialog.hasAttribute('data-closing'))
    return

  syncZoomOriginVars()

  if (!supportsTopLayerExit()) {
    dialog.setAttribute('data-closing', '')

    const animations = dialog.getAnimations({ subtree: true })
    if (animations.length > 0) {
      await Promise.race([
        Promise.allSettled(animations.map(a => a.finished)),
        new Promise(resolve => setTimeout(resolve, 600)),
      ])
    }

    if (!dialog.hasAttribute('data-closing'))
      return

    dialog.removeAttribute('data-closing')
  }

  if (dialog.open)
    dialog.close()
}

async function onLightboxClose() {
  const dialog = lightboxRef.value

  lightboxPressedBackdrop = false
  if (dialog) {
    dialog.removeAttribute('data-closing')
    dialog.returnValue = ''

    const animations = dialog.getAnimations({ subtree: true })
    if (animations.length > 0) {
      await Promise.race([
        Promise.allSettled(animations.map(a => a.finished)),
        new Promise(resolve => setTimeout(resolve, 600)),
      ])
    }
  }

  if (!dialog?.open)
    lightboxOpen.value = false
}

function onLightboxPointerDown(event) {
  lightboxPressedBackdrop = isLightboxBackdropTarget(event.target)
}

function onLightboxPointerUp(event) {
  if (lightboxPressedBackdrop && isLightboxBackdropTarget(event.target))
    close()

  lightboxPressedBackdrop = false
}

watch(() => props.canZoom, ok => {
  if (!ok && (lightboxOpen.value || lightboxRef.value?.open)) {
    lightboxRef.value?.removeAttribute('data-closing')
    if (lightboxRef.value?.open)
      lightboxRef.value.close()
    lightboxOpen.value = false
  }
})

onBeforeUnmount(() => {
  lightboxRef.value?.removeAttribute('data-closing')
  if (lightboxRef.value?.open)
    lightboxRef.value.close()
  lightboxOpen.value = false
})

defineExpose({ open, close, preload })
</script>

<template>
  <dialog
    ref="lightboxRef"
    closedby="any"
    aria-labelledby="media-lightbox-title"
    class="media-lightbox"
    @cancel.prevent="close"
    @close="onLightboxClose"
    @pointerdown="onLightboxPointerDown"
    @pointerup="onLightboxPointerUp"
  >
    <div
      v-if="lightboxOpen && imageUrl"
      class="media-lightbox-shell"
    >
      <div class="media-lightbox-toolbar">
        <div class="d-flex align-center gap-3 media-lightbox-meta">
          <h2
            id="media-lightbox-title"
            class="text-subtitle-1 font-weight-medium text-white text-truncate ma-0"
          >
            {{ title || 'Xem trước ảnh' }}
          </h2>
          <span
            v-if="dimensionsText !== '—'"
            class="text-caption flex-shrink-0 media-lightbox-dims"
          >
            {{ dimensionsText }}
          </span>
        </div>

        <button
          type="button"
          class="media-lightbox-close"
          aria-label="Đóng xem toàn màn hình"
          autofocus
          @click="close"
        >
          <VIcon
            icon="tabler-x"
            size="20"
          />
        </button>
      </div>

      <div
        ref="lightboxStageRef"
        class="media-lightbox-stage"
      >
        <img
          :src="imageUrl"
          :alt="alt || title || ''"
          class="media-lightbox-img"
        >
      </div>
    </div>
  </dialog>
</template>

<!-- Giữ @starting-style & top-layer modal <dialog> ở phạm vi unscoped theo chuẩn top-layer transition -->
<style lang="scss">
.media-lightbox {
  padding: 0;
  border: 0;
  margin: 0;
  background: transparent;
  color: #fff;
  inset: 0;
  max-block-size: none;
  max-inline-size: none;
  opacity: 0;
  transition-behavior: allow-discrete;
  transition-duration: 0.28s;
  transition-property: opacity, display, overlay;
  transition-timing-function: cubic-bezier(0.22, 1, 0.36, 1);
}

.media-lightbox[open] {
  display: block;
  block-size: 100%;
  inline-size: 100%;
}

.media-lightbox[open]:where(:not([data-closing])) {
  opacity: 1;
}

@starting-style {
  .media-lightbox[open]:where(:not([data-closing])) {
    opacity: 0;
  }
}

.media-lightbox:modal {
  overscroll-behavior: contain;
}

.media-lightbox::backdrop {
  overflow: hidden;
  backdrop-filter: blur(0);
  background-color: rgba(10, 12, 16, 0%);
  overscroll-behavior: contain;
  transition-behavior: allow-discrete;
  transition-duration: 0.28s;
  transition-property: background-color, backdrop-filter, display, overlay;
  transition-timing-function: cubic-bezier(0.22, 1, 0.36, 1);
}

.media-lightbox[open]:where(:not([data-closing]))::backdrop {
  backdrop-filter: blur(4px);
  background-color: rgba(10, 12, 16, 90%);
}

@starting-style {
  .media-lightbox[open]:where(:not([data-closing]))::backdrop {
    backdrop-filter: blur(0);
    background-color: rgba(10, 12, 16, 0%);
  }
}

.media-lightbox-shell {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  inline-size: 100%;
}

.media-lightbox-toolbar {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  background: linear-gradient(to bottom, rgba(0, 0, 0, 65%), transparent);
  gap: 16px;
  opacity: 0;
  padding-block: 12px;
  padding-inline: 20px;
  transition: opacity 0.22s cubic-bezier(0.22, 1, 0.36, 1), transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
}

.media-lightbox-meta {
  min-inline-size: 0;
}

.media-lightbox-dims {
  color: rgba(255, 255, 255, 72%);
}

.media-lightbox-close {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 25%);
  border-radius: 999px;
  background: rgba(255, 255, 255, 14%);
  block-size: 36px;
  color: #fff;
  cursor: pointer;
  inline-size: 36px;
  transition: background 0.15s ease;
}

.media-lightbox-close:hover {
  background: rgba(255, 255, 255, 28%);
}

.media-lightbox-close:focus-visible {
  outline: 2px solid #fff;
  outline-offset: 2px;
}

.media-lightbox-stage {
  display: flex;
  flex: 1 1 0;
  align-items: center;
  justify-content: center;
  min-block-size: 0;
  padding-block: 12px 24px;
  padding-inline: 24px;
}

.media-lightbox-img {
  display: block;
  border-radius: 4px;
  box-shadow: 0 12px 40px rgba(0, 0, 0, 50%);
  max-block-size: 100%;
  max-inline-size: 100%;
  object-fit: contain;
  opacity: 0;
  transition: opacity 0.2s ease, transform 0.34s cubic-bezier(0.22, 1, 0.36, 1);
}

.media-lightbox[open]:where(:not([data-closing])) .media-lightbox-toolbar,
.media-lightbox[open]:where(:not([data-closing])) .media-lightbox-img {
  opacity: 1;
}

@starting-style {
  .media-lightbox[open]:where(:not([data-closing])) .media-lightbox-toolbar,
  .media-lightbox[open]:where(:not([data-closing])) .media-lightbox-img {
    opacity: 0;
  }
}

@media (prefers-reduced-motion: no-preference) {
  .media-lightbox-toolbar {
    transform: translateY(-10px);
  }

  .media-lightbox-img {
    transform: translate3d(var(--zoom-x, 0), var(--zoom-y, 24px), 0) scale(var(--zoom-scale, 0.88));
  }

  .media-lightbox[open]:where(:not([data-closing])) .media-lightbox-toolbar {
    transform: translateY(0);
  }

  .media-lightbox[open]:where(:not([data-closing])) .media-lightbox-img {
    transform: translate3d(0, 0, 0) scale(1);
  }

  @starting-style {
    .media-lightbox[open]:where(:not([data-closing])) .media-lightbox-toolbar {
      transform: translateY(-10px);
    }

    .media-lightbox[open]:where(:not([data-closing])) .media-lightbox-img {
      transform: translate3d(var(--zoom-x, 0), var(--zoom-y, 24px), 0) scale(var(--zoom-scale, 0.88));
    }
  }
}

@media (prefers-reduced-motion: reduce) {
  .media-lightbox,
  .media-lightbox::backdrop,
  .media-lightbox-toolbar,
  .media-lightbox-img {
    transition-duration: 0.1s;
  }
}
</style>
