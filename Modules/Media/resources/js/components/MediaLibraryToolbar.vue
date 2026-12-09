<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh công cụ lọc & chế độ xem của cột giữa Thư viện Media
  (Tìm kiếm có debounce 350ms, lọc Loại tệp, Sắp xếp và chuyển Grid/List).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - onSearchInput(val) : cập nhật ô nhập và debounce 350ms trước khi phát `update:search`.
  - watch(() => props.search) : đồng bộ ngược ô tìm kiếm khi Store tự reset bộ lọc (vd sau upload).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `search`, `kind`, `sort`, `viewMode`.
  - OUTPUT: emits `update:search`, `update:kind`, `update:sort`, `update:viewMode`.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'

const props = defineProps({
  search: {
    type: String,
    default: '',
  },
  kind: {
    type: String,
    default: '',
  },
  sort: {
    type: String,
    default: 'newest',
  },
  viewMode: {
    type: String,
    default: 'grid',
  },
})

const emit = defineEmits([
  'update:search',
  'update:kind',
  'update:sort',
  'update:viewMode',
])

const kindOptions = [
  { title: 'Mọi loại', value: '' },
  { title: 'Hình ảnh', value: 'image' },
  { title: 'Video', value: 'video' },
  { title: 'Âm thanh', value: 'audio' },
  { title: 'Tài liệu', value: 'document' },
]

const sortOptions = [
  { title: 'Mới nhất', value: 'newest' },
  { title: 'Cũ nhất', value: 'oldest' },
  { title: 'Tên A–Z', value: 'name' },
]

const searchInput = ref(props.search)
let searchTimer = null

watch(() => props.search, val => {
  const normalized = val || ''
  if (normalized !== searchInput.value) {
    clearTimeout(searchTimer)
    searchInput.value = normalized
  }
})

/**
 * CHỨC NĂNG: Debounce từ khóa tìm kiếm 350ms trước khi phát `update:search` lên Store.
 * INPUT: val (string|null). OUTPUT: void.
 */
function onSearchInput(val) {
  const normalized = val || ''

  searchInput.value = normalized
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    emit('update:search', normalized)
  }, 350)
}

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
})
</script>

<template>
  <div class="d-flex align-center flex-wrap gap-3 pa-4 flex-shrink-0">
    <AppTextField
      :model-value="searchInput"
      placeholder="Tìm kiếm tệp tin..."
      prepend-inner-icon="tabler-search"
      clearable
      density="compact"
      style="min-inline-size: 200px"
      class="flex-grow-1"
      @update:model-value="onSearchInput"
    />
    <AppSelect
      :model-value="kind"
      :items="kindOptions"
      density="compact"
      style="inline-size: 140px"
      @update:model-value="v => emit('update:kind', v || '')"
    />
    <AppSelect
      :model-value="sort"
      :items="sortOptions"
      density="compact"
      style="inline-size: 130px"
      @update:model-value="v => emit('update:sort', v || 'newest')"
    />
    <div class="d-flex align-center border rounded">
      <VBtn
        :variant="viewMode === 'grid' ? 'flat' : 'text'"
        :color="viewMode === 'grid' ? 'primary' : 'secondary'"
        icon="tabler-layout-grid"
        size="small"
        class="rounded-0"
        @click="emit('update:viewMode', 'grid')"
      />
      <VBtn
        :variant="viewMode === 'list' ? 'flat' : 'text'"
        :color="viewMode === 'list' ? 'primary' : 'secondary'"
        icon="tabler-list"
        size="small"
        class="rounded-0"
        @click="emit('update:viewMode', 'list')"
      />
    </div>
  </div>
</template>
