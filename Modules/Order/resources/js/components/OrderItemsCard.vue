<!--
  =====================================================================
  CHỨC NĂNG FILE: Bảng repeater danh sách sản phẩm đặt hàng (`items`).
  =====================================================================

  Hiển thị danh sách từng dòng sản phẩm đặt hàng với:
  - Chọn sản phẩm trong danh mục (tìm kiếm trong menu, ẩn SP đã hết SKU khả dụng).
  - Chọn SKU khả dụng (ẩn SKU đã chọn ở dòng trên, disable SKU hết hàng).
  - Nhập đơn giá, số lượng (tự động ép tối đa theo `stock_qty`) và ghi chú dịch vụ in ly.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - itemsDisabled: khóa thao tác sửa khi form đang lưu hoặc đơn ký gửi đã nhập kho.
  - useOrderItemsCatalog(): toàn bộ state lookup sản phẩm, SKU và giới hạn tồn kho.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `form`, props `stockLocked`, `errors`, `disabled`.
  - OUTPUT: Cập nhật mảng `form.items` trực tiếp theo thao tác chọn/nhập của người dùng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import MediaAttachmentListField from '@modules/Media/resources/js/components/MediaAttachmentListField.vue'
import { useOrderItemsCatalog } from '../composables/useOrderItemsCatalog'
import { formatOrderMoney } from '../data/orderStaticData'
import { formatTierRangeLabel } from '../utils/orderItemHelpers'

const props = defineProps({
  productServices: { type: Array, default: () => [] },
  stockLocked: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderItemsCard' })

const snackbar = useSnackbar()

const itemsDisabled = computed(() => props.disabled || props.stockLocked)

const expandedAttachmentRows = ref(new Set())
const mountedAttachmentRows = ref(new Set())
const expandedNoteRows = ref(new Set())

function attachmentCountOf(item) {
  return Array.isArray(item?.attachment_media_ids) ? item.attachment_media_ids.length : 0
}

function hasNoteOf(item) {
  return Boolean(String(item?.note || '').trim())
}

function isAttachmentRowOpen(idx) {
  return expandedAttachmentRows.value.has(idx)
}

function isNoteRowOpen(idx) {
  return expandedNoteRows.value.has(idx)
}

function hasMountedAttachmentRow(idx) {
  return mountedAttachmentRows.value.has(idx)
}

function toggleNoteRow(idx) {
  const next = new Set(expandedNoteRows.value)
  if (next.has(idx))
    next.delete(idx)
  else
    next.add(idx)

  expandedNoteRows.value = next
}

function toggleAttachmentRow(idx) {
  const next = new Set(expandedAttachmentRows.value)
  if (next.has(idx)) {
    next.delete(idx)
  } else {
    next.add(idx)

    if (!mountedAttachmentRows.value.has(idx)) {
      const nextMounted = new Set(mountedAttachmentRows.value)

      nextMounted.add(idx)
      mountedAttachmentRows.value = nextMounted
    }
  }

  expandedAttachmentRows.value = next
}

function shiftIndexSetAfterRemove(setRef, removedIdx) {
  const next = new Set()
  for (const val of setRef.value) {
    if (val < removedIdx)
      next.add(val)
    else if (val > removedIdx)
      next.add(val - 1)
  }

  setRef.value = next
}

function handleRemoveItem(idx) {
  removeItem(idx)
  shiftIndexSetAfterRemove(expandedAttachmentRows, idx)
  shiftIndexSetAfterRemove(mountedAttachmentRows, idx)
  shiftIndexSetAfterRemove(expandedNoteRows, idx)
}

const {
  productSearchQuery,
  activeSearchRow,
  lookupLoading,
  itemsForRow,
  skuOptionsFor,
  rawSkuOptionsFor,
  skuItemProps,
  tierInfoFor,
  maxStockFor,
  clampQuantityValue,
  onQuantityInput,
  onQuantityBlur,
  onProductMenuToggle,
  onProductSearchInput,
  onSelectCatalogProduct,
  onSelectSku,
  serviceOptionsFor,
  onSelectService,
  addItem,
  removeItem,
  lineTotal,
  formatAmountNumber,
} = useOrderItemsCatalog({
  form,
  snackbar,
  productServices: computed(() => props.productServices),
})
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <template #title>
        Thêm sản phẩm
      </template>
      <template #subtitle>
        Chọn sản phẩm, SKU và nhập số lượng
      </template>
    </VCardItem>

    <VDivider />

    <VCardText>
      <VAlert
        v-if="props.stockLocked"
        type="info"
        variant="tonal"
        class="mb-4"
      >
        Đơn hàng này đã nhập vào <strong>Kho ký gửi</strong> nên danh sách sản phẩm và số lượng đã được khóa để bảo toàn số liệu tồn kho.
      </VAlert>

      <VAlert
        v-if="props.errors.items"
        type="error"
        variant="tonal"
        class="mb-4"
      >
        {{ props.errors.items }}
      </VAlert>

      <div class="order-repeater-scroll">
        <div class="order-repeater">
          <!-- Header bảng repeater -->
          <div class="order-repeater__header">
            <div class="order-repeater__th text-body-2">
              Sản phẩm<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th text-body-2">
              SKU
            </div>
            <div class="order-repeater__th text-body-2">
              Đơn giá<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th text-body-2">
              Số lượng<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th text-body-2">
              Dịch vụ
            </div>
            <div class="order-repeater__th text-body-2">
              Tiền sản phẩm<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th order-repeater__th--action" />
          </div>

          <!-- Các dòng sản phẩm -->
          <div class="order-repeater__body">
            <div
              v-for="(item, idx) in form.items"
              :key="idx"
              class="order-repeater__item"
            >
              <div class="order-repeater__row">
                <!-- Sản phẩm* (chỉ chọn trong danh mục) -->
                <div class="order-repeater__cell">
                  <AppSelect
                    :model-value="item.product_id"
                    placeholder="Chọn sản phẩm..."
                    :items="itemsForRow(idx)"
                    item-title="name"
                    item-value="id"
                    :loading="lookupLoading && activeSearchRow === idx"
                    clearable
                    hide-details="auto"
                    :disabled="itemsDisabled"
                    :rules="[v => Boolean(v) || 'Vui lòng chọn sản phẩm trong danh mục']"
                    :error-messages="props.errors[`items.${idx}.product_name`]"
                    @update:menu="open => onProductMenuToggle(idx, open)"
                    @update:model-value="val => onSelectCatalogProduct(idx, val)"
                  >
                    <template #prepend-item>
                      <div
                        class="product-menu-search"
                        @mousedown.stop
                        @click.stop
                        @keydown.stop
                      >
                        <div class="pa-2 pb-1">
                          <AppTextField
                            v-model="productSearchQuery"
                            autofocus
                            placeholder="Tìm tên sản phẩm hoặc SKU..."
                            prepend-inner-icon="tabler-search"
                            clearable
                            hide-details
                            @update:model-value="val => onProductSearchInput(idx, val)"
                          />
                        </div>
                        <VDivider class="mb-1" />
                      </div>
                    </template>

                    <template #item="{ props: itemProps, item: opt }">
                      <VListItem
                        v-if="!opt.raw._hiddenInList"
                        v-bind="itemProps"
                      >
                        <template #subtitle>
                          {{ opt.raw.sku ? `SKU: ${opt.raw.sku} • ` : '' }}{{ formatOrderMoney(opt.raw.price) }}/{{ opt.raw.unit }}
                        </template>
                      </VListItem>
                    </template>

                    <template #no-data>
                      <div class="px-4 py-2 text-body-2 text-medium-emphasis">
                        Không tìm thấy sản phẩm phù hợp còn SKU khả dụng
                      </div>
                    </template>
                  </AppSelect>
                </div>

                <!-- SKU (chỉ chọn trong danh sách SKU của sản phẩm) -->
                <div class="order-repeater__cell">
                  <AppSelect
                    :model-value="item.sku || null"
                    placeholder="Chọn SKU..."
                    :items="skuOptionsFor(item, idx)"
                    :item-props="skuItemProps"
                    item-title="sku"
                    item-value="sku"
                    clearable
                    hide-details="auto"
                    :disabled="itemsDisabled || !item.product_id"
                    :rules="[v => !item.product_id || !rawSkuOptionsFor(item).length || Boolean(v && String(v).trim()) || 'Vui lòng chọn SKU của sản phẩm']"
                    :error-messages="props.errors[`items.${idx}.sku`]"
                    @update:model-value="val => onSelectSku(idx, val)"
                  >
                    <template #item="{ props: skuProps, item: skuOpt }">
                      <VListItem
                        v-bind="skuProps"
                        :disabled="Boolean(skuOpt.raw.is_out_of_stock)"
                      >
                        <template #subtitle>
                          <span>{{ skuOpt.raw.name }} • {{ formatOrderMoney(skuOpt.raw.price) }}</span>
                          <span
                            v-if="Array.isArray(skuOpt.raw.price_tiers) && skuOpt.raw.price_tiers.length"
                            class="text-primary font-weight-medium"
                          >
                            • {{ skuOpt.raw.price_tiers.length }} mốc giá
                          </span>
                          <span
                            v-if="skuOpt.raw.is_out_of_stock"
                            class="text-error font-weight-medium"
                          >
                            • Hết hàng
                          </span>
                          <span
                            v-else-if="skuOpt.raw.stock_qty !== null"
                            class="text-success"
                          >
                            • Tồn: {{ skuOpt.raw.stock_qty }}{{ skuOpt.raw.own_reserved_qty > 0 ? ` (đơn này giữ ${skuOpt.raw.own_reserved_qty})` : '' }}
                          </span>
                        </template>
                      </VListItem>
                    </template>

                    <template #no-data>
                      <div class="px-4 py-2 text-body-2 text-medium-emphasis">
                        Không có SKU khả dụng
                      </div>
                    </template>
                  </AppSelect>
                </div>

                <!-- Đơn giá* -->
                <div class="order-repeater__cell">
                  <AppTextField
                    v-model.number="item.unit_price"
                    type="number"
                    min="0"
                    step="100"
                    placeholder="0"
                    hide-details="auto"
                    class="order-repeater__currency-input"
                    :disabled="itemsDisabled"
                    :rules="[v => (v !== '' && v !== null && Number(v) >= 0) || 'Nhập đơn giá']"
                    :error-messages="props.errors[`items.${idx}.unit_price`]"
                  >
                    <template #append-inner>
                      <span class="order-repeater__unit-addon text-body-2">đ</span>
                    </template>
                  </AppTextField>

                  <div
                    v-if="tierInfoFor(item).allTiers.length"
                    class="d-flex flex-wrap align-center gap-1 mt-1 text-caption"
                  >
                    <VTooltip location="bottom">
                      <template #activator="{ props: tipProps }">
                        <span
                          v-bind="tipProps"
                          class="d-inline-flex align-center gap-1 cursor-help"
                          :class="tierInfoFor(item).matchedTier ? 'text-primary font-weight-medium' : 'text-medium-emphasis'"
                        >
                          <VIcon
                            icon="tabler-tags"
                            size="13"
                          />
                          <template v-if="tierInfoFor(item).matchedTier">
                            Mốc {{ formatTierRangeLabel(tierInfoFor(item).matchedTier) }}: {{ formatOrderMoney(tierInfoFor(item).matchedTier.price) }}
                          </template>
                          <template v-else>
                            {{ tierInfoFor(item).allTiers.length }} mốc giá sỉ
                          </template>
                        </span>
                      </template>
                      <div class="d-flex flex-column gap-1 py-1">
                        <div class="font-weight-semibold">
                          Bảng giá theo số lượng
                        </div>
                        <div>
                          Mặc định: {{ formatOrderMoney(tierInfoFor(item).basePrice) }}
                        </div>
                        <div
                          v-for="tier in tierInfoFor(item).allTiers"
                          :key="`${tier.min_qty}-${tier.max_qty ?? 'inf'}`"
                          :class="{ 'font-weight-semibold': tierInfoFor(item).matchedTier?.min_qty === tier.min_qty }"
                        >
                          {{ tier.max_qty !== null ? `${tier.min_qty}–${tier.max_qty}` : `Từ ${tier.min_qty}` }}: {{ formatOrderMoney(tier.price) }}{{ tier.note ? ` (${tier.note})` : '' }}
                        </div>
                      </div>
                    </VTooltip>
                  </div>
                </div>

                <!-- Số lượng* -->
                <div class="order-repeater__cell">
                  <AppTextField
                    :model-value="item.quantity"
                    type="number"
                    min="1"
                    :max="maxStockFor(item) ?? undefined"
                    step="1"
                    placeholder="1"
                    hide-details="auto"
                    :hint="!itemsDisabled && maxStockFor(item) !== null ? `Tồn tối đa: ${maxStockFor(item)}` : undefined"
                    :persistent-hint="!itemsDisabled && maxStockFor(item) !== null"
                    :disabled="itemsDisabled"
                    :rules="[
                      v => Number(v) >= 1 || 'Tối thiểu là 1',
                      v => itemsDisabled || maxStockFor(item) === null || Number(v) <= maxStockFor(item) || `Tối đa ${maxStockFor(item)}`,
                    ]"
                    :error-messages="props.errors[`items.${idx}.quantity`]"
                    @input="e => onQuantityInput(idx, e)"
                    @update:model-value="val => clampQuantityValue(idx, val)"
                    @blur="e => onQuantityBlur(idx, e)"
                  />

                  <div
                    v-if="!itemsDisabled && tierInfoFor(item).allTiers.length && Number(item.quantity || 0) > 0 && Number(item.quantity) < tierInfoFor(item).allTiers[0].min_qty"
                    class="text-caption text-warning mt-1 d-flex align-center gap-1"
                  >
                    <VIcon
                      icon="tabler-alert-triangle"
                      size="13"
                    />
                    <span>
                      <template v-if="maxStockFor(item) !== null && maxStockFor(item) < tierInfoFor(item).allTiers[0].min_qty">
                        Tồn kho &lt; mốc tối thiểu {{ tierInfoFor(item).allTiers[0].min_qty }}
                      </template>
                      <template v-else>
                        Mốc tối thiểu: {{ tierInfoFor(item).allTiers[0].min_qty }}
                      </template>
                    </span>
                  </div>
                </div>

                <!-- Dịch vụ theo danh mục sản phẩm -->
                <div class="order-repeater__cell">
                  <VSelect
                    :model-value="item.product_service_id ?? null"
                    :items="serviceOptionsFor(item)"
                    item-title="title"
                    item-value="value"
                    density="compact"
                    variant="outlined"
                    hide-details="auto"
                    placeholder="Không chọn dịch vụ"
                    :disabled="itemsDisabled"
                    :error-messages="props.errors[`items.${idx}.product_service_id`]"
                    @update:model-value="val => onSelectService(idx, val)"
                  />
                </div>

                <!-- Tiền sản phẩm* -->
                <div class="order-repeater__cell">
                  <AppTextField
                    :model-value="formatAmountNumber(lineTotal(item))"
                    hide-details="auto"
                    class="order-repeater__currency-input"
                    readonly
                  >
                    <template #append-inner>
                      <span class="order-repeater__unit-addon text-body-2">đ</span>
                    </template>
                  </AppTextField>
                </div>

                <!-- Ghi chú, Tệp đính kèm & Xóa dòng -->
                <div class="order-repeater__cell order-repeater__cell--action">
                  <VBadge
                    :model-value="hasNoteOf(item)"
                    dot
                    color="info"
                    offset-x="4"
                    offset-y="4"
                  >
                    <IconBtn
                      size="small"
                      :color="isNoteRowOpen(idx) || hasNoteOf(item) ? 'info' : 'secondary'"
                      @click="toggleNoteRow(idx)"
                    >
                      <VIcon icon="tabler-note" />
                      <VTooltip
                        activator="parent"
                        location="top"
                      >
                        {{ isNoteRowOpen(idx) ? 'Thu gọn ghi chú' : 'Ghi chú cho dòng này' }}
                      </VTooltip>
                    </IconBtn>
                  </VBadge>

                  <VBadge
                    :model-value="attachmentCountOf(item) > 0"
                    :content="attachmentCountOf(item)"
                    color="primary"
                    offset-x="4"
                    offset-y="4"
                  >
                    <IconBtn
                      size="small"
                      :color="isAttachmentRowOpen(idx) || attachmentCountOf(item) > 0 ? 'primary' : 'secondary'"
                      @click="toggleAttachmentRow(idx)"
                    >
                      <VIcon icon="tabler-paperclip" />
                      <VTooltip
                        activator="parent"
                        location="top"
                      >
                        {{ isAttachmentRowOpen(idx) ? 'Thu gọn tệp đính kèm' : 'Đính kèm tệp cho dòng này' }}
                      </VTooltip>
                    </IconBtn>
                  </VBadge>

                  <VBtn
                    icon="tabler-trash"
                    size="small"
                    color="error"
                    variant="text"
                    :disabled="itemsDisabled || form.items.length <= 1"
                    @click="handleRemoveItem(idx)"
                  />
                </div>
              </div>

              <!-- Hàng phụ ghi chú riêng cho từng dòng sản phẩm (không tính phí dịch vụ) -->
              <VExpandTransition>
                <div
                  v-show="isNoteRowOpen(idx)"
                  class="order-repeater__sub-row"
                >
                  <div class="px-4 py-3">
                    <AppTextarea
                      v-model="item.note"
                      :label="`Ghi chú cho: ${item.product_name || `Dòng #${idx + 1}`}${item.sku ? ` (${item.sku})` : ''}`"
                      placeholder="Nhập ghi chú riêng cho dòng sản phẩm này..."
                      rows="2"
                      auto-grow
                      maxlength="2000"
                      hide-details="auto"
                      :disabled="itemsDisabled"
                      :error-messages="props.errors[`items.${idx}.note`]"
                    />
                  </div>
                </div>
              </VExpandTransition>

              <!-- Hàng phụ đính kèm tệp riêng cho từng dòng sản phẩm -->
              <VExpandTransition>
                <div
                  v-show="isAttachmentRowOpen(idx)"
                  class="order-repeater__attachments-row"
                >
                  <div class="px-4 py-3">
                    <MediaAttachmentListField
                      v-if="hasMountedAttachmentRow(idx)"
                      v-model="item.attachment_media_ids"
                      slot-name="order_item.attachments"
                      variant="inline"
                      :label="`Tệp đính kèm cho: ${item.product_name || `Dòng #${idx + 1}`}${item.sku ? ` (${item.sku})` : ''}`"
                      button-text="Thêm tệp"
                      empty-text="Bấm vào đây để chọn từ thư viện hoặc kéo thả tệp thiết kế cho sản phẩm này."
                      :allowed-kinds="['image', 'document', 'archive', 'video']"
                      :max-items="20"
                      :disabled="itemsDisabled"
                      :error-messages="props.errors[`items.${idx}.attachment_media_ids`]"
                    />
                  </div>
                </div>
              </VExpandTransition>
            </div>
          </div>
        </div>
      </div>

      <!-- Nút Thêm sản phẩm căn giữa bên dưới bảng -->
      <div class="d-flex justify-center mt-4">
        <VBtn
          variant="outlined"
          color="secondary"
          size="small"
          class="text-high-emphasis font-weight-medium px-5"
          :disabled="itemsDisabled"
          @click="addItem"
        >
          Thêm sản phẩm
        </VBtn>
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped lang="scss">
.product-menu-search {
  position: sticky;
  z-index: 2;
  background-color: rgb(var(--v-theme-surface));
  inset-block-start: -8px;
  margin-block-start: -8px;
  padding-block-start: 8px;
}

.order-repeater-scroll {
  overflow-x: auto;
}

.order-repeater {
  min-width: 900px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 10px;
  overflow: hidden;
  background: rgb(var(--v-theme-surface));
}

.order-repeater__header,
.order-repeater__row {
  display: grid;
  grid-template-columns:
    minmax(180px, 1.8fr)
    minmax(140px, 1.4fr)
    minmax(130px, 1.2fr)
    minmax(100px, 0.95fr)
    minmax(160px, 1.5fr)
    minmax(135px, 1.25fr)
    118px;
}

.order-repeater__header {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.order-repeater__th {
  padding: 12px 10px;
  text-align: center;
  font-weight: 600;
  color: rgba(var(--v-theme-on-surface), 0.87);
  border-right: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  white-space: nowrap;

  &:last-child {
    border-right: none;
  }
}

.order-repeater__item {
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));

  &:last-child {
    border-bottom: none;
  }
}

.order-repeater__row {
  align-items: start;
}

.order-repeater__sub-row,
.order-repeater__attachments-row {
  border-top: 1px dashed rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.015);
}

.order-repeater__cell {
  padding: 12px 8px;

  &--action {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 2px;
    min-height: 64px;
    padding-inline: 4px;
  }
}

.order-repeater__currency-input {
  :deep(.v-field) {
    padding-inline-end: 0;
  }

  :deep(.v-field__append-inner) {
    padding-block: 0;
    align-self: stretch;
  }
}

.order-repeater__unit-addon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 36px;
  height: 100%;
  padding-inline: 10px;
  color: rgba(var(--v-theme-on-surface), 0.68);
  border-left: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.02);
}
</style>
