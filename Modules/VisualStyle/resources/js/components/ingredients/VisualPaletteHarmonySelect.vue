<!--
  =====================================================================
  CHỨC NĂNG FILE: Chọn hai màu chính và kiểu phối bằng thẻ màu trong form bảng màu.
  =====================================================================
  CÁC HÀM/METHOD TRONG FILE:
  - mains: cặp màu đang chọn, kể cả cặp đang chờ tính lại.
  - original, rows: thẻ màu gốc và các kiểu phối theo thứ tự API, giữ thẻ kiểu đã lưu khi API lỗi.
  - hint: câu giải thích kiểu đang chọn.
  INPUT/OUTPUT CỦA CLASS (tổng thể):
  - INPUT: Trạng thái phối màu, nguồn ảnh và cờ khóa form.
  - OUTPUT: select, changeMain và retry để form xử lý.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  harmony: { type: Object, required: true },
  hasImage: Boolean,
  disabled: Boolean,
})

const emit = defineEmits(['select', 'changeMain', 'retry'])
const mains = computed(() => props.harmony.loading && props.harmony.pending ? props.harmony.pending : props.harmony.mains)

const original = computed(() => ({
  key: null,
  label: props.hasImage ? 'Màu gốc từ ảnh' : 'Màu gốc',
  colors: props.harmony.source,
}))

const rows = computed(() => {
  const { options, key, loading } = props.harmony
  if (options.length || !key || loading) {
    // Nền và chữ gần như giống nhau ở mọi kiểu, bỏ khỏi dải màu để dễ so sánh.
    return options.map(option => ({
      ...option,
      colors: option.colors.filter(({ role }) => role !== 'background' && role !== 'text'),
    }))
  }

  return [{ key, label: 'Kiểu đã lưu', description: 'Giữ nguyên bảng đã lưu.', colors: mains.value.map(hex => ({ hex })) }]
})

const hint = computed(() => {
  const { key } = props.harmony
  if (!key)
    return 'Giữ nguyên màu đo được. Chọn một kiểu phối để máy tính sáu màu đi cùng hai màu chính.'

  return `${rows.value.find(row => row.key === key)?.description ?? ''} Hai màu chính giữ nguyên.`.trim()
})
</script>

<template>
  <div class="d-flex flex-column gap-5">
    <section v-if="mains.length">
      <div class="text-subtitle-1 font-weight-medium mb-2">
        Hai màu chính
      </div>
      <div class="harmony-mains">
        <VMenu
          v-for="(hex, index) in mains"
          :key="index"
          :disabled="disabled || harmony.source.length < 2"
        >
          <template #activator="{ props: menuProps }">
            <button
              v-bind="menuProps"
              type="button"
              class="harmony-main harmony-focus border rounded overflow-hidden d-flex align-center"
              :aria-label="`Đổi màu chính ${index + 1}, hiện là ${hex}`"
              :disabled="disabled || harmony.source.length < 2"
            >
              <span
                class="harmony-main__color"
                :style="{ backgroundColor: hex }"
              />
              <span class="flex-grow-1 text-start text-no-wrap px-2 px-sm-3">
                <span class="d-block text-caption text-medium-emphasis">Màu chính {{ index + 1 }}</span>
                <span class="d-block text-body-1 font-weight-medium">{{ hex }}</span>
              </span>
              <VIcon
                v-if="harmony.source.length > 1"
                icon="tabler-chevron-down"
                size="18"
                class="me-3 d-none d-sm-inline-flex"
              />
            </button>
          </template>
          <VList>
            <VListItem
              v-for="color in harmony.source"
              :key="color.hex"
              :active="color.hex === hex"
              :title="color.hex"
              @click="emit('changeMain', index, color.hex)"
            >
              <template #prepend>
                <span
                  class="harmony-swatch rounded border me-3"
                  :style="{ backgroundColor: color.hex }"
                />
              </template>
            </VListItem>
          </VList>
        </VMenu>
      </div>
    </section>

    <section :aria-busy="harmony.loading">
      <div class="text-subtitle-1 font-weight-medium mb-2">
        Kiểu phối màu
      </div>
      <div class="harmony-grid">
        <button
          v-for="row in [original, ...rows]"
          :key="row.key ?? 'original'"
          type="button"
          class="harmony-card harmony-focus border rounded pa-2 text-start"
          :class="{ 'harmony-card--active': row.key === harmony.key, 'harmony-card--wide': !row.key }"
          :aria-pressed="row.key === harmony.key"
          :disabled="disabled || (harmony.loading && row.key !== null)"
          @click="emit('select', row.key)"
        >
          <span class="d-flex align-center gap-1 mb-2">
            <span class="text-body-2 font-weight-medium flex-grow-1">{{ row.label }}</span>
            <span
              v-if="row.key && row.key === harmony.detected && row.key !== harmony.key"
              class="text-caption text-primary"
            >Gần nhất</span>
            <VIcon
              v-if="row.key === harmony.key"
              icon="tabler-circle-check-filled"
              color="primary"
              size="18"
            />
          </span>
          <span
            class="harmony-strip rounded d-flex overflow-hidden"
            aria-hidden="true"
          >
            <span
              v-for="color in row.colors"
              :key="color.hex"
              class="flex-grow-1"
              :style="{ backgroundColor: color.hex }"
            />
          </span>
        </button>
        <template v-if="harmony.loading && !rows.length">
          <VSkeletonLoader
            v-for="index in 9"
            :key="index"
            type="image"
            height="64"
            class="rounded"
          />
        </template>
      </div>
      <div
        v-if="harmony.failed"
        role="status"
        class="d-flex align-center flex-wrap gap-1 text-body-2 mt-2"
      >
        Chưa tải được kiểu phối màu. Bạn vẫn có thể lưu bảng hiện tại.
        <VBtn
          type="button"
          variant="text"
          size="small"
          prepend-icon="tabler-refresh"
          :disabled="disabled"
          @click="emit('retry')"
        >
          Thử lại
        </VBtn>
      </div>
      <div
        v-else
        class="text-body-2 text-medium-emphasis mt-2"
      >
        {{ hint }}
      </div>
    </section>
  </div>
</template>

<style scoped>
.harmony-mains,
.harmony-grid {
  display: grid;
  gap: 8px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.harmony-main__color {
  flex: 0 0 auto;
  align-self: stretch;
  inline-size: 3.5rem;
  min-block-size: 3.5rem;
}

.harmony-swatch {
  inline-size: 1.5rem;
  block-size: 1.5rem;
}

.harmony-card {
  transition: border-color 0.15s, background-color 0.15s;
}

.harmony-card:hover:not(:disabled) {
  border-color: rgba(var(--v-theme-primary), 0.6) !important;
}

.harmony-card--active {
  border-color: rgb(var(--v-theme-primary)) !important;
  background-color: rgba(var(--v-theme-primary), 0.08);
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
}

.harmony-card--wide {
  grid-column: 1 / -1;
}

.harmony-strip {
  block-size: 1.5rem;
}

.harmony-focus:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 2px;
}

@media (min-width: 600px) {
  .harmony-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 599px) {
  .harmony-main__color {
    inline-size: 2rem;
  }
}
</style>
