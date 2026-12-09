<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Thông tin" bên trong `VisualStyleDetailDialog.vue`.
  =====================================================================

  Hiển thị thông tin tổng quan hồ sơ Visual Style:
  - Cảnh báo lỗi giải mã gần nhất (nếu trạng thái `failed`).
  - Mô tả, tỷ lệ khung hình, danh mục và thẻ phân loại.
  - Quy tắc chủ thể (bảo toàn / cấm xuất hiện), ràng buộc chất ảnh
  và Negative Prompt mặc định.
  - Prompt tham chiếu kèm nút sao chép.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Computed: categoriesList, tagsList.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `styleItem` (Object card đã map).
  - OUTPUT: Emit `copy(text, label)` khi người dùng bấm sao chép prompt.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  styleItem: {
    type: Object,
    required: true,
  },
})

const emit = defineEmits(['copy'])

const categoriesList = computed(() => {
  return Array.isArray(props.styleItem?.categories) ? props.styleItem.categories : []
})

const tagsList = computed(() => {
  if (Array.isArray(props.styleItem?.tags))
    return props.styleItem.tags

  if (Array.isArray(props.styleItem?.categories))
    return []

  return Array.isArray(props.styleItem?.taxonomyTags) ? props.styleItem.taxonomyTags : []
})
</script>

<template>
  <div>
    <VAlert
      v-if="styleItem.status === 'failed' && styleItem.lastError"
      type="error"
      variant="tonal"
      class="mb-5"
    >
      <div class="text-body-2 font-weight-medium mb-1">
        Lần giải mã gần nhất thất bại
      </div>
      <div class="text-body-2">
        {{ styleItem.lastError }}
      </div>
    </VAlert>

    <!-- 1. Mô tả & Phân loại -->
    <div class="border rounded pa-4 mb-5">
      <div class="text-subtitle-1 font-weight-medium mb-2">
        Tổng quan phong cách
      </div>
      <div class="text-body-1 mb-3">
        {{ styleItem.description }}
      </div>
      <div
        v-if="styleItem.aspectRatios.length || categoriesList.length || tagsList.length"
        class="d-flex flex-wrap gap-2"
      >
        <VChip
          v-for="ratio in styleItem.aspectRatios"
          :key="ratio"
          size="small"
          variant="tonal"
          color="primary"
        >
          {{ ratio }}
        </VChip>
        <VChip
          v-for="cat in categoriesList"
          :key="`cat-${cat}`"
          size="small"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-folder"
        >
          {{ cat }}
        </VChip>
        <VChip
          v-for="tag in tagsList"
          :key="`tag-${tag}`"
          size="small"
          variant="tonal"
          color="secondary"
        >
          #{{ tag }}
        </VChip>
      </div>
    </div>

    <!-- 2. Quy tắc chủ thể & Loại trừ -->
    <div class="border rounded pa-4 mb-5">
      <div class="text-subtitle-1 font-weight-medium mb-3">
        Quy tắc chủ thể &amp; Loại trừ
      </div>

      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <div class="text-caption text-info font-weight-medium mb-2">
            Yếu tố cần bảo toàn
          </div>
          <div
            v-if="styleItem.dna.subjectRules.preserve.length"
            class="d-flex flex-wrap gap-2 mb-3"
          >
            <VChip
              v-for="rule in styleItem.dna.subjectRules.preserve"
              :key="`p-${rule}`"
              size="small"
              color="info"
              variant="tonal"
            >
              {{ rule }}
            </VChip>
          </div>
          <div
            v-else
            class="text-body-2 text-medium-emphasis mb-3"
          >
            Chưa thiết lập quy tắc bảo toàn.
          </div>
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <div class="text-caption text-error font-weight-medium mb-2">
            Yếu tố cấm xuất hiện
          </div>
          <div
            v-if="styleItem.dna.subjectRules.forbidden.length"
            class="d-flex flex-wrap gap-2 mb-3"
          >
            <VChip
              v-for="rule in styleItem.dna.subjectRules.forbidden"
              :key="`f-${rule}`"
              size="small"
              color="error"
              variant="tonal"
            >
              {{ rule }}
            </VChip>
          </div>
          <div
            v-else
            class="text-body-2 text-medium-emphasis mb-3"
          >
            Chưa thiết lập quy tắc cấm xuất hiện.
          </div>
        </VCol>
      </VRow>

      <VDivider class="my-3" />

      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <div class="text-caption text-medium-emphasis mb-1">
            Ràng buộc chất ảnh tổng thể
          </div>
          <div class="text-body-2">
            {{ styleItem.dna.styleConstraints || 'Chưa thiết lập ràng buộc bổ sung.' }}
          </div>
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <div class="text-caption text-medium-emphasis mb-1">
            Negative Prompt mặc định
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ styleItem.negativePrompt || 'Chưa thiết lập Negative Prompt riêng.' }}
          </div>
        </VCol>
      </VRow>
    </div>

    <!-- 3. Prompt tham chiếu (nếu hồ sơ đã có) -->
    <div
      v-if="styleItem.compiledPromptPreview"
      class="border rounded pa-4"
    >
      <div class="d-flex align-center justify-space-between gap-2 mb-2">
        <span class="text-subtitle-1 font-weight-medium">
          Prompt tham chiếu
        </span>
        <VBtn
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-copy"
          @click="emit('copy', styleItem.compiledPromptPreview, 'Prompt tham chiếu')"
        >
          Sao chép
        </VBtn>
      </div>
      <div class="text-body-2 prompt-block">
        {{ styleItem.compiledPromptPreview }}
      </div>
    </div>
  </div>
</template>

<style scoped>
.prompt-block {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
