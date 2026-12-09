<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh tab trạng thái và bộ lọc server-side cho trang
  danh sách `WritingProfileList.vue`.
  =====================================================================

  Gồm `VTabs` trạng thái kèm số đếm, ô tìm kiếm tự do, chọn loại nội dung,
  sắp xếp và nút xóa nhanh bộ lọc khi đang lọc.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Sử dụng `defineModel` cho `status`, `search`, `contentType`, `sort`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `statusTabs`, `contentTypeOptions`, `sortOptions`, `hasActiveFilters`
  cùng 4 v-model (`status`, `search`, `contentType`, `sort`).
  - OUTPUT: Emit `update:status`, `update:search`, `update:contentType`,
  `update:sort`, `reset`.
  =====================================================================
-->
<script setup>
defineProps({
  statusTabs: {
    type: Array,
    default: () => [],
  },
  contentTypeOptions: {
    type: Array,
    default: () => [],
  },
  sortOptions: {
    type: Array,
    default: () => [],
  },
  hasActiveFilters: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['reset'])

const selectedStatus = defineModel('status', { type: String, default: 'all' })
const searchQuery = defineModel('search', { type: String, default: '' })
const selectedContentType = defineModel('contentType', { type: String, default: null })
const sortBy = defineModel('sort', { type: String, default: 'newest' })
</script>

<template>
  <VCard class="mb-6">
    <VCardText>
      <VTabs
        v-model="selectedStatus"
        show-arrows
        class="mb-4"
      >
        <VTab
          v-for="tab in statusTabs"
          :key="tab.value"
          :value="tab.value"
        >
          {{ tab.label }}
          <VChip
            size="x-small"
            variant="tonal"
            class="ms-2"
          >
            {{ tab.count }}
          </VChip>
        </VTab>
      </VTabs>

      <VRow dense>
        <VCol
          cols="12"
          md="5"
        >
          <AppTextField
            v-model="searchQuery"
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
            v-model="selectedContentType"
            :items="contentTypeOptions"
            placeholder="Loại nội dung"
            clearable
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <AppSelect
            v-model="sortBy"
            :items="sortOptions"
            placeholder="Sắp xếp"
          />
        </VCol>

        <VCol
          cols="12"
          md="1"
          class="d-flex align-center"
        >
          <VBtn
            v-if="hasActiveFilters"
            variant="tonal"
            color="secondary"
            block
            icon="tabler-refresh"
            title="Xóa bộ lọc"
            @click="emit('reset')"
          />
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
