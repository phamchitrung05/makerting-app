<script setup>
import { gsap } from 'gsap'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import malibuPrintLogo from '@images/malibu-print-logo.png'
import malibuPrintMark from '@images/malibu-print-mark.png'
import { layoutConfig } from '@layouts'
import {
  VerticalNavGroup,
  VerticalNavLink,
  VerticalNavSectionTitle,
} from '@layouts/components'
import { useLayoutConfigStore } from '@layouts/stores/config'
import { injectionKeyIsVerticalNavHovered } from '@layouts/symbols'

const props = defineProps({
  tag: {
    type: null,
    required: false,
    default: 'aside',
  },
  navItems: {
    type: null,
    required: true,
  },
  isOverlayNavActive: {
    type: Boolean,
    required: true,
  },
  toggleIsOverlayNavActive: {
    type: Function,
    required: true,
  },
})

const refNav = ref()
const isHovered = useElementHover(refNav)

provide(injectionKeyIsVerticalNavHovered, isHovered)

const configStore = useLayoutConfigStore()

const resolveNavItemComponent = item => {
  if ('heading' in item)
    return VerticalNavSectionTitle
  if ('children' in item)
    return VerticalNavGroup
  
  return VerticalNavLink
}

/*ℹ️ Close overlay side when route is changed
Close overlay vertical nav when link is clicked
*/
const route = useRoute()

watch(() => route.name, () => {
  props.toggleIsOverlayNavActive(false)
})

const isVerticalNavScrolled = ref(false)
const updateIsVerticalNavScrolled = val => isVerticalNavScrolled.value = val

const handleNavScroll = evt => {
  isVerticalNavScrolled.value = evt.target.scrollTop > 0
}

const hideTitleAndIcon = configStore.isVerticalNavMini(isHovered)
const logoFullRef = ref(null)
const logoMarkRef = ref(null)
let logoTimeline = null

function prefersReducedMotion() {
  return typeof window !== 'undefined'
    && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
}

function setLogoImmediate(isMini) {
  const fullEl = logoFullRef.value
  const markEl = logoMarkRef.value
  if (!fullEl || !markEl)
    return

  gsap.set(fullEl, {
    autoAlpha: isMini ? 0 : 1,
    x: isMini ? -10 : 0,
    scale: isMini ? 0.95 : 1,
    yPercent: -50,
  })
  gsap.set(markEl, {
    autoAlpha: isMini ? 1 : 0,
    x: isMini ? 0 : -6,
    scale: isMini ? 1 : 0.92,
    yPercent: -50,
  })
}

function animateLogo(isMini) {
  const fullEl = logoFullRef.value
  const markEl = logoMarkRef.value
  if (!fullEl || !markEl)
    return

  logoTimeline?.kill()

  if (prefersReducedMotion()) {
    setLogoImmediate(isMini)

    return
  }

  logoTimeline = gsap.timeline({ defaults: { overwrite: 'auto' } })

  if (isMini) {
    logoTimeline
      .to(fullEl, {
        autoAlpha: 0,
        x: -10,
        scale: 0.95,
        duration: 0.14,
        ease: 'power2.in',
      }, 0)
      .to(markEl, {
        autoAlpha: 1,
        x: 0,
        scale: 1,
        duration: 0.22,
        ease: 'power2.out',
      }, 0.06)
  } else {
    logoTimeline
      .to(markEl, {
        autoAlpha: 0,
        x: -6,
        scale: 0.92,
        duration: 0.12,
        ease: 'power2.in',
      }, 0)
      .to(fullEl, {
        autoAlpha: 1,
        x: 0,
        scale: 1,
        duration: 0.24,
        ease: 'power2.out',
      }, 0.04)
  }
}

watch(hideTitleAndIcon, isMini => {
  animateLogo(Boolean(isMini))
})

onMounted(() => {
  setLogoImmediate(Boolean(hideTitleAndIcon.value))
})

onBeforeUnmount(() => {
  logoTimeline?.kill()
  if (logoFullRef.value)
    gsap.killTweensOf(logoFullRef.value)
  if (logoMarkRef.value)
    gsap.killTweensOf(logoMarkRef.value)
})
</script>

<template>
  <Component
    :is="props.tag"
    ref="refNav"
    data-allow-mismatch
    class="layout-vertical-nav"
    :class="[
      {
        'overlay-nav': configStore.isLessThanOverlayNavBreakpoint,
        'hovered': isHovered,
        'visible': isOverlayNavActive,
        'scrolled': isVerticalNavScrolled,
      },
    ]"
  >
    <!-- 👉 Header -->
    <div class="nav-header">
      <slot name="nav-header">
        <RouterLink
          to="/admin"
          class="app-logo app-title-wrapper"
          aria-label="Malibu Print"
        >
          <img
            ref="logoFullRef"
            :src="malibuPrintLogo"
            alt="Malibu Print"
            class="app-logo-img"
          >
          <img
            ref="logoMarkRef"
            :src="malibuPrintMark"
            alt="Malibu Print"
            class="app-logo-mark"
          >
        </RouterLink>
        <!-- 👉 Vertical nav actions -->
        <!-- Show toggle collapsible in >md and close button in <md -->
        <div class="header-action">
          <Component
            :is="layoutConfig.app.iconRenderer || 'div'"
            v-show="configStore.isVerticalNavCollapsed"
            class="d-none nav-unpin"
            :class="configStore.isVerticalNavCollapsed && 'd-lg-block'"
            v-bind="layoutConfig.icons.verticalNavUnPinned"
            @click="configStore.isVerticalNavCollapsed = !configStore.isVerticalNavCollapsed"
          />
          <Component
            :is="layoutConfig.app.iconRenderer || 'div'"
            v-show="!configStore.isVerticalNavCollapsed"
            class="d-none nav-pin"
            :class="!configStore.isVerticalNavCollapsed && 'd-lg-block'"
            v-bind="layoutConfig.icons.verticalNavPinned"
            @click="configStore.isVerticalNavCollapsed = !configStore.isVerticalNavCollapsed"
          />
          <Component
            :is="layoutConfig.app.iconRenderer || 'div'"
            class="d-lg-none"
            v-bind="layoutConfig.icons.close"
            @click="toggleIsOverlayNavActive(false)"
          />
        </div>
      </slot>
    </div>
    <slot name="before-nav-items">
      <div class="vertical-nav-items-shadow" />
    </slot>
    <slot
      name="nav-items"
      :update-is-vertical-nav-scrolled="updateIsVerticalNavScrolled"
    >
      <PerfectScrollbar
        :key="String(configStore.isAppRTL)"
        tag="ul"
        class="nav-items"
        :options="{ wheelPropagation: false }"
        @ps-scroll-y="handleNavScroll"
      >
        <Component
          :is="resolveNavItemComponent(item)"
          v-for="(item, index) in navItems"
          :key="index"
          :item="item"
        />
      </PerfectScrollbar>
    </slot>
    <slot name="after-nav-items" />
  </Component>
</template>

<style lang="scss" scoped>
.app-logo {
  position: relative;
  display: flex;
  overflow: hidden;
  align-items: center;
  flex: 1 1 auto;
  block-size: 44px;
  min-inline-size: 36px;

  .app-logo-img,
  .app-logo-mark {
    position: absolute;
    display: block;
    flex-shrink: 0;
    block-size: 36px;
    inset-block-start: 50%;
    inset-inline-start: 0;
    object-fit: contain;
    transform-origin: left center;
    will-change: transform, opacity;
  }

  .app-logo-img {
    inline-size: 180px;
  }

  .app-logo-mark {
    inline-size: 36px;
    opacity: 0;
    visibility: hidden;
  }

  .app-logo-title {
    font-size: 1.375rem;
    font-weight: 700;
    letter-spacing: 0.25px;
    line-height: 1.5rem;
    text-transform: capitalize;
  }
}
</style>

<style lang="scss">
@use "@configured-variables" as variables;
@use "@layouts/styles/mixins";

.v-theme--dark .layout-vertical-nav .app-logo {
  .app-logo-img,
  .app-logo-mark {
    box-sizing: border-box;
    padding: 3px;
    border-radius: 6px;
    background: rgba(255, 255, 255, 0.94);
  }
}

// 👉 Vertical Nav
.layout-vertical-nav {
  position: fixed;
  z-index: variables.$layout-vertical-nav-z-index;
  display: flex;
  flex-direction: column;
  block-size: 100%;
  inline-size: variables.$layout-vertical-nav-width;
  inset-block-start: 0;
  inset-inline-start: 0;
  transition: inline-size 0.25s ease-in-out, box-shadow 0.25s ease-in-out;
  will-change: transform, inline-size;

  .nav-header {
    position: relative;
    display: flex;
    align-items: center;
    padding-inline: 5px 30px !important;

    .app-logo {
      transform: none !important;
    }

    .header-action {
      position: absolute;
      cursor: pointer;
      inset-block-start: 50%;
      inset-inline-end: 0;
      transform: translateY(-50%);
      transition: opacity 0.2s ease;

      @at-root {
        #{variables.$selector-vertical-nav-mini} .nav-header {
          margin-inline: 0 !important;
          padding-inline: 17px !important;

          .header-action {
            pointer-events: none;

            .nav-pin,
            .nav-unpin {
              display: none !important;
            }
          }
        }
      }
    }
  }

  .app-title-wrapper {
    margin-inline-end: auto;
  }

  .nav-items {
    block-size: 100%;

    // ℹ️ We no loner needs this overflow styles as perfect scrollbar applies it
    // overflow-x: hidden;

    // // ℹ️ We used `overflow-y` instead of `overflow` to mitigate overflow x. Revert back if any issue found.
    // overflow-y: auto;
  }

  .nav-item-title {
    overflow: hidden;
    margin-inline-end: auto;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  // 👉 Collapsed
  .layout-vertical-nav-collapsed & {
    &:not(.hovered) {
      inline-size: variables.$layout-vertical-nav-collapsed-width;
    }
  }
}

// Small screen vertical nav transition
@media (max-width: 1279px) {
  .layout-vertical-nav {
    &:not(.visible) {
      transform: translateX(-#{variables.$layout-vertical-nav-width});

      @include mixins.rtl {
        transform: translateX(variables.$layout-vertical-nav-width);
      }
    }

    transition: transform 0.25s ease-in-out;
  }
}
</style>
