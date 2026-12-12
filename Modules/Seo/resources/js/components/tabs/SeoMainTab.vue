<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab chính `SEO` bên trong `SeoMetaCard` — chỉ giữ các
  trường tối ưu On-page cốt lõi, không lặp lại field của các tab khác.
  =====================================================================

  - Cột trái (`lg="7"`): Thông tin SEO cơ bản (Từ khóa chính, Từ khóa liên
  quan, Tiêu đề SEO + tiến độ + 4 chip chèn biến nhanh, Đường dẫn Slug,
  Mô tả SEO + tiến độ). Các trường Schema, Mạng xã hội (OG/Twitter) và
  Kỹ thuật nâng cao (Canonical, Robots, Max snippet/image, Breadcrumb)
  được đặt riêng tại từng tab tương ứng.
  - Cột phải (`lg="5"`): `SeoSerpPreview` (Google mặc định) + `SeoAuditCard`
  (2 vòng tròn điểm SEO & Độ dễ đọc + checklist).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - titleLengthMeta / descriptionLengthMeta: Đo độ dài tiêu đề & mô tả SEO.
  - seoAuditChecks / seoScoreMeta: Tính điểm tròn 0–100 & checklist 6 tiêu chí.
  - addRelatedKeyword() / removeRelatedKeyword(idx): Thêm/xóa chip từ khóa liên quan.
  - appendTitleToken(tokenValue): Chèn biến mẫu vào Tiêu đề SEO.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `seoForm` model (Object dữ liệu tĩnh).
  - OUTPUT: Cập nhật hai chiều các trường SEO On-page cốt lõi trên `seoForm`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref } from 'vue'
import {
  SEO_READABILITY_STATIC_SCORE,
  SEO_TITLE_TOKENS,
} from '../../data/seoStaticData'
import {
  SEO_DESC_MAX,
  SEO_DESC_MIN,
  SEO_TITLE_MAX,
  SEO_TITLE_MIN,
  buildSeoAuditChecks,
  computeSeoScoreMeta,
  resolveSeoLengthMeta,
} from '../../utils/seoAudit'
import SeoAuditCard from '../SeoAuditCard.vue'
import SeoSerpPreview from '../SeoSerpPreview.vue'

const props = defineProps({
  bound: { type: Boolean, default: false },
  entityContext: { type: Object, default: null },
  readabilityScore: { type: Object, default: () => SEO_READABILITY_STATIC_SCORE },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['slugBlur'])

const seoForm = defineModel('seoForm', { type: Object, required: true })

defineOptions({ name: 'SeoMainTab' })

const newKeywordInput = ref('')

const titleLengthMeta = computed(() => resolveSeoLengthMeta(
  String(seoForm.value?.seoTitle || '').length,
  SEO_TITLE_MIN,
  SEO_TITLE_MAX,
  'tiêu đề SEO',
))

const descriptionLengthMeta = computed(() => resolveSeoLengthMeta(
  String(seoForm.value?.metaDescription || '').length,
  SEO_DESC_MIN,
  SEO_DESC_MAX,
  'mô tả SEO',
))

const seoAuditChecks = computed(() => buildSeoAuditChecks({
  focusKeyword: seoForm.value?.focusKeyword,
  title: seoForm.value?.seoTitle || seoForm.value?.fallbackTitle,
  description: seoForm.value?.metaDescription || seoForm.value?.fallbackDescription,
  slug: seoForm.value?.slug,
  ogImageUrl: seoForm.value?.ogImageUrl || seoForm.value?.fallbackOgImageUrl,
}))

const seoScoreMeta = computed(() => computeSeoScoreMeta(seoAuditChecks.value))

/**
 * CHỨC NĂNG: Phân giải giá trị chèn nhanh từ token + dữ liệu thực thể (nếu có).
 * INPUT: token ({ label, value }). OUTPUT: string.
 */
function resolveTokenValue(token) {
  if (!props.bound || !props.entityContext)
    return token.value

  if (token.value === '{{ten_san_pham}}')
    return String(props.entityContext.title || '').trim() || token.value

  if (token.value === '{{thuong_hieu}}')
    return String(props.entityContext.siteName || '').trim() || token.value

  if (token.value === '{{danh_muc}}')
    return String(props.entityContext.categoryLabel || '').trim() || token.value

  if (token.value === '{{gia_ban}}') {
    const price = Number(props.entityContext.price ?? 0)
    if (price > 0)
      return `${new Intl.NumberFormat('vi-VN').format(price)}đ`
  }

  return token.value
}

/**
 * CHỨC NĂNG: Thêm từ khóa liên quan vào danh sách tĩnh khi nhấn Enter.
 * INPUT: không (đọc `newKeywordInput`).
 * OUTPUT: void.
 */
function addRelatedKeyword() {
  const kw = String(newKeywordInput.value || '').trim()
  if (!kw)
    return

  if (!Array.isArray(seoForm.value.relatedKeywords))
    seoForm.value.relatedKeywords = []

  if (!seoForm.value.relatedKeywords.includes(kw))
    seoForm.value.relatedKeywords.push(kw)

  newKeywordInput.value = ''
}

/**
 * CHỨC NĂNG: Xóa từ khóa liên quan khỏi danh sách theo chỉ số.
 * INPUT: idx (number).
 * OUTPUT: void.
 */
function removeRelatedKeyword(idx) {
  if (!Array.isArray(seoForm.value.relatedKeywords))
    return

  seoForm.value.relatedKeywords.splice(idx, 1)
}

/**
 * CHỨC NĂNG: Chèn biến nhanh vào cuối Tiêu đề SEO trên dữ liệu mẫu tĩnh.
 * INPUT: tokenValue (string).
 * OUTPUT: void.
 */
function appendTitleToken(token) {
  const inserted = resolveTokenValue(token)
  const current = String(seoForm.value.seoTitle || '').trim()

  seoForm.value.seoTitle = current ? `${current} | ${inserted}` : inserted
}
</script>

<template>
  <VRow>
    <!-- Cột trái (7 phần): Thông tin SEO On-page cốt lõi -->
    <VCol
      cols="12"
      lg="7"
    >
      <div class="pa-4 rounded border bg-surface">
        <div class="d-flex align-center gap-2 mb-4">
          <VIcon
            icon="tabler-layers-intersect"
            color="primary"
            size="20"
          />
          <span class="text-subtitle-1 font-weight-medium">
            Thông tin SEO cơ bản
          </span>
        </div>

        <VRow>
          <VCol
            cols="12"
            :sm="bound ? 12 : 5"
          >
            <AppTextField
              v-model="seoForm.focusKeyword"
              label="Từ khóa chính"
              placeholder="Nhập từ khóa chính..."
              prepend-inner-icon="tabler-search"
              :disabled="disabled"
              :error-messages="errors.focus_keyword"
            />
          </VCol>

          <VCol
            v-if="!bound"
            cols="12"
            sm="7"
          >
            <VLabel class="text-body-2 mb-1 d-block">
              Từ khóa liên quan
            </VLabel>
            <div class="related-keywords-box px-3 py-2 rounded border d-flex align-center flex-wrap gap-2 bg-surface">
              <VChip
                v-for="(kw, idx) in seoForm.relatedKeywords"
                :key="`${kw}-${idx}`"
                size="x-small"
                color="primary"
                variant="tonal"
                closable
                @click:close="removeRelatedKeyword(idx)"
              >
                {{ kw }}
              </VChip>

              <input
                v-model="newKeywordInput"
                type="text"
                placeholder="+ Thêm (Enter)..."
                class="inline-kw-input text-body-2"
                @keyup.enter.prevent="addRelatedKeyword"
              >
            </div>
          </VCol>

          <VCol cols="12">
            <AppTextField
              v-model="seoForm.seoTitle"
              label="Tiêu đề SEO (SEO Title)"
              :placeholder="seoForm.fallbackTitle || 'Nhập tiêu đề hiển thị trên kết quả tìm kiếm...'"
              counter
              :maxlength="SEO_TITLE_MAX"
              :disabled="disabled"
              :error-messages="errors.seo_title"
            />
            <div class="mt-2">
              <VProgressLinear
                :model-value="titleLengthMeta.progress"
                :color="titleLengthMeta.color"
                height="4"
                rounded
                class="mb-1"
              />
              <div
                class="text-caption mb-2"
                :class="`text-${titleLengthMeta.color}`"
              >
                {{ titleLengthMeta.text }}
              </div>
              <div class="d-flex align-center flex-wrap gap-2">
                <VChip
                  v-for="token in SEO_TITLE_TOKENS"
                  :key="token.label"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                  class="cursor-pointer"
                  :disabled="disabled"
                  @click="appendTitleToken(token)"
                >
                  + {{ token.label }}
                </VChip>
              </div>
            </div>
          </VCol>

          <VCol cols="12">
            <AppTextField
              v-model="seoForm.slug"
              label="Đường dẫn (Slug)"
              placeholder="hop-giay-ivory-dung-my-pham"
              :prefix="seoForm.baseDomain"
              prepend-inner-icon="tabler-link"
              :disabled="disabled"
              :error-messages="errors.slug"
              @blur="emit('slugBlur')"
            />
          </VCol>

          <VCol cols="12">
            <AppTextarea
              v-model="seoForm.metaDescription"
              label="Mô tả SEO (Meta Description)"
              :placeholder="seoForm.fallbackDescription || 'Nhập mô tả hấp dẫn kêu gọi người dùng nhấp chuột...'"
              rows="4"
              counter
              :maxlength="SEO_DESC_MAX"
              :disabled="disabled"
              :error-messages="errors.seo_description"
            />
            <div class="mt-2">
              <VProgressLinear
                :model-value="descriptionLengthMeta.progress"
                :color="descriptionLengthMeta.color"
                height="4"
                rounded
                class="mb-1"
              />
              <div
                class="text-caption"
                :class="`text-${descriptionLengthMeta.color}`"
              >
                {{ descriptionLengthMeta.text }}
              </div>
            </div>
          </VCol>
        </VRow>
      </div>
    </VCol>

    <!-- Cột phải (5 phần): Xem trước kết quả hiển thị & 2 vòng tròn Đánh giá SEO / Độ dễ đọc -->
    <VCol
      cols="12"
      lg="5"
    >
      <div class="d-flex flex-column gap-4">
        <SeoSerpPreview
          :seo-form="seoForm"
          default-platform="google"
        />

        <SeoAuditCard
          :checks="seoAuditChecks"
          :score-meta="seoScoreMeta"
          :readability-score="readabilityScore"
        />
      </div>
    </VCol>
  </VRow>
</template>

<style scoped>
.related-keywords-box {
  min-block-size: 40px;
}

.inline-kw-input {
  flex: 1 1 80px;
  border: none;
  background: transparent;
  color: inherit;
  min-inline-size: 70px;
  outline: none;
}
</style>
