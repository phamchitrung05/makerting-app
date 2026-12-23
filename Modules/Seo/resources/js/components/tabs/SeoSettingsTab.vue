<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "SEO & Metadata" thuộc `Modules/Seo` (`SeoSettingsTab`).
  =====================================================================
  - Kết nối trực tiếp nhóm cài đặt `seo` (`SeoSettings`) qua `useSettingsGroup('seo')`.
  - Dùng `VSkeletonLoader` khi tải lần đầu để không bị nháy disable hàng loạt input.
  - Gồm đầy đủ trường chuẩn SEO Google:
  1. Live Google SERP Preview & Social Share Preview.
  2. SEO Trang chủ (`home_title`, `home_description`, `home_keywords`).
  3. Quy tắc tiêu đề (`title_template`), Admin tab title & Canonical gốc.
  4. Open Graph & Twitter Card (ảnh chia sẻ qua `MediaPickerDialog`).
  5. Robots (`global_index`, `global_follow`, `admin_index`, `admin_follow`) & Schema.org.
  6. Ghi đè SEO riêng theo từng đường dẫn trang / bài viết (`page_overrides`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, ref, shallowRef } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import { useSettingsGroup } from '@modules/Settings/resources/js/composables/useSettingsGroup'

const {
  form,
  loading,
  saving,
  conflict,
  errors,
  snack,
  load,
  save,
} = useSettingsGroup('seo')

const ogImagePicker = ref(null)
const hasLoadedOnce = shallowRef(false)

const ogTypeOptions = [
  { title: 'Website (website)', value: 'website' },
  { title: 'Bài viết (article)', value: 'article' },
]

const twitterCardOptions = [
  { title: 'Ảnh lớn (summary_large_image)', value: 'summary_large_image' },
  { title: 'Ảnh vuông nhỏ (summary)', value: 'summary' },
]

const overrideRobotsOptions = [
  { title: 'Dùng mặc định toàn site', value: '' },
  { title: 'Cho phép index & follow (index, follow)', value: 'index, follow' },
  { title: 'Không index, có follow (noindex, follow)', value: 'noindex, follow' },
  { title: 'Có index, không follow (index, nofollow)', value: 'index, nofollow' },
  { title: 'Chặn hoàn toàn (noindex, nofollow)', value: 'noindex, nofollow' },
]

const schemaTypeOptions = [
  { title: 'Doanh nghiệp địa phương (LocalBusiness)', value: 'LocalBusiness' },
  { title: 'Tổ chức / Công ty (Organization)', value: 'Organization' },
  { title: 'Cửa hàng (Store)', value: 'Store' },
  { title: 'Website (WebSite)', value: 'WebSite' },
]

const pagePresets = [
  { label: 'Giới thiệu', path: '/gioi-thieu' },
  { label: 'Sản phẩm', path: '/san-pham' },
  { label: 'Blog / Bài viết', path: '/blog' },
  { label: 'Liên hệ', path: '/lien-he' },
]

const pageOverrides = computed({
  get: () => (Array.isArray(form.value.page_overrides) ? form.value.page_overrides : []),
  set: val => {
    form.value.page_overrides = val
  },
})

const homeTitleLength = computed(() => String(form.value.home_title || '').trim().length)
const homeDescLength = computed(() => String(form.value.home_description || '').trim().length)

const titleHintColor = computed(() => {
  const len = homeTitleLength.value
  if (len === 0)
    return 'secondary'
  if (len >= 40 && len <= 65)
    return 'success'

  return 'warning'
})

const descHintColor = computed(() => {
  const len = homeDescLength.value
  if (len === 0)
    return 'secondary'
  if (len >= 110 && len <= 165)
    return 'success'

  return 'warning'
})

const previewTitle = computed(() =>
  String(form.value.home_title || 'Malibu Print — Thiết kế & In ấn chuyên nghiệp').trim(),
)

const previewDescription = computed(() =>
  String(
    form.value.home_description
    || form.value.default_description
    || 'Chưa nhập mô tả SEO cho trang chủ.',
  ).trim(),
)

const previewUrl = computed(() => {
  const base = String(form.value.canonical_base_url || 'https://malibuprint.cloud')
    .trim()
    .replace(/\/$/, '')

  return `${base}/`
})

const previewHost = computed(() => {
  try {
    return new URL(previewUrl.value).hostname
  } catch {
    return 'malibuprint.cloud'
  }
})

function openOgImagePicker() {
  ogImagePicker.value?.open?.()
}

function onSelectOgImage(asset) {
  const item = Array.isArray(asset) ? asset[0] : asset
  if (!item)
    return

  form.value.og_image_media_id = item.id ?? null
  form.value.default_og_image_url = item.url ?? ''
}

function clearOgImage() {
  form.value.og_image_media_id = null
  form.value.default_og_image_url = ''
}

function addPageOverride(preset = null) {
  const current = [...pageOverrides.value]
  if (preset && current.some(row => String(row?.path || '').trim() === preset.path))
    return

  current.push({
    path: preset?.path || '/',
    title: '',
    description: '',
    keywords: '',
    canonical_url: '',
    og_image_url: '',
    robots: '',
    enabled: true,
  })
  pageOverrides.value = current
}

function removePageOverride(index) {
  const current = [...pageOverrides.value]

  current.splice(index, 1)
  pageOverrides.value = current
}

const saveSettings = async () => {
  form.value.page_overrides = pageOverrides.value
    .filter(item => String(item?.path || '').trim() !== '')
    .map(item => {
      const rawPath = String(item.path || '').trim()
      const normalizedPath = rawPath.startsWith('/') ? rawPath : `/${rawPath}`

      return {
        path: normalizedPath.length > 1 ? normalizedPath.replace(/\/+$/, '') : '/',
        title: String(item.title || '').trim(),
        description: String(item.description || '').trim(),
        keywords: String(item.keywords || '').trim(),
        canonical_url: String(item.canonical_url || '').trim(),
        og_image_url: String(item.og_image_url || '').trim(),
        robots: String(item.robots || '').trim(),
        enabled: item.enabled !== false,
      }
    })

  return await save()
}

onMounted(async () => {
  await load()
  hasLoadedOnce.value = true
})

defineExpose({ saveSettings })
</script>

<template>
  <!-- Skeleton gọn khi nạp dữ liệu lần đầu để không bị nháy disable input -->
  <div
    v-if="loading && !hasLoadedOnce"
    class="d-flex flex-column gap-6"
  >
    <VCard>
      <VCardText>
        <VSkeletonLoader type="heading, text, text" />
      </VCardText>
    </VCard>
    <VCard>
      <VCardText>
        <VSkeletonLoader type="heading, paragraph, paragraph" />
      </VCardText>
    </VCard>
    <VCard>
      <VCardText>
        <VSkeletonLoader type="heading, list-item-two-line@2" />
      </VCardText>
    </VCard>
  </div>

  <div
    v-else
    class="d-flex flex-column gap-6"
  >
    <VAlert
      v-if="conflict"
      type="warning"
      variant="tonal"
      border="start"
      text="Cài đặt SEO đã được người khác cập nhật. Vui lòng tải lại trang trước khi lưu để tránh ghi đè."
    />

    <!-- Live Google SERP Preview -->
    <VCard
      title="Xem trước trên Google (SERP Preview)"
      subtitle="Quản lý tập trung tại module SEO (group 'seo') — dùng chung cho trang chủ, trang con và bài viết."
    >
      <VCardText>
        <div class="seo-serp-box pa-4 rounded-lg">
          <div class="d-flex align-center gap-2 mb-1">
            <img
              src="/favicon-64.png?v=3"
              alt="Favicon"
              class="seo-serp-favicon"
            >
            <div class="min-w-0">
              <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate">
                {{ previewHost }}
              </div>
              <div class="text-caption text-medium-emphasis text-truncate">
                {{ previewUrl }}
              </div>
            </div>
          </div>
          <div class="seo-serp-title text-truncate">
            {{ previewTitle }}
          </div>
          <div class="seo-serp-desc">
            {{ previewDescription }}
          </div>
        </div>
      </VCardText>
    </VCard>

    <!-- 1. SEO Trang chủ -->
    <VCard
      title="1. SEO Trang chủ (Homepage)"
      subtitle="Áp dụng trực tiếp cho đường dẫn gốc / của website công khai."
    >
      <VCardText>
        <VRow>
          <VCol cols="12">
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-body-2 font-weight-medium">Tiêu đề SEO Trang chủ (&lt;title&gt;)</span>
              <VChip
                size="x-small"
                variant="tonal"
                :color="titleHintColor"
              >
                {{ homeTitleLength }} / 60 ký tự khuyến nghị
              </VChip>
            </div>
            <AppTextField
              v-model="form.home_title"
              placeholder="Ví dụ: Malibu Print — Thiết kế & In ấn bao bì, tem nhãn chuyên nghiệp"
              :error-messages="errors.home_title"
              counter="120"
            />
          </VCol>

          <VCol cols="12">
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-body-2 font-weight-medium">Mô tả SEO Trang chủ (meta description)</span>
              <VChip
                size="x-small"
                variant="tonal"
                :color="descHintColor"
              >
                {{ homeDescLength }} / 160 ký tự khuyến nghị
              </VChip>
            </div>
            <AppTextarea
              v-model="form.home_description"
              placeholder="Mô tả ngắn gọn dịch vụ nổi bật, khu vực phục vụ và lời kêu gọi hành động..."
              rows="3"
              auto-grow
              :error-messages="errors.home_description"
              counter="320"
            />
          </VCol>

          <VCol cols="12">
            <AppTextField
              v-model="form.home_keywords"
              label="Từ khóa chính (meta keywords — tùy chọn)"
              placeholder="in tem nhãn, in ly nhựa, thiết kế bao bì, malibu print"
              :error-messages="errors.home_keywords"
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- 2. Quy tắc tiêu đề & toàn site -->
    <VCard
      title="2. Quy tắc tiêu đề &amp; Mặc định toàn site"
      subtitle="Đồng bộ trực tiếp với SeoMetadataService cho các bài viết Blog, sản phẩm và trang con."
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="form.title_template"
              label="Mẫu tiêu đề trang con / bài viết"
              placeholder="%title% | %site_name%"
              hint="Hỗ trợ biến %title% và %site_name%."
              persistent-hint
              :error-messages="errors.title_template"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppTextField
              v-model="form.admin_title"
              label="Tiêu đề tab trang Quản trị (/admin)"
              placeholder="Quản trị — Malibu Print"
              :error-messages="errors.admin_title"
            />
          </VCol>

          <VCol cols="12">
            <AppTextField
              v-model="form.canonical_base_url"
              label="URL gốc chuẩn Canonical"
              placeholder="https://malibuprint.cloud"
              hint="Để trống sẽ dùng Địa chỉ website (Thông tin chung) hoặc domain hiện tại."
              persistent-hint
              :error-messages="errors.canonical_base_url"
            />
          </VCol>

          <VCol cols="12">
            <AppTextarea
              v-model="form.default_description"
              label="Mô tả SEO mặc định toàn site"
              placeholder="Dùng làm mô tả dự phòng khi trang con hoặc bài viết chưa nhập mô tả riêng."
              rows="2"
              auto-grow
              :error-messages="errors.default_description"
              counter="500"
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- 3. Open Graph & Twitter Card -->
    <VCard
      title="3. Chia sẻ Mạng xã hội (Open Graph &amp; Twitter Card)"
      subtitle="Quyết định ảnh đại diện, tiêu đề và định dạng khi gửi link lên Facebook, Zalo, X/Twitter."
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <div class="text-body-2 font-weight-medium mb-2">
              Ảnh đại diện chia sẻ (OG Image — chuẩn 1200×630 px)
            </div>
            <div class="seo-og-box rounded-lg d-flex align-center justify-center overflow-hidden mb-3">
              <img
                v-if="form.default_og_image_url"
                :src="form.default_og_image_url"
                alt="OG Image preview"
                class="seo-og-img"
              >
              <div
                v-else
                class="text-center pa-4 text-medium-emphasis"
              >
                <VIcon
                  icon="tabler-photo-plus"
                  size="28"
                  class="mb-1 d-block mx-auto opacity-60"
                />
                <span class="text-caption">Chưa chọn ảnh chia sẻ (khuyên dùng 1200×630 px)</span>
              </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
              <VBtn
                variant="tonal"
                color="primary"
                size="small"
                prepend-icon="tabler-photo"
                @click="openOgImagePicker"
              >
                Chọn ảnh từ thư viện
              </VBtn>
              <VBtn
                v-if="form.default_og_image_url"
                variant="text"
                color="error"
                size="small"
                prepend-icon="tabler-trash"
                @click="clearOgImage"
              >
                Xóa ảnh
              </VBtn>
            </div>
            <AppTextField
              v-model="form.default_og_image_url"
              label="Hoặc dán URL ảnh OG trực tiếp"
              placeholder="https://..."
              class="mt-3"
              :error-messages="errors.default_og_image_url"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <VRow>
              <VCol cols="12">
                <AppSelect
                  v-model="form.og_type"
                  :items="ogTypeOptions"
                  label="Loại nội dung (og:type)"
                  :error-messages="errors.og_type"
                />
              </VCol>
              <VCol cols="12">
                <AppTextField
                  v-model="form.og_locale"
                  label="Ngôn ngữ (og:locale)"
                  placeholder="vi_VN"
                  :error-messages="errors.og_locale"
                />
              </VCol>
              <VCol cols="12">
                <AppSelect
                  v-model="form.twitter_card"
                  :items="twitterCardOptions"
                  label="Kiểu Twitter Card"
                  :error-messages="errors.twitter_card"
                />
              </VCol>
              <VCol cols="12">
                <AppTextField
                  v-model="form.twitter_site"
                  label="Tài khoản X/Twitter (twitter:site)"
                  placeholder="@malibuprint"
                  :error-messages="errors.twitter_site"
                />
              </VCol>
            </VRow>
          </VCol>
        </VRow>

        <div class="seo-social-preview rounded-lg mt-4 pa-3 d-flex align-center gap-3">
          <div class="seo-social-thumb flex-shrink-0 rounded overflow-hidden d-flex align-center justify-center">
            <img
              v-if="form.default_og_image_url"
              :src="form.default_og_image_url"
              alt="Social preview"
            >
            <VIcon
              v-else
              icon="tabler-world"
              size="22"
              class="text-disabled"
            />
          </div>
          <div class="min-w-0">
            <div class="text-caption text-uppercase text-disabled">
              {{ previewHost }}
            </div>
            <div class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">
              {{ previewTitle }}
            </div>
            <div class="text-caption text-medium-emphasis text-truncate">
              {{ previewDescription }}
            </div>
          </div>
        </div>
      </VCardText>
    </VCard>

    <!-- 4. Robots & Schema.org -->
    <VCard
      title="4. Lập chỉ mục Google (Robots) &amp; Dữ liệu cấu trúc (Schema.org)"
      subtitle="Điều khiển Googlebot toàn cục và xuất JSON-LD tự động vào <head>."
    >
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="6"
          >
            <div class="seo-switch-box pa-3 rounded-lg d-flex flex-column gap-2 h-100">
              <div class="text-subtitle-2 font-weight-semibold">
                Website công khai (Public)
              </div>
              <VSwitch
                v-model="form.global_index"
                color="success"
                inset
                density="compact"
                hide-details
                label="Cho phép Google lập chỉ mục (index)"
              />
              <VSwitch
                v-model="form.global_follow"
                color="success"
                inset
                density="compact"
                hide-details
                label="Cho phép Google đi theo liên kết (follow)"
              />
            </div>
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <div class="seo-switch-box pa-3 rounded-lg d-flex flex-column gap-2 h-100">
              <div class="text-subtitle-2 font-weight-semibold">
                Khu vực quản trị (/admin)
              </div>
              <VSwitch
                v-model="form.admin_index"
                color="warning"
                inset
                density="compact"
                hide-details
                label="Cho phép index /admin (khuyên tắt)"
              />
              <VSwitch
                v-model="form.admin_follow"
                color="warning"
                inset
                density="compact"
                hide-details
                label="Cho phép follow /admin (khuyên tắt)"
              />
            </div>
          </VCol>

          <VCol
            cols="12"
            md="6"
          >
            <AppSelect
              v-model="form.schema_org_type"
              :items="schemaTypeOptions"
              label="Loại Schema.org (JSON-LD)"
              :error-messages="errors.schema_org_type"
            />
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- 5. SEO riêng theo từng trang / bài viết -->
    <VCard
      title="5. SEO riêng theo từng trang / bài viết"
      subtitle="Ghi đè tiêu đề, mô tả, canonical hoặc ảnh OG cho từng URL cụ thể (ví dụ /gioi-thieu, /blog/ten-bai-viet)."
    >
      <VCardText>
        <div class="d-flex flex-wrap gap-2 mb-4">
          <VBtn
            v-for="preset in pagePresets"
            :key="preset.path"
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-plus"
            @click="addPageOverride(preset)"
          >
            {{ preset.label }} ({{ preset.path }})
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-plus"
            @click="addPageOverride(null)"
          >
            Thêm đường dẫn tùy chỉnh
          </VBtn>
        </div>

        <VAlert
          v-if="errors.page_overrides?.length"
          type="error"
          variant="tonal"
          class="mb-4"
        >
          {{ errors.page_overrides[0] }}
        </VAlert>

        <div
          v-if="pageOverrides.length === 0"
          class="text-center py-6 text-medium-emphasis rounded-lg seo-empty-box"
        >
          Chưa có cấu hình SEO riêng theo trang. Bạn có thể bấm nút mẫu phía trên để thêm nhanh.
        </div>

        <div
          v-else
          class="d-flex flex-column gap-4"
        >
          <div
            v-for="(row, index) in pageOverrides"
            :key="index"
            class="seo-override-row pa-4 rounded-lg"
          >
            <div class="d-flex align-center justify-space-between gap-2 mb-3 flex-wrap">
              <div class="d-flex align-center gap-2">
                <VChip
                  size="x-small"
                  color="primary"
                  variant="tonal"
                >
                  #{{ index + 1 }}
                </VChip>
                <span class="text-body-2 font-weight-semibold text-high-emphasis">
                  {{ row.path || '/duong-dan' }}
                </span>
              </div>
              <div class="d-flex align-center gap-2">
                <VSwitch
                  v-model="row.enabled"
                  density="compact"
                  hide-details
                  inset
                  color="success"
                  label="Bật"
                />
                <VBtn
                  icon="tabler-trash"
                  size="small"
                  variant="text"
                  color="error"
                  @click="removePageOverride(index)"
                />
              </div>
            </div>

            <VRow>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="row.path"
                  label="Đường dẫn URL (path)"
                  placeholder="/gioi-thieu"
                />
              </VCol>
              <VCol
                cols="12"
                md="8"
              >
                <AppTextField
                  v-model="row.title"
                  label="Tiêu đề SEO (<title>)"
                  placeholder="Giới thiệu — Malibu Print"
                />
              </VCol>
              <VCol cols="12">
                <AppTextarea
                  v-model="row.description"
                  label="Mô tả SEO (meta description)"
                  placeholder="Mô tả ngắn gọn 120–160 ký tự cho trang/bài viết này..."
                  rows="2"
                  auto-grow
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <AppSelect
                  v-model="row.robots"
                  :items="overrideRobotsOptions"
                  label="Robots riêng"
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="row.canonical_url"
                  label="Canonical URL riêng"
                  placeholder="https://..."
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <AppTextField
                  v-model="row.og_image_url"
                  label="URL ảnh OG riêng"
                  placeholder="https://..."
                />
              </VCol>
            </VRow>
          </div>
        </div>
      </VCardText>

      <VCardActions class="justify-end pa-4 pt-0">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="saving"
          @click="saveSettings"
        >
          Lưu cấu hình SEO
        </VBtn>
      </VCardActions>
    </VCard>

    <MediaPickerDialog
      ref="ogImagePicker"
      :allowed-kinds="['image']"
      title="Chọn ảnh chia sẻ Open Graph (1200×630 px)"
      @select="onSelectOgImage"
    />

    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="bottom end"
      timeout="3000"
    >
      {{ snack.text }}
    </VSnackbar>
  </div>
</template>

<style scoped lang="scss">
.seo-serp-box {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.seo-serp-favicon {
  inline-size: 22px;
  block-size: 22px;
  border-radius: 4px;
  object-fit: contain;
}

.seo-serp-title {
  color: #1a0dab;
  font-size: 1.15rem;
  font-weight: 500;
  line-height: 1.35;
}

.seo-serp-desc {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.875rem;
  line-height: 1.5;
  margin-block-start: 2px;
}

:global(.v-theme--dark) .seo-serp-title {
  color: #8ab4f8;
}

.seo-og-box {
  border: 1.5px dashed rgba(var(--v-border-color), var(--v-border-opacity));
  aspect-ratio: 1200 / 630;
  max-block-size: 190px;
  inline-size: 100%;
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.seo-og-img {
  inline-size: 100%;
  block-size: 100%;
  object-fit: cover;
}

.seo-social-preview {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.seo-social-thumb {
  inline-size: 72px;
  block-size: 48px;
  background: rgba(var(--v-theme-on-surface), 0.06);

  img {
    inline-size: 100%;
    block-size: 100%;
    object-fit: cover;
  }
}

.seo-switch-box,
.seo-override-row {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.seo-empty-box {
  border: 1px dashed rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
