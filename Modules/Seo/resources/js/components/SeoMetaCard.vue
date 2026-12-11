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
import { reactive, shallowRef } from 'vue'
import { SEO_MAIN_TABS, createDefaultSeoForm } from '../data/seoStaticData'
import SeoAdvancedTab from './tabs/SeoAdvancedTab.vue'
import SeoMainTab from './tabs/SeoMainTab.vue'
import SeoReadabilityTab from './tabs/SeoReadabilityTab.vue'
import SeoSchemaTab from './tabs/SeoSchemaTab.vue'
import SeoSocialTab from './tabs/SeoSocialTab.vue'

const emit = defineEmits(['aiAnalyze'])

defineOptions({ name: 'SeoMetaCard' })

const activeMainTab = shallowRef('seo')
const seoForm = reactive(createDefaultSeoForm())

/**
 * CHỨC NĂNG: Đặt lại dữ liệu form SEO về mẫu tĩnh mặc định ban đầu.
 * INPUT: không.
 * OUTPUT: void.
 */
function resetStaticDemo() {
  Object.assign(seoForm, createDefaultSeoForm())
}

/**
 * CHỨC NĂNG: Kích hoạt phân tích/tối ưu SEO mẫu bằng dữ liệu tĩnh (chưa nối API).
 * INPUT: không.
 * OUTPUT: void (emit `aiAnalyze` và điền mẫu tối ưu nếu thiếu).
 */
function runStaticAiAnalyze() {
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
            @click="runStaticAiAnalyze"
          >
            AI Phân tích
          </VBtn>

          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-refresh"
            @click="resetStaticDemo"
          >
            Khôi phục mẫu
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
          <SeoMainTab v-model:seo-form="seoForm" />
        </VWindowItem>

        <VWindowItem
          value="readability"
          eager
        >
          <SeoReadabilityTab />
        </VWindowItem>

        <VWindowItem
          value="schema"
          eager
        >
          <SeoSchemaTab v-model:seo-form="seoForm" />
        </VWindowItem>

        <VWindowItem
          value="social"
          eager
        >
          <SeoSocialTab v-model:seo-form="seoForm" />
        </VWindowItem>

        <VWindowItem
          value="advanced"
          eager
        >
          <SeoAdvancedTab v-model:seo-form="seoForm" />
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>
