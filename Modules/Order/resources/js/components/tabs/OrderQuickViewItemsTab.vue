<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab danh sách Sản phẩm trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewItemsTab`).
  =====================================================================

  Hiển thị bảng chi tiết các dòng sản phẩm đã snapshot trong đơn hàng theo
  7 cột chuẩn: #, Sản phẩm, SKU, Số lượng, Đơn giá, Dịch vụ và Thành tiền,
  kèm dòng tổng kết cuối bảng (số dòng, tổng dịch vụ, tổng tiền hàng).
  Ghi chú và tệp đính kèm của từng dòng sản phẩm được chuyển sang tab
  Ghi chú và tab Tệp đính kèm trong `OrderQuickViewDialog`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `items` (Array).
  - OUTPUT: Render bảng dòng sản phẩm đơn hàng đồng đều, căn chỉnh số học chuẩn.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { formatCompactMoney } from '../../utils/orderQuickViewHelpers'

const props = defineProps({
  items: { type: Array, default: () => [] },
})

defineOptions({ name: 'OrderQuickViewItemsTab' })

const rows = computed(() =>
  props.items.map((item, idx) => {
    const qty = Number(item.quantity || 0)
    const unitPrice = Number(item.unit_price || 0)
    const serviceUnitPrice = Number(item.service_unit_price || 0)
    const serviceTotal = Number(item.service_total ?? (serviceUnitPrice * qty))
    const lineTotal = Number(item.line_total ?? (qty * unitPrice))
    const hasService = Boolean(item.service_name) || serviceUnitPrice > 0 || serviceTotal > 0

    return {
      key: item.id || idx,
      index: idx + 1,
      productName: item.product_name || '-',
      variantName: item.variant_name || '',
      specificationsNote: String(item.specifications_note || '').trim(),
      sku: String(item.sku || '').trim(),
      qty,
      unit: item.unit || 'cái',
      unitPriceLabel: formatCompactMoney(unitPrice),
      hasService,
      serviceName: item.service_name || 'Dịch vụ kèm theo',
      serviceMeta: `${formatCompactMoney(serviceUnitPrice)} × ${qty}`,
      serviceTotal,
      serviceTotalLabel: formatCompactMoney(serviceTotal),
      lineTotal,
      lineTotalLabel: formatCompactMoney(lineTotal),
    }
  }),
)

const summary = computed(() => {
  const totalQty = rows.value.reduce((sum, row) => sum + row.qty, 0)
  const totalService = rows.value.reduce((sum, row) => sum + (row.hasService ? row.serviceTotal : 0), 0)
  const totalItemsAmount = rows.value.reduce((sum, row) => sum + row.lineTotal, 0)

  return {
    rowCount: rows.value.length,
    totalQtyLabel: new Intl.NumberFormat('vi-VN').format(totalQty),
    totalService,
    totalServiceLabel: formatCompactMoney(totalService),
    totalItemsAmountLabel: formatCompactMoney(totalItemsAmount),
  }
})
</script>

<template>
  <div class="order-qv-box rounded-lg overflow-hidden">
    <VTable class="order-qv-items-table">
      <thead>
        <tr>
          <th class="order-qv-col-index text-center">
            #
          </th>
          <th class="order-qv-col-product">
            Sản phẩm
          </th>
          <th class="order-qv-col-sku">
            SKU
          </th>
          <th class="order-qv-col-qty text-end">
            Số lượng
          </th>
          <th class="order-qv-col-price text-end">
            Đơn giá
          </th>
          <th class="order-qv-col-service">
            Dịch vụ
          </th>
          <th class="order-qv-col-total text-end">
            Thành tiền
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="row in rows"
          :key="row.key"
          class="order-qv-items-row"
        >
          <td class="order-qv-col-index text-center text-caption text-disabled font-weight-medium">
            {{ row.index }}
          </td>
          <td class="order-qv-col-product">
            <div class="order-qv-product-name text-high-emphasis">
              {{ row.productName }}
            </div>
            <div
              v-if="row.variantName"
              class="order-qv-product-meta text-medium-emphasis mt-1"
            >
              Biến thể: {{ row.variantName }}
            </div>
            <div
              v-if="row.specificationsNote"
              class="order-qv-spec-note mt-1"
            >
              Quy cách: {{ row.specificationsNote }}
            </div>
          </td>
          <td class="order-qv-col-sku">
            <span
              v-if="row.sku"
              class="order-qv-sku-tag"
              :title="row.sku"
            >
              {{ row.sku }}
            </span>
            <span
              v-else
              class="text-disabled"
            >
              —
            </span>
          </td>
          <td class="order-qv-col-qty text-end order-qv-num">
            <span class="font-weight-semibold text-high-emphasis">{{ row.qty }}</span>
            <span class="text-caption text-medium-emphasis ms-1">{{ row.unit }}</span>
          </td>
          <td class="order-qv-col-price text-end order-qv-num text-body-2 text-high-emphasis">
            {{ row.unitPriceLabel }}
          </td>
          <td class="order-qv-col-service">
            <template v-if="row.hasService">
              <div class="order-qv-service-name">
                {{ row.serviceName }}
              </div>
              <div class="text-caption text-medium-emphasis order-qv-num mt-1">
                {{ row.serviceMeta }} = <strong class="text-high-emphasis">{{ row.serviceTotalLabel }}</strong>
              </div>
            </template>
            <span
              v-else
              class="text-disabled"
            >
              —
            </span>
          </td>
          <td class="order-qv-col-total text-end order-qv-num font-weight-bold text-high-emphasis">
            {{ row.lineTotalLabel }}
          </td>
        </tr>
        <tr v-if="!rows.length">
          <td
            colspan="7"
            class="text-center py-8 text-medium-emphasis"
          >
            <VIcon
              icon="tabler-package-off"
              size="24"
              class="mb-2 d-block mx-auto opacity-60"
            />
            Chưa có sản phẩm trong đơn hàng.
          </td>
        </tr>
      </tbody>
      <tfoot v-if="rows.length">
        <tr class="order-qv-items-footer">
          <td
            colspan="3"
            class="text-body-2 text-medium-emphasis"
          >
            Tổng cộng:
            <strong class="text-high-emphasis">{{ summary.rowCount }} dòng</strong>
          </td>
          <td class="text-end order-qv-num text-body-2 font-weight-semibold text-high-emphasis">
            {{ summary.totalQtyLabel }}
          </td>
          <td />
          <td class="order-qv-num text-body-2">
            <template v-if="summary.totalService > 0">
              <span class="text-caption text-medium-emphasis me-1">DV:</span>
              <strong class="order-qv-service-name">{{ summary.totalServiceLabel }}</strong>
            </template>
          </td>
          <td class="text-end order-qv-num text-subtitle-2 font-weight-bold text-primary">
            {{ summary.totalItemsAmountLabel }}
          </td>
        </tr>
      </tfoot>
    </VTable>
  </div>
</template>

<style scoped lang="scss">
.order-qv-items-table {
  :deep(table) {
    inline-size: 100%;
    min-inline-size: 860px;
    table-layout: fixed;
    border-collapse: collapse;
  }

  :deep(thead th) {
    background-color: rgba(var(--v-theme-on-surface), 0.035);
    border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    block-size: 42px;
    padding-inline: 14px;
    white-space: nowrap;
  }

  :deep(tbody td) {
    padding-block: 14px;
    padding-inline: 14px;
    vertical-align: middle;
    border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  }

  :deep(tfoot td) {
    background-color: rgba(var(--v-theme-on-surface), 0.025);
    border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    padding-block: 12px;
    padding-inline: 14px;
    vertical-align: middle;
  }
}

.order-qv-items-row {
  transition: background-color 0.15s ease;

  &:hover {
    background-color: rgba(var(--v-theme-primary), 0.035);
  }
}

.order-qv-col-index {
  inline-size: 48px;
}

.order-qv-col-product {
  white-space: normal;
  word-break: break-word;
}

.order-qv-col-sku {
  inline-size: 15%;
  white-space: nowrap;
}

.order-qv-col-qty {
  inline-size: 10%;
  white-space: nowrap;
}

.order-qv-col-price {
  inline-size: 11%;
  white-space: nowrap;
}

.order-qv-col-service {
  inline-size: 19%;
  white-space: normal;
  word-break: break-word;
}

.order-qv-col-total {
  inline-size: 12%;
  white-space: nowrap;
}

.order-qv-num {
  font-variant-numeric: tabular-nums;
}

.order-qv-product-name {
  font-size: 0.9rem;
  font-weight: 600;
  line-height: 1.4;
}

.order-qv-product-meta {
  font-size: 0.78rem;
  line-height: 1.35;
}

.order-qv-spec-note {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 5px;
  background-color: rgba(var(--v-theme-primary), 0.09);
  color: #4338ca;
  font-size: 0.75rem;
  font-weight: 500;
  line-height: 1.4;
}

.order-qv-sku-tag {
  display: inline-block;
  max-inline-size: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  padding: 2px 8px;
  border-radius: 5px;
  background-color: rgba(128, 131, 144, 0.12);
  border: 1px solid rgba(128, 131, 144, 0.2);
  color: #334155;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.75rem;
  font-weight: 500;
  line-height: 1.4;
  vertical-align: middle;
}

.order-qv-service-name {
  color: #075985;
  font-size: 0.85rem;
  font-weight: 600;
  line-height: 1.35;
}

:global(.v-theme--dark) .order-qv-spec-note {
  background-color: rgba(var(--v-theme-primary), 0.18);
  color: #ddd6fe;
}

:global(.v-theme--dark) .order-qv-sku-tag {
  background-color: rgba(148, 163, 184, 0.14);
  border-color: rgba(148, 163, 184, 0.26);
  color: #e2e8f0;
}

:global(.v-theme--dark) .order-qv-service-name {
  color: #bae6fd;
}
</style>
