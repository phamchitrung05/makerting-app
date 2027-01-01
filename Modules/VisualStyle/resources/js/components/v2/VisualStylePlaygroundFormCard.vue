<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối nhập liệu cho Playground Visual Style V2 — nhập
  brief tiếng Việt, chọn ảnh tham khảo (case_only), mượn bảng màu, chọn loại thiết kế,
  khổ in mm, giới hạn màu và thông tin in (tên thương hiệu / SĐT).
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: designTypeOptions tạo danh sách loại thiết kế.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): thông tin mẫu, chất liệu và trạng thái xử lý
  → ghép ô xác nhận màu, phát briefBlur, cập nhật trường, chọn/gỡ chất liệu và chạy phối DNA.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import VisualReferenceThumb from '../VisualReferenceThumb.vue'

const props = defineProps({
  caseId: { type: String, required: true },
  queryText: { type: String, default: '' },
  designType: { type: String, default: 'print_label' },
  widthMm: { type: [Number, String], default: 40 },
  heightMm: { type: [Number, String], default: 70 },
  bleedMm: { type: [Number, String], default: 2 },
  maxColors: { type: [Number, String], default: null },
  brandName: { type: String, default: '' },
  productName: { type: String, default: '' },
  phone: { type: String, default: '' },
  queryReferenceId: { type: Number, default: null },
  queryReferencePreview: { type: String, default: '' },
  referenceBusy: { type: Boolean, default: false },
  designatedIngredients: { type: Object, default: () => ({}) },
  matching: { type: Boolean, default: false },
  resolvingMix: { type: Boolean, default: false },
  canMatch: { type: Boolean, default: false },
  designTypePresets: { type: Object, default: () => ({}) },
})

const emit = defineEmits([
  'update:caseId',
  'update:queryText',
  'briefBlur',
  'update:designType',
  'update:widthMm',
  'update:heightMm',
  'update:bleedMm',
  'update:maxColors',
  'update:brandName',
  'update:productName',
  'update:phone',
  'pickReference',
  'clearReference',
  'pickIngredientSlot',
  'clearIngredientSlot',
  'runMatch',
  'runResolveMix',
  'loadChutSample',
  'reset',
])

const designTypeOptions = computed(() => {
  const entries = Object.entries(props.designTypePresets || {})
  if (entries.length) {
    return entries.map(([key, cfg]) => ({
      title: cfg?.label || key,
      value: key,
    }))
  }

  return [
    { title: 'Tem nhãn / Decal in (2D)', value: 'print_label' },
    { title: 'Logo thương hiệu (2D)', value: 'logo' },
    { title: 'In lụa ly nhựa / ly giấy', value: 'cup_screen_print' },
    { title: 'Minh họa / Nhân vật 2D', value: 'illustration' },
    { title: 'Bao bì / Menu / Hộp', value: 'packaging_menu' },
    { title: 'Chụp ảnh sản phẩm / Mockup', value: 'product_photo' },
  ]
})

const maxColorOptions = [
  { title: 'Không giới hạn màu', value: null },
  { title: 'In 1 màu đơn sắc (in lụa)', value: 1 },
  { title: 'Tối đa 2 màu', value: 2 },
  { title: 'Tối đa 4 màu (CMYK)', value: 4 },
]

const ingredientSlots = [
  { section: 'typography', category: 'typography', label: 'Mượn Kiểu chữ', icon: 'tabler-typography' },
  { section: 'composition', category: 'layout_frame', label: 'Mượn Bố cục / Khung', icon: 'tabler-frame' },
  { section: 'environment', category: 'background_texture', label: 'Mượn Chất liệu nền', icon: 'tabler-texture' },
  { section: 'decoration', category: 'decoration_motif', label: 'Mượn Họa tiết / Hoa lá', icon: 'tabler-flower' },
  { section: 'color_mood', category: 'color_palette', label: 'Mượn Bảng màu', icon: 'tabler-palette' },
]
</script>

<template>
  <VCard>
    <VCardItem>
      <template #prepend>
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
        >
          <VIcon icon="tabler-flask-2" />
        </VAvatar>
      </template>
      <VCardTitle>Đầu vào Brief &amp; Print Profile</VCardTitle>
      <VCardSubtitle>Chạy thử tìm kiếm &amp; phối trộn DNA — 0đ chi phí tạo ảnh</VCardSubtitle>
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          color="warning"
          prepend-icon="tabler-sparkles"
          @click="emit('loadChutSample')"
        >
          Nạp ca mẫu CHÚT
        </VBtn>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText class="d-flex flex-column gap-4">
      <AppTextarea
        :model-value="queryText"
        label="Tin nhắn / Brief khách hàng"
        placeholder="VD: kiểu chữ và nét vẽ như ảnh nhãn dâu này, đổi sang xoài, nền be, bỏ nhân vật, tên CHÚT lớn hơn, khổ 4x7cm"
        rows="4"
        auto-grow
        @update:model-value="emit('update:queryText', $event)"
        @blur="emit('briefBlur')"
      />
      <slot name="color-intent" />

      <!-- Ảnh tham khảo tùy chọn (case_only) -->
      <div class="pg-ref-box pa-3 rounded border">
        <div class="d-flex align-center justify-space-between gap-2 flex-wrap">
          <div>
            <div class="text-body-2 font-weight-medium">
              Ảnh tham khảo khách gửi (tùy chọn)
            </div>
            <div class="text-caption text-medium-emphasis">
              Tự cô lập <code>case_only</code>, trích bảng màu CIE Lab &amp; tự vô hiệu màu gốc nếu brief ghi đè.
            </div>
          </div>
          <div class="d-flex gap-2">
            <VBtn
              size="small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-photo-plus"
              :loading="referenceBusy"
              @click="emit('pickReference')"
            >
              {{ queryReferenceId ? 'Đổi ảnh' : 'Chọn ảnh mẫu' }}
            </VBtn>
            <VBtn
              v-if="queryReferenceId"
              size="small"
              variant="text"
              color="error"
              icon="tabler-x"
              aria-label="Gỡ ảnh tham khảo"
              @click="emit('clearReference')"
            />
          </div>
        </div>

        <div
          v-if="queryReferenceId"
          class="d-flex align-center gap-3 mt-3"
        >
          <VImg
            v-if="queryReferencePreview"
            :src="queryReferencePreview"
            width="56"
            height="56"
            cover
            class="rounded border flex-grow-0"
          />
          <VChip
            size="small"
            color="info"
            variant="tonal"
          >
            Reference #{{ queryReferenceId }} (case_only)
          </VChip>
        </div>
      </div>

      <!-- Phối thêm chất liệu lẻ (dna_sources) từ Kho Chất liệu & Pinterest (0đ) -->
      <div class="pg-ref-box pa-3 rounded border">
        <div class="text-body-2 font-weight-medium mb-1">
          Phối thêm chất liệu lẻ từ Kho &amp; Pinterest (<code>dna_sources</code> · 0đ)
        </div>
        <div class="text-caption text-medium-emphasis mb-3">
          Ghép 1 Visual Style gốc của xưởng với Chữ, Khung, Nền, Hoa lá hoặc Bảng màu đã giải mã trong Kho Chất liệu.
        </div>

        <VRow dense>
          <VCol
            v-for="slot in ingredientSlots"
            :key="slot.section"
            cols="12"
            sm="6"
          >
            <div class="d-flex align-center justify-space-between gap-2 pa-2 rounded border bg-surface">
              <div class="d-flex align-center gap-2 min-width-0">
                <VImg
                  v-if="designatedIngredients?.[slot.section]?.media?.thumb_url || designatedIngredients?.[slot.section]?.media?.url"
                  :src="designatedIngredients[slot.section].media.thumb_url || designatedIngredients[slot.section].media.url"
                  width="32"
                  height="32"
                  cover
                  class="rounded flex-shrink-0"
                />
                <div
                  v-else-if="designatedIngredients?.[slot.section]?.python_metrics_json?.palette?.length"
                  class="pg-palette rounded overflow-hidden flex-shrink-0"
                >
                  <VisualReferenceThumb
                    :reference="designatedIngredients[slot.section]"
                    fit="cover"
                    source="thumb"
                  />
                </div>
                <VIcon
                  v-else
                  :icon="slot.icon"
                  size="18"
                  class="text-medium-emphasis flex-shrink-0"
                />
                <div class="text-truncate">
                  <div class="text-caption font-weight-semibold text-truncate">
                    {{ slot.label }}
                  </div>
                  <div
                    v-if="designatedIngredients?.[slot.section]"
                    class="text-caption text-primary text-truncate"
                  >
                    #{{ designatedIngredients[slot.section].id }} · {{ designatedIngredients[slot.section].title || 'Đã chọn' }}
                  </div>
                </div>
              </div>

              <div class="d-flex align-center flex-shrink-0">
                <VBtn
                  type="button"
                  size="x-small"
                  variant="tonal"
                  color="primary"
                  :aria-label="slot.label"
                  @click="emit('pickIngredientSlot', slot)"
                >
                  {{ designatedIngredients?.[slot.section] ? 'Đổi' : 'Chọn' }}
                </VBtn>
                <VBtn
                  v-if="designatedIngredients?.[slot.section]"
                  type="button"
                  size="x-small"
                  variant="text"
                  color="error"
                  icon="tabler-x"
                  :aria-label="`Gỡ chất liệu ở mục ${slot.label}`"
                  @click="emit('clearIngredientSlot', slot.section)"
                />
              </div>
            </div>
          </VCol>
        </VRow>
      </div>

      <VRow dense>
        <VCol
          cols="12"
          sm="6"
        >
          <AppSelect
            :model-value="designType"
            label="Loại thiết kế (Preset)"
            :items="designTypeOptions"
            item-title="title"
            item-value="value"
            @update:model-value="emit('update:designType', $event)"
          />
        </VCol>
        <VCol
          cols="12"
          sm="6"
        >
          <AppTextField
            :model-value="caseId"
            label="Mã Case (giữ phiên bản phối)"
            placeholder="pg-case-001"
            @update:model-value="emit('update:caseId', $event)"
          />
        </VCol>
        <VCol cols="4">
          <AppTextField
            :model-value="widthMm"
            label="Rộng (mm)"
            type="number"
            min="1"
            @update:model-value="emit('update:widthMm', $event)"
          />
        </VCol>
        <VCol cols="4">
          <AppTextField
            :model-value="heightMm"
            label="Cao (mm)"
            type="number"
            min="1"
            @update:model-value="emit('update:heightMm', $event)"
          />
        </VCol>
        <VCol cols="4">
          <AppTextField
            :model-value="bleedMm"
            label="Tràn lề (mm)"
            type="number"
            min="0"
            @update:model-value="emit('update:bleedMm', $event)"
          />
        </VCol>
        <VCol cols="12">
          <AppSelect
            :model-value="maxColors"
            label="Giới hạn màu in (Print Profile)"
            :items="maxColorOptions"
            item-title="title"
            item-value="value"
            @update:model-value="emit('update:maxColors', $event)"
          />
        </VCol>
      </VRow>

      <VDivider />

      <div class="text-caption font-weight-semibold text-uppercase text-medium-emphasis">
        Nội dung in bắt buộc (kiểm tra OCR dấu tiếng Việt &amp; SĐT)
      </div>

      <VRow dense>
        <VCol
          cols="12"
          sm="4"
        >
          <AppTextField
            :model-value="brandName"
            label="Tên thương hiệu"
            placeholder="VD: CHÚT"
            @update:model-value="emit('update:brandName', $event)"
          />
        </VCol>
        <VCol
          cols="12"
          sm="4"
        >
          <AppTextField
            :model-value="productName"
            label="Tên sản phẩm"
            placeholder="VD: TRÀ SỮA HẠT"
            @update:model-value="emit('update:productName', $event)"
          />
        </VCol>
        <VCol
          cols="12"
          sm="4"
        >
          <AppTextField
            :model-value="phone"
            label="Số điện thoại"
            placeholder="0909 888 777"
            @update:model-value="emit('update:phone', $event)"
          />
        </VCol>
      </VRow>

      <div class="d-flex flex-wrap gap-3 pt-1">
        <VBtn
          color="primary"
          prepend-icon="tabler-search"
          :loading="matching"
          :disabled="!canMatch"
          @click="emit('runMatch')"
        >
          Tìm Top 3 Style (0đ)
        </VBtn>
        <VBtn
          color="success"
          variant="tonal"
          prepend-icon="tabler-layers-intersect"
          :loading="resolvingMix"
          @click="emit('runResolveMix', null)"
        >
          Phối DNA 3 lớp
        </VBtn>
        <VBtn
          variant="text"
          color="secondary"
          prepend-icon="tabler-rotate-2"
          @click="emit('reset')"
        >
          Làm mới
        </VBtn>
      </div>
    </VCardText>
  </VCard>
</template>

<style lang="scss" scoped>
.pg-palette {
  block-size: 32px;
  inline-size: 32px;
}

.pg-ref-box {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}
</style>
