<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Ghi chú trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewNotesTab`).
  =====================================================================

  Hiển thị ghi chú đơn hàng, ghi chú nội bộ, lý do hủy đơn (nếu có) và
  danh sách ghi chú riêng của từng dòng sản phẩm (`order_item.note`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `order` (Object), `items` (Array).
  - OUTPUT: Render các thẻ ghi chú đơn hàng và ghi chú theo sản phẩm.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import OrderStatusChip from '../OrderStatusChip.vue'

const props = defineProps({
  order: { type: Object, required: true },
  items: { type: Array, default: () => [] },
})

defineOptions({ name: 'OrderQuickViewNotesTab' })

const itemNotes = computed(() =>
  props.items
    .map((item, idx) => ({
      key: item.id || idx,
      productName: item.product_name || `Sản phẩm #${idx + 1}`,
      variantName: item.variant_name || '',
      sku: item.sku || '',
      note: String(item.note || '').trim(),
    }))
    .filter(row => row.note.length > 0),
)
</script>

<template>
  <VRow>
    <VCol
      cols="12"
      md="6"
    >
      <div class="order-qv-box pa-4 rounded-lg h-100">
        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
          Ghi chú đơn hàng
        </div>
        <div class="text-body-2 text-medium-emphasis order-qv-note-text">
          {{ props.order.note || 'Không có ghi chú đơn hàng.' }}
        </div>
      </div>
    </VCol>
    <VCol
      cols="12"
      md="6"
    >
      <div class="order-qv-box pa-4 rounded-lg h-100">
        <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-2">
          Ghi chú nội bộ
        </div>
        <div class="text-body-2 text-medium-emphasis order-qv-note-text">
          {{ props.order.internal_note || 'Không có ghi chú nội bộ.' }}
        </div>
      </div>
    </VCol>
    <VCol
      v-if="props.order.cancel_reason"
      cols="12"
    >
      <div class="order-qv-box pa-4 rounded-lg">
        <div class="text-subtitle-2 font-weight-semibold text-error mb-1">
          Lý do hủy đơn hàng
        </div>
        <div class="text-body-2 text-medium-emphasis order-qv-note-text">
          {{ props.order.cancel_reason }}
        </div>
      </div>
    </VCol>
    <VCol
      v-if="itemNotes.length"
      cols="12"
    >
      <div class="order-qv-box pa-4 rounded-lg">
        <div class="d-flex align-center justify-space-between gap-2 mb-3 flex-wrap">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-package"
              size="18"
              color="info"
            />
            <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
              Ghi chú theo sản phẩm
            </span>
          </div>
          <OrderStatusChip
            color="info"
            size="x-small"
            :label="`${itemNotes.length} sản phẩm`"
          />
        </div>

        <div class="d-flex flex-column gap-3">
          <div
            v-for="row in itemNotes"
            :key="row.key"
            class="order-qv-item-note pa-3 rounded-lg"
          >
            <div class="d-flex align-center flex-wrap gap-2 mb-1">
              <span class="order-qv-item-note__product">
                {{ row.productName }}
              </span>
              <span
                v-if="row.variantName"
                class="order-qv-item-note__variant"
              >
                • {{ row.variantName }}
              </span>
              <OrderStatusChip
                v-if="row.sku"
                color="secondary"
                size="x-small"
                :label="row.sku"
              />
            </div>
            <div class="order-qv-item-note__content order-qv-note-text text-high-emphasis">
              {{ row.note }}
            </div>
          </div>
        </div>
      </div>
    </VCol>
  </VRow>
</template>

<style scoped lang="scss">
.order-qv-note-text {
  white-space: pre-line;
  word-break: break-word;
}

.order-qv-item-note {
  background: rgba(var(--v-theme-on-surface), 0.03);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-inline-start: 3px solid rgb(var(--v-theme-info));
}

.order-qv-item-note__product {
  font-size: 0.78rem;
  font-weight: 500;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.order-qv-item-note__variant {
  font-size: 0.75rem;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.order-qv-item-note__content {
  font-size: 0.95rem;
  font-weight: 500;
  line-height: 1.55;
}
</style>
