<!--
  =====================================================================
  CHỨC NĂNG FILE: Khu vực 2 — Pinterest của tôi (`VisualIngredientPinterestSection`).
  =====================================================================
  - Cột trái: Danh sách toàn bộ Board cá nhân (kể cả Secret Board), cho
    phép chọn ánh xạ Board → Ngăn Chất liệu và bấm "Đồng bộ (0đ LLM)".
  - Cột phải: Duyệt trực tiếp toàn bộ Pin trong Board với 3 thao tác:
    1) ✨ Tìm ảnh tương tự ngay tại đây (qua Serper Google Lens `/lens`)
    2) Lưu Pin chọn lọc về ngăn đã ánh xạ (0đ LLM)
    3) Mở Pin gốc trên Pinterest ↗
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'

const props = defineProps({
  pinterestStatus: { type: Object, default: null },
  boards: { type: Array, default: () => [] },
  activeBoard: { type: Object, default: null },
  pins: { type: Array, default: () => [] },
  hasMorePins: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  loadingPins: { type: Boolean, default: false },
  syncingBoardId: { type: Number, default: null },
  importingPinUrl: { type: String, default: '' },
})

const emit = defineEmits([
  'goSettings',
  'refreshBoards',
  'selectBoard',
  'changeBoardCategory',
  'syncBoard',
  'loadMorePins',
  'saveSinglePin',
  'findSimilarFromPin',
])

const mappableCategories = computed(() =>
  INGREDIENT_CATEGORIES.filter(c => c.value !== 'all').map(c => ({
    title: c.label,
    value: c.value,
  })),
)

const isConnected = computed(() => Boolean(props.pinterestStatus?.connected))
</script>

<template>
  <div>
    <!-- Trạng thái chưa kết nối tài khoản Pinterest -->
    <VCard
      v-if="!loading && !isConnected"
      class="pa-8 text-center"
    >
      <VAvatar
        color="error"
        variant="tonal"
        size="56"
        rounded
        class="mb-3"
      >
        <VIcon
          icon="tabler-brand-pinterest"
          size="30"
        />
      </VAvatar>
      <div class="text-h6 font-weight-medium">
        Chưa liên kết tài khoản Pinterest cá nhân
      </div>
      <div
        class="text-body-2 text-medium-emphasis mx-auto mt-1 mb-4"
        style="max-inline-size: 540px;"
      >
        Kết nối tài khoản Pinterest tại mục <b>Cài đặt › Pinterest &amp; Chất liệu</b> để đọc toàn bộ các Board bạn đã sưu tầm (bao gồm cả Secret Board), ánh xạ vào 5 ngăn chất liệu và tìm ảnh tương tự qua Google Lens.
      </div>
      <VBtn
        type="button"
        color="error"
        prepend-icon="tabler-settings"
        @click="emit('goSettings')"
      >
        Mở Cài đặt Pinterest &amp; Chất liệu
      </VBtn>
    </VCard>

    <VRow v-else>
      <!-- Cột trái: Danh sách Board cá nhân + Ánh xạ Ngăn -->
      <VCol
        cols="12"
        md="4"
        lg="3"
      >
        <VCard :loading="loading">
          <VCardItem>
            <VCardTitle class="text-subtitle-1">
              Boards của tôi ({{ boards.length }})
            </VCardTitle>
            <VCardSubtitle v-if="pinterestStatus?.connection?.username">
              @{{ pinterestStatus.connection.username }}
            </VCardSubtitle>
            <template #append>
              <VBtn
                type="button"
                size="x-small"
                variant="tonal"
                icon="tabler-refresh"
                title="Làm mới danh sách Board"
                @click="emit('refreshBoards')"
              />
            </template>
          </VCardItem>

          <VDivider />

          <VCardText class="d-flex flex-column gap-3 pa-3">
            <div
              v-for="board in boards"
              :key="board.id"
              class="board-item pa-3 rounded border cursor-pointer"
              :class="{ 'board-item--active': activeBoard?.id === board.id }"
              @click="emit('selectBoard', board.id)"
            >
              <div class="d-flex align-center justify-space-between gap-2 mb-2">
                <div class="text-body-2 font-weight-semibold text-truncate">
                  {{ board.name }}
                </div>
                <VChip
                  v-if="board.privacy === 'SECRET'"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                >
                  Bí mật
                </VChip>
              </div>

              <div class="text-caption text-medium-emphasis mb-2">
                {{ board.pin_count }} Pin · Đã lưu kho: <b>{{ board.saved_count ?? 0 }}</b>
              </div>

              <div @click.stop>
                <AppSelect
                  :model-value="board.mapped_category"
                  :items="mappableCategories"
                  density="compact"
                  hide-details
                  class="mb-2"
                  @update:model-value="emit('changeBoardCategory', { boardId: board.id, category: $event })"
                />

                <VBtn
                  type="button"
                  block
                  size="x-small"
                  color="error"
                  variant="tonal"
                  prepend-icon="tabler-cloud-download"
                  :loading="syncingBoardId === board.id"
                  @click="emit('syncBoard', board)"
                >
                  Đồng bộ Board (0đ LLM)
                </VBtn>
              </div>
            </div>
          </VCardText>
        </VCard>
      </VCol>

      <!-- Cột phải: Lưới Pin trong Board đang chọn -->
      <VCol
        cols="12"
        md="8"
        lg="9"
      >
        <VCard :loading="loadingPins">
          <VCardItem v-if="activeBoard">
            <VCardTitle class="d-flex align-center flex-wrap gap-2">
              <span>{{ activeBoard.name }}</span>
              <VChip
                size="small"
                color="primary"
                variant="tonal"
              >
                {{ pins.length }} / {{ activeBoard.pin_count }} Pin
              </VChip>
            </VCardTitle>
            <VCardSubtitle>
              Bấm <b>✨ Tương tự</b> trên bất kỳ tấm Pin nào để dùng Google Lens tìm thêm các mẫu chữ/họa tiết cùng gu trên Pinterest.
            </VCardSubtitle>
          </VCardItem>

          <VDivider />

          <VCardText>
            <div
              v-if="!loadingPins && pins.length === 0"
              class="text-center py-8 text-medium-emphasis"
            >
              Board này chưa có Pin nào hoặc đang tải dữ liệu.
            </div>

            <div
              v-else
              class="pin-masonry"
            >
              <VCard
                v-for="pin in pins"
                :key="pin.pin_id"
                class="mb-4 break-inside-avoid"
                border
              >
                <img
                  :src="pin.thumbnail_url || pin.image_url"
                  :alt="pin.title"
                  loading="lazy"
                  class="w-100 d-block pin-img"
                >
                <VCardText class="pa-3">
                  <div class="text-body-2 font-weight-medium text-truncate mb-2">
                    {{ pin.title }}
                  </div>

                  <div class="d-flex flex-wrap gap-1">
                    <VBtn
                      type="button"
                      size="x-small"
                      :color="pin.already_saved ? 'success' : 'primary'"
                      :variant="pin.already_saved ? 'tonal' : 'flat'"
                      :prepend-icon="pin.already_saved ? 'tabler-check' : 'tabler-download'"
                      :disabled="pin.already_saved"
                      :loading="importingPinUrl === pin.image_url"
                      @click="emit('saveSinglePin', pin)"
                    >
                      {{ pin.already_saved ? 'Đã có trong kho' : 'Lưu vào kho' }}
                    </VBtn>

                    <VBtn
                      type="button"
                      size="x-small"
                      color="warning"
                      variant="tonal"
                      prepend-icon="tabler-sparkles"
                      @click="emit('findSimilarFromPin', pin)"
                    >
                      Tương tự
                    </VBtn>

                    <VBtn
                      type="button"
                      size="x-small"
                      color="secondary"
                      variant="text"
                      :href="pin.pin_url"
                      target="_blank"
                      rel="noopener noreferrer"
                      append-icon="tabler-external-link"
                    >
                      Pin gốc
                    </VBtn>
                  </div>
                </VCardText>
              </VCard>
            </div>

            <div
              v-if="hasMorePins"
              class="text-center pt-3"
            >
              <VBtn
                type="button"
                variant="tonal"
                color="primary"
                :loading="loadingPins"
                @click="emit('loadMorePins')"
              >
                Tải thêm Pin trong Board
              </VBtn>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>
  </div>
</template>

<style scoped>
.board-item {
  transition: border-color 0.15s ease, background-color 0.15s ease;
}
.board-item--active {
  border-color: rgb(var(--v-theme-primary)) !important;
  background-color: rgba(var(--v-theme-primary), 0.06);
}

.pin-masonry {
  column-count: 1;
  column-gap: 16px;
}
@media (min-width: 600px) {
  .pin-masonry { column-count: 2; }
}
@media (min-width: 1100px) {
  .pin-masonry { column-count: 3; }
}
@media (min-width: 1500px) {
  .pin-masonry { column-count: 4; }
}

.break-inside-avoid {
  break-inside: avoid;
}

.pin-img {
  max-block-size: 360px;
  object-fit: cover;
}
</style>
