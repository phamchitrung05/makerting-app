<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel Tối ưu SEO 5 tab hợp nhất trong một `VCard` duy nhất
  theo chuẩn Vuexy (`SeoMetaCard`).
  =====================================================================

  Gom toàn bộ header, thanh 5 tab (`SEO`, `Độ dễ đọc`, `Schema`,
  `Mạng xã hội`, `Nâng cao`) và nội dung các phân vùng vào chung một
  `VCard` duy nhất (không tách thành nhiều card rời), đồng nhất với
  `ProductInfoCard` và `ProductVariantsCard`.

  Chỉ sử dụng dữ liệu tĩnh từ `data/seoStaticData.js` — chưa kết nối API.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - resetStaticDemo(): Khôi phục toàn bộ form SEO về bộ dữ liệu mẫu tĩnh.
  - runStaticAiAnalyze(): Gợi ý tối ưu SEO tĩnh mẫu (chưa nối API).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : không (khởi tạo state cục bộ từ `createDefaultSeoForm()`).
  - OUTPUT: Một VCard duy nhất cho panel Tối ưu SEO chuẩn Vuexy; emit `aiAnalyze`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, shallowRef, watch } from 'vue'
import { SEO_MAIN_TABS, SEO_SCHEMA_TYPES, createDefaultSeoForm } from '../data/seoStaticData'
import { analyzeSeoReadability, buildLiveSchemaPreview, normalizeSchemaType } from '../utils/seoAudit'
import SeoAdvancedTab from './tabs/SeoAdvancedTab.vue'
import SeoMainTab from './tabs/SeoMainTab.vue'
import SeoReadabilityTab from './tabs/SeoReadabilityTab.vue'
import SeoSchemaTab from './tabs/SeoSchemaTab.vue'
import SeoSocialTab from './tabs/SeoSocialTab.vue'

const props = defineProps({
  modelValue: { type: Object, default: null },
  slug: { type: String, default: undefined },
  entityContext: { type: Object, default: null },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'update:slug', 'slugBlur', 'aiAnalyze'])

defineOptions({ name: 'SeoMetaCard' })

const activeMainTab = shallowRef('seo')
const seoForm = reactive(createDefaultSeoForm())

const isBoundMode = computed(() => props.modelValue !== null)

let syncingFromProps = false
let lastBackendJson = ''

/**
 * CHỨC NĂNG: Chuẩn hóa lỗi backend Laravel (hỗ trợ cả `seo.field` và `field`).
 * INPUT: rawErrors (Object). OUTPUT: Object.
 */
const normalizedErrors = computed(() => {
  const src = props.errors || {}
  const pick = key => src[`seo.${key}`] || src[key] || undefined

  return {
    focus_keyword: pick('focus_keyword'),
    seo_title: pick('seo_title'),
    seo_description: pick('seo_description'),
    canonical_url: pick('canonical_url'),
    og_title: pick('og_title'),
    og_description: pick('og_description'),
    og_image_id: pick('og_image_id'),
    slug: src.slug || undefined,
  }
})

const hasMainError = computed(() => Boolean(
  normalizedErrors.value.focus_keyword
  || normalizedErrors.value.seo_title
  || normalizedErrors.value.seo_description
  || normalizedErrors.value.slug,
))

const hasSocialError = computed(() => Boolean(
  normalizedErrors.value.og_title
  || normalizedErrors.value.og_description
  || normalizedErrors.value.og_image_id,
))

const hasAdvancedError = computed(() => Boolean(normalizedErrors.value.canonical_url))

const liveReadability = computed(() => (
  isBoundMode.value ? analyzeSeoReadability(props.entityContext || {}) : null
))

function stripText(value) {
  return String(value || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
}

function cleanNullable(value) {
  const str = String(value || '').trim()

  return str !== '' ? str : null
}

function resolveBaseDomain(ctx) {
  const prefix = String(ctx?.canonicalPrefix || '').replace(/^\/+|\/+$/g, '')
  let origin = String(ctx?.baseDomain || '').trim().replace(/\/+$/, '')

  if (!origin && typeof window !== 'undefined' && window.location?.origin)
    origin = window.location.origin

  if (!origin)
    return 'https://tiemnhame.vn/'

  return prefix ? `${origin}/${prefix}/` : `${origin}/`
}

function resolveFallbackTitle(ctx) {
  const title = String(ctx?.title || '').trim()
  if (!title)
    return ''

  const siteName = String(ctx?.siteName || '').trim() || 'Malibu Print'
  const template = String(ctx?.titleTemplate || '%title% | %site_name%')

  return template
    .replace('%title%', title)
    .replace('%site_name%', siteName)
    .trim()
}

function resolveFallbackDescription(ctx) {
  const shortDesc = String(ctx?.shortDescription || '').trim()
  if (shortDesc)
    return shortDesc.slice(0, 160)

  const desc = stripText(ctx?.description)

  return desc ? desc.slice(0, 160) : ''
}

function resolveSchemaTypeOption(schemaJson, ctx) {
  const typeFromJson = String(schemaJson?.['@type'] || '').trim()
  if (typeFromJson === 'BlogPosting' || typeFromJson === 'Article')
    return 'Article / BlogPosting'

  if (typeFromJson === 'Recipe')
    return 'Recipe (Công thức)'

  if (typeFromJson && SEO_SCHEMA_TYPES.includes(typeFromJson))
    return typeFromJson

  return ctx?.type === 'product' ? 'Product' : 'Article / BlogPosting'
}

function toBackendPayload() {
  const [rawIdx = 'index', rawFlw = 'follow'] = String(seoForm.robots || 'index, follow')
    .split(',')
    .map(s => s.trim())

  const selectedType = normalizeSchemaType(seoForm.schemaType)
  let schemaOrgJson = null

  if (seoForm.schemaEnabled) {
    const incomingSchema = props.modelValue?.schema_org_json
    const incomingType = normalizeSchemaType(incomingSchema?.['@type'])
    const isDefaultProductAuto = props.entityContext?.type === 'product' && selectedType === 'Product'

    if (incomingSchema && typeof incomingSchema === 'object' && incomingType === selectedType)
      schemaOrgJson = incomingSchema
    else if (!isDefaultProductAuto) {
      try {
        schemaOrgJson = JSON.parse(buildLiveSchemaPreview(seoForm, props.entityContext))
      } catch {
        schemaOrgJson = null
      }
    }
  }

  return {
    focus_keyword: cleanNullable(seoForm.focusKeyword),
    seo_title: cleanNullable(seoForm.seoTitle),
    seo_description: cleanNullable(seoForm.metaDescription),
    canonical_url: cleanNullable(seoForm.canonicalUrl),
    robots_index: rawIdx !== 'noindex',
    robots_follow: rawFlw !== 'nofollow',
    og_title: cleanNullable(seoForm.ogTitle),
    og_description: cleanNullable(seoForm.ogDescription),
    og_image_id: seoForm.ogImageId ? Number(seoForm.ogImageId) : null,
    og_image_url: cleanNullable(seoForm.ogImageUrl),
    schema_org_json: schemaOrgJson,
  }
}

function hydrateFromProps() {
  if (!isBoundMode.value)
    return

  syncingFromProps = true
  try {
    const mv = props.modelValue || {}
    const ctx = props.entityContext || {}

    seoForm.baseDomain = resolveBaseDomain(ctx)
    seoForm.fallbackTitle = resolveFallbackTitle(ctx)
    seoForm.fallbackDescription = resolveFallbackDescription(ctx)
    seoForm.fallbackOgImageUrl = String(ctx.thumbnailUrl || '').trim()

    seoForm.focusKeyword = mv.focus_keyword ?? ''
    seoForm.seoTitle = mv.seo_title ?? ''
    seoForm.metaDescription = mv.seo_description ?? ''
    seoForm.canonicalUrl = mv.canonical_url ?? ''

    const idxStr = mv.robots_index === false ? 'noindex' : 'index'
    const flwStr = mv.robots_follow === false ? 'nofollow' : 'follow'

    seoForm.robots = `${idxStr}, ${flwStr}`
    seoForm.ogTitle = mv.og_title ?? ''
    seoForm.ogDescription = mv.og_description ?? ''
    seoForm.ogImageId = mv.og_image_id ? Number(mv.og_image_id) : null
    seoForm.ogImageUrl = mv.og_image_url ?? ''
    seoForm.schemaEnabled = true
    seoForm.schemaType = resolveSchemaTypeOption(mv.schema_org_json, ctx)

    if (props.slug !== undefined)
      seoForm.slug = String(props.slug || '')

    lastBackendJson = JSON.stringify(toBackendPayload())
  } finally {
    syncingFromProps = false
  }
}

watch(
  [() => props.modelValue, () => props.slug, () => props.entityContext],
  () => {
    if (isBoundMode.value)
      hydrateFromProps()
  },
  { immediate: true, deep: true },
)

watch(
  seoForm,
  () => {
    if (!isBoundMode.value || syncingFromProps)
      return

    if (props.slug !== undefined && String(seoForm.slug || '') !== String(props.slug || ''))
      emit('update:slug', seoForm.slug)

    const payload = toBackendPayload()
    const nextJson = JSON.stringify(payload)
    if (nextJson !== lastBackendJson) {
      lastBackendJson = nextJson
      emit('update:modelValue', payload)
    }
  },
  { deep: true },
)

watch(
  normalizedErrors,
  () => {
    if (hasMainError.value)
      activeMainTab.value = 'seo'
    else if (hasSocialError.value)
      activeMainTab.value = 'social'
    else if (hasAdvancedError.value)
      activeMainTab.value = 'advanced'
  },
  { deep: true },
)

/**
 * CHỨC NĂNG: Điền gợi ý SEO nhanh từ nội dung sản phẩm (chế độ nối API) hoặc khôi phục mẫu (chế độ demo).
 * INPUT: không. OUTPUT: void.
 */
function handleQuickAction() {
  if (props.disabled)
    return

  if (!isBoundMode.value) {
    Object.assign(seoForm, createDefaultSeoForm())

    return
  }

  const ctx = props.entityContext || {}
  const titleFallback = resolveFallbackTitle(ctx)
  const descFallback = resolveFallbackDescription(ctx)

  if (!String(seoForm.focusKeyword || '').trim() && ctx.title)
    seoForm.focusKeyword = String(ctx.title).trim().split(/\s+/).slice(0, 5).join(' ').toLowerCase()

  if (!String(seoForm.seoTitle || '').trim() && titleFallback)
    seoForm.seoTitle = titleFallback.slice(0, 70)

  if (!String(seoForm.metaDescription || '').trim() && descFallback)
    seoForm.metaDescription = descFallback.slice(0, 160)

  if (!String(seoForm.ogTitle || '').trim() && (seoForm.seoTitle || ctx.title))
    seoForm.ogTitle = (seoForm.seoTitle || ctx.title).slice(0, 95)

  if (!String(seoForm.ogDescription || '').trim() && (seoForm.metaDescription || descFallback))
    seoForm.ogDescription = (seoForm.metaDescription || descFallback).slice(0, 200)
}

/**
 * CHỨC NĂNG: Kích hoạt sự kiện phân tích SEO bằng AI (chuẩn bị sẵn hook cho SEO Agent).
 * INPUT: không. OUTPUT: void.
 */
function triggerAiAnalyze() {
  if (props.disabled || props.loading)
    return

  if (!isBoundMode.value) {
    const defaults = createDefaultSeoForm()

    if (!String(seoForm.focusKeyword || '').trim())
      seoForm.focusKeyword = defaults.focusKeyword
    if (!String(seoForm.seoTitle || '').trim())
      seoForm.seoTitle = defaults.seoTitle
    if (!String(seoForm.slug || '').trim())
      seoForm.slug = defaults.slug
    if (!String(seoForm.metaDescription || '').trim())
      seoForm.metaDescription = defaults.metaDescription

    emit('aiAnalyze', { ...seoForm })

    return
  }

  emit('aiAnalyze', {
    seo: toBackendPayload(),
    slug: seoForm.slug,
    context: props.entityContext,
  })
}
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <template #prepend>
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
        >
          <VIcon icon="tabler-seo" />
        </VAvatar>
      </template>

      <template #title>
        Tối ưu SEO
      </template>

      <template #subtitle>
        Tối ưu hóa nội dung cho công cụ tìm kiếm và mạng xã hội; cải thiện thứ hạng và khả năng hiển thị.
      </template>

      <template #append>
        <div class="d-flex flex-wrap align-center gap-2">
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-sparkles"
            :loading="loading"
            :disabled="disabled"
            @click="triggerAiAnalyze"
          >
            AI Phân tích
          </VBtn>

          <VBtn
            variant="tonal"
            color="secondary"
            :prepend-icon="isBoundMode ? 'tabler-wand' : 'tabler-refresh'"
            :disabled="disabled || loading"
            @click="handleQuickAction"
          >
            {{ isBoundMode ? 'Điền từ nội dung' : 'Khôi phục mẫu' }}
          </VBtn>
        </div>
      </template>
    </VCardItem>

    <VTabs
      v-model="activeMainTab"
      color="primary"
      show-arrows
    >
      <VTab
        v-for="tab in SEO_MAIN_TABS"
        :key="tab.value"
        :value="tab.value"
      >
        <VIcon
          :icon="tab.icon"
          size="18"
          class="me-2"
        />
        <span>{{ tab.label }}</span>
        <VIcon
          v-if="(tab.value === 'seo' && hasMainError) || (tab.value === 'social' && hasSocialError) || (tab.value === 'advanced' && hasAdvancedError)"
          icon="tabler-alert-circle"
          size="16"
          color="error"
          class="ms-2"
        />
      </VTab>
    </VTabs>

    <VDivider />

    <VCardText>
      <VWindow
        v-model="activeMainTab"
        class="disable-tab-transition"
      >
        <VWindowItem
          value="seo"
          eager
        >
          <SeoMainTab
            v-model:seo-form="seoForm"
            :bound="isBoundMode"
            :entity-context="entityContext"
            :readability-score="liveReadability || undefined"
            :errors="normalizedErrors"
            :disabled="disabled"
            @slug-blur="emit('slugBlur')"
          />
        </VWindowItem>

        <VWindowItem
          value="readability"
          eager
        >
          <SeoReadabilityTab :readability="liveReadability" />
        </VWindowItem>

        <VWindowItem
          value="schema"
          eager
        >
          <SeoSchemaTab
            v-model:seo-form="seoForm"
            :bound="isBoundMode"
            :entity-context="entityContext"
            :disabled="disabled"
          />
        </VWindowItem>

        <VWindowItem
          value="social"
          eager
        >
          <SeoSocialTab
            v-model:seo-form="seoForm"
            :bound="isBoundMode"
            :errors="normalizedErrors"
            :disabled="disabled"
          />
        </VWindowItem>

        <VWindowItem
          value="advanced"
          eager
        >
          <SeoAdvancedTab
            v-model:seo-form="seoForm"
            :bound="isBoundMode"
            :errors="normalizedErrors"
            :disabled="disabled"
          />
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>
