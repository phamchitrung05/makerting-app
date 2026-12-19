<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn Nguồn dữ liệu tra cứu cho AI Agent
  (`AiQueryEntitiesPickerDialog.vue`).
  =====================================================================

  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`) & chiều cao cố định:
  - Header cố định kèm icon đại diện, tiêu đề và mô tả phân quyền whitelist.
  - Thanh tìm kiếm, bộ lọc trạng thái chọn và nút chọn/bỏ chọn đứng yên bên trên.
  - Vùng danh sách card entity cuộn độc lập bằng `PerfectScrollbar`.
  - Footer cố định dùng `VCardActions` hiển thị số lượng đã chọn và nút `Hủy` / `Áp dụng`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - filteredEntities / unselectedCount: lọc nhanh theo từ khóa & trạng thái đã/chưa chọn.
  - isChecked / toggleEntity / selectAllVisible / clearAll: thao tác trên state tạm `draftSelected`.
  - requestClose / resetAfterLeave / handleConfirm: quản lý lifecycle không giật animation.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, props `entities` (Array), `selected` (Array<string>).
  - OUTPUT: emit `'confirm'` kèm mảng mã entity đã chọn.
  =====================================================================
-->
<script setup>
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  entities: {
    type: Array,
    default: () => [],
  },
  selected: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['confirm'])

const isOpen = defineModel({ type: Boolean, default: false })

defineOptions({ name: 'AiQueryEntitiesPickerDialog' })

const searchQuery = shallowRef('')
const filterMode = shallowRef('all')
const draftSelected = ref([])
const scrollbarRef = ref(null)

const filteredEntities = computed(() => {
  const kw = searchQuery.value.trim().toLowerCase()
  const selectedSet = new Set(draftSelected.value)

  return (props.entities || []).filter(item => {
    if (filterMode.value === 'selected' && !selectedSet.has(item.entity))
      return false

    if (filterMode.value === 'unselected' && selectedSet.has(item.entity))
      return false

    if (!kw)
      return true

    const haystack = [
      item.label,
      item.entity,
      item.description,
      item.required_permission,
    ]
      .filter(Boolean)
      .join(' ')
      .toLowerCase()

    return haystack.includes(kw)
  })
})

const unselectedCount = computed(() => {
  const selectedSet = new Set(draftSelected.value)

  return (props.entities || []).filter(item => !selectedSet.has(item.entity)).length
})

const allVisibleSelected = computed(() => (
  filteredEntities.value.length > 0
  && filteredEntities.value.every(item => draftSelected.value.includes(item.entity))
))

/**
 * CHỨC NĂNG: Cập nhật lại kích thước thanh cuộn sau khi lọc hoặc đổi dữ liệu.
 */
function refreshScrollbar() {
  nextTick(() => {
    scrollbarRef.value?.update?.()
  })
}

/**
 * CHỨC NĂNG: Kiểm tra 1 entity đã nằm trong danh sách chọn tạm hay chưa.
 */
function isChecked(entityKey) {
  return draftSelected.value.includes(entityKey)
}

/**
 * CHỨC NĂNG: Bật/tắt 1 nguồn dữ liệu trong danh sách tạm.
 */
function toggleEntity(entityKey) {
  const idx = draftSelected.value.indexOf(entityKey)
  if (idx === -1)
    draftSelected.value.push(entityKey)
  else
    draftSelected.value.splice(idx, 1)
}

/**
 * CHỨC NĂNG: Chọn toàn bộ các nguồn đang hiển thị theo bộ lọc hiện tại.
 */
function selectAllVisible() {
  const next = new Set(draftSelected.value)
  for (const item of filteredEntities.value)
    next.add(item.entity)

  draftSelected.value = Array.from(next)
}

/**
 * CHỨC NĂNG: Bỏ chọn toàn bộ nguồn dữ liệu tạm.
 */
function clearAll() {
  draftSelected.value = []
}

/**
 * CHỨC NĂNG: Đóng hộp thoại mà không áp dụng thay đổi tạm.
 */
function requestClose() {
  isOpen.value = false
}

/**
 * CHỨC NĂNG: Dọn dẹp state sau khi animation đóng dialog hoàn tất.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  searchQuery.value = ''
  filterMode.value = 'all'
  draftSelected.value = []
}

/**
 * CHỨC NĂNG: Xác nhận danh sách entity đã chọn và đóng dialog.
 */
function handleConfirm() {
  emit('confirm', [...draftSelected.value])
  isOpen.value = false
}

watch(isOpen, open => {
  if (open) {
    draftSelected.value = Array.isArray(props.selected) ? [...props.selected] : []
    refreshScrollbar()
  }
})

watch([searchQuery, filterMode, filteredEntities], () => {
  if (isOpen.value)
    refreshScrollbar()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="980"
    max-width="95vw"
    height="82dvh"
    max-height="82dvh"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      height="100%"
      :body-scroll="false"
      close-label="Đóng hộp thoại chọn nguồn dữ liệu tra cứu"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                icon="tabler-database-search"
                size="22"
              />
            </VAvatar>
          </template>
          <VCardTitle class="text-h5 font-weight-semibold">
            Chọn nguồn dữ liệu tra cứu
          </VCardTitle>
          <VCardSubtitle>
            Phân quyền entity cho Meta-Tool <code>studio.query_data</code> — Agent chỉ đọc được bảng &amp; trường nằm trong whitelist.
          </VCardSubtitle>
        </VCardItem>
      </template>

      <div class="entity-picker-body">
        <!-- Thanh tìm kiếm & bộ lọc đứng yên -->
        <div class="flex-shrink-0 px-6 py-4 d-flex flex-column gap-3">
          <div class="d-flex flex-wrap align-center gap-3">
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm theo tên, mã entity, quyền hoặc mô tả..."
              prepend-inner-icon="tabler-search"
              clearable
              density="compact"
              hide-details
              class="flex-grow-1"
              style="min-inline-size: 240px;"
            />

            <div class="d-flex align-center gap-2 flex-wrap">
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-checks"
                :disabled="!filteredEntities.length || allVisibleSelected"
                @click="selectAllVisible"
              >
                Chọn tất cả
              </VBtn>
              <VBtn
                size="small"
                variant="text"
                color="error"
                :disabled="!draftSelected.length"
                @click="clearAll"
              >
                Bỏ chọn hết
              </VBtn>
            </div>
          </div>

          <div class="d-flex flex-wrap gap-2">
            <VChip
              size="small"
              :color="filterMode === 'all' ? 'primary' : 'secondary'"
              :variant="filterMode === 'all' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'all'"
            >
              Tất cả ({{ entities.length }})
            </VChip>
            <VChip
              size="small"
              :color="filterMode === 'selected' ? 'primary' : 'secondary'"
              :variant="filterMode === 'selected' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'selected'"
            >
              Đã chọn ({{ draftSelected.length }})
            </VChip>
            <VChip
              size="small"
              :color="filterMode === 'unselected' ? 'primary' : 'secondary'"
              :variant="filterMode === 'unselected' ? 'flat' : 'tonal'"
              class="cursor-pointer"
              @click="filterMode = 'unselected'"
            >
              Chưa chọn ({{ unselectedCount }})
            </VChip>
          </div>
        </div>

        <VDivider />

        <!-- Vùng danh sách cuộn độc lập -->
        <PerfectScrollbar
          ref="scrollbarRef"
          :options="{ wheelPropagation: false, suppressScrollX: true }"
          class="entity-picker-scroll flex-grow-1"
        >
          <div class="pa-6">
            <VRow v-if="filteredEntities.length">
              <VCol
                v-for="entity in filteredEntities"
                :key="entity.entity"
                cols="12"
                md="6"
              >
                <div
                  class="pa-4 rounded-lg border cursor-pointer h-100 entity-picker-card"
                  :class="isChecked(entity.entity) ? 'border-primary entity-picker-card--selected' : 'border-opacity-50'"
                  @click="toggleEntity(entity.entity)"
                >
                  <div class="d-flex align-start gap-2">
                    <VCheckboxBtn
                      :model-value="isChecked(entity.entity)"
                      color="primary"
                      density="compact"
                      class="flex-shrink-0"
                      @click.stop="toggleEntity(entity.entity)"
                    />

                    <div class="entity-picker-card__content">
                      <div class="d-flex align-center gap-2 flex-wrap">
                        <span class="text-body-1 font-weight-semibold text-high-emphasis">
                          {{ entity.label }}
                        </span>
                        <VChip
                          size="x-small"
                          color="primary"
                          variant="tonal"
                          label
                        >
                          {{ entity.entity }}
                        </VChip>
                        <VChip
                          v-if="entity.required_permission"
                          size="x-small"
                          color="warning"
                          variant="tonal"
                          label
                        >
                          {{ entity.required_permission }}
                        </VChip>
                      </div>

                      <div class="text-body-2 text-medium-emphasis mt-1">
                        {{ entity.description }}
                      </div>

                      <div class="d-flex align-center gap-3 text-caption text-disabled mt-2">
                        <span class="d-inline-flex align-center gap-1">
                          <VIcon
                            icon="tabler-columns-3"
                            size="14"
                          />
                          {{ Object.keys(entity.fields || {}).length }} trường đọc
                        </span>
                        <span
                          v-if="Object.keys(entity.includes || {}).length"
                          class="d-inline-flex align-center gap-1"
                        >
                          <VIcon
                            icon="tabler-link"
                            size="14"
                          />
                          {{ Object.keys(entity.includes || {}).length }} quan hệ
                        </span>
                      </div>
                    </div>
                  </div>
                </div>
              </VCol>
            </VRow>

            <div
              v-else
              class="d-flex flex-column align-center justify-center py-12 text-center text-medium-emphasis"
            >
              <VIcon
                icon="tabler-database-off"
                size="40"
                class="mb-3 text-disabled"
              />
              <div class="text-body-1 font-weight-medium">
                {{ entities.length ? 'Không tìm thấy nguồn dữ liệu phù hợp' : 'Chưa có nguồn dữ liệu nào đăng ký' }}
              </div>
              <div
                v-if="entities.length"
                class="text-body-2 mt-1"
              >
                Thử đổi từ khóa tìm kiếm hoặc chọn lại bộ lọc trạng thái phía trên.
              </div>
            </div>
          </div>
        </PerfectScrollbar>
      </div>

      <template #footer>
        <VCardActions class="justify-space-between w-100">
          <div class="text-body-2 text-medium-emphasis">
            Đã chọn <strong class="text-primary">{{ draftSelected.length }}</strong> / {{ entities.length }} nguồn dữ liệu
          </div>

          <div class="d-flex align-center gap-3">
            <VBtn
              variant="tonal"
              color="secondary"
              @click="requestClose"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="primary"
              prepend-icon="tabler-check"
              @click="handleConfirm"
            >
              Áp dụng
            </VBtn>
          </div>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.entity-picker-body {
  display: flex;
  flex-direction: column;
  block-size: 100%;
  min-block-size: 0;
  overflow: hidden;
}

.entity-picker-scroll {
  min-block-size: 0;
  inline-size: 100%;
}

.entity-picker-card {
  transition: border-color 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
}

.entity-picker-card:hover {
  border-color: rgba(var(--v-theme-primary), 0.5) !important;
}

.entity-picker-card--selected {
  background-color: rgba(var(--v-theme-primary), 0.05);
}

.entity-picker-card__content {
  flex: 1 1 auto;
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
</style>
