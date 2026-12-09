<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh tab trạng thái và bộ lọc tìm kiếm cho trang
  danh sách `VisualStyleList.vue`.
  =====================================================================

  Gom toàn bộ thanh lọc server-side vào một card thống nhất:
  - Thanh tiến trình tuyến tính trên cùng khi đang làm mới danh sách.
  - `VTabs` trạng thái kèm chip số đếm từ server.
  - 4 trường lọc: tìm kiếm tự do, tỷ lệ khung hình, nhóm ánh sáng và sắp xếp.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Sử dụng `defineModel` cho `status`, `search`, `ratio`, `lighting`, `sort`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `loading`, `statusTabs`, `aspectRatioOptions`, `lightingOptions`,
  `sortOptions` cùng 5 v-model (`status`, `search`, `ratio`, `lighting`, `sort`).
  - OUTPUT: Tự động emit `update:status`, `update:search`, `update:ratio`,
  `update:lighting`, `update:sort`.
  =====================================================================
-->
<script setup>
defineProps({
  loading: {
    type: Boolean,
    default: false,
  },
  statusTabs: {
    type: Array,
    default: () => [],
  },
  aspectRatioOptions: {
    type: Array,
    default: () => [],
  },
  lightingOptions: {
    type: Array,
    default: () => [],
  },
  sortOptions: {
    type: Array,
    default: () => [],
  },
})

const selectedStatus = defineModel('status', { type: String, default: 'all' })
const searchQuery = defineModel('search', { type: String, default: '' })
const selectedRatio = defineModel('ratio', { type: String, default: null })
const selectedLighting = defineModel('lighting', { type: String, default: null })
const sortBy = defineModel('sort', { type: String, default: 'newest' })
</script>

<template>
  <VCard class="mb-6">
    <VProgressLinear
      v-if="loading"
      indeterminate
      color="primary"
      height="2"
    />
    <VCardText>
      <VTabs
        v-model="selectedStatus"
        show-arrows
      >
        <VTab
          v-for="tab in statusTabs"
          :key="tab.value"
          :value="tab.value"
        >
          {{ tab.title }}
          <VChip
            size="x-small"
            variant="tonal"
            :color="tab.color"
            class="ms-2"
          >
            {{ tab.count }}
          </VChip>
        </VTab>
      </VTabs>

      <VDivider class="my-4" />

      <VRow>
        <VCol
          cols="12"
          md="5"
        >
          <AppTextField
            v-model="searchQuery"
            label="Tìm kiếm hồ sơ"
            placeholder="Tìm theo tên, mô tả, danh mục hoặc thẻ..."
            prepend-inner-icon="tabler-search"
            clearable
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <AppSelect
            v-model="selectedRatio"
            label="Tỷ lệ khung hình"
            :items="aspectRatioOptions"
            placeholder="Tất cả tỷ lệ"
            clearable
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="2"
        >
          <AppSelect
            v-model="selectedLighting"
            label="Nhóm ánh sáng"
            :items="lightingOptions"
            placeholder="Tất cả"
            clearable
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="2"
        >
          <AppSelect
            v-model="sortBy"
            label="Sắp xếp"
            :items="sortOptions"
          />
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
