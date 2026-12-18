<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối tổng quan thông tin sản phẩm & 4 thẻ KPI tồn kho (`InventoryProductSummaryHeader`).
  =====================================================================

  Tách từ `InventoryProductSkusDialog` để giảm kích thước dialog chi tiết SKU
  và tái sử dụng giao diện hiển thị thông tin sản phẩm + 4 KPI tồn kho.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `productInfo` (Object), `kpiItems` (Array<Object>).
  - OUTPUT: Render hàng đầu tiên gồm thẻ Thông tin sản phẩm và lưới 4 KPI.
  =====================================================================
-->
<script setup>
defineOptions({ name: 'InventoryProductSummaryHeader' })

const props = defineProps({
  productInfo: { type: Object, required: true },
  kpiItems: { type: Array, default: () => [] },
})
</script>

<template>
  <VRow class="mb-6">
    <VCol
      cols="12"
      md="6"
    >
      <VCard class="h-100">
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="primary"
              variant="tonal"
              rounded
              size="34"
            >
              <VIcon
                icon="tabler-building-store"
                size="18"
              />
            </VAvatar>
          </template>
          <template #title>
            Thông tin sản phẩm
          </template>
        </VCardItem>

        <VCardText class="d-flex gap-4 align-start pt-0">
          <VAvatar
            rounded
            size="92"
            color="secondary"
            variant="tonal"
            class="flex-shrink-0 border"
          >
            <VImg
              v-if="props.productInfo.thumbnail_url"
              :src="props.productInfo.thumbnail_url"
              cover
            />
            <VIcon
              v-else
              icon="tabler-package"
              size="34"
            />
          </VAvatar>

          <div class="flex-grow-1 min-w-0 d-flex flex-column gap-2 text-body-2">
            <div class="d-flex justify-space-between gap-2 pb-2 border-b">
              <span class="text-medium-emphasis">Sản phẩm:</span>
              <span class="font-weight-medium text-high-emphasis text-truncate text-end">
                {{ props.productInfo.product_name }}
              </span>
            </div>

            <div class="d-flex justify-space-between gap-2 pb-2 border-b">
              <span class="text-medium-emphasis">Mã SP:</span>
              <span class="font-weight-medium text-high-emphasis">
                #{{ props.productInfo.product_id }}{{ props.productInfo.product_sku ? ` • ${props.productInfo.product_sku}` : '' }}
              </span>
            </div>

            <div class="d-flex justify-space-between gap-2 pb-2 border-b">
              <span class="text-medium-emphasis">Danh mục:</span>
              <span class="font-weight-medium text-high-emphasis text-truncate">
                {{ props.productInfo.category_label || 'Chưa phân loại' }}
              </span>
            </div>

            <div class="d-flex justify-space-between align-center gap-2">
              <span class="text-medium-emphasis">Trạng thái:</span>
              <VChip
                size="small"
                :color="props.productInfo.product_status_color || 'success'"
                variant="tonal"
                label
              >
                {{ props.productInfo.product_status_label || 'Đang bán' }}
              </VChip>
            </div>
          </div>
        </VCardText>
      </VCard>
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <VRow>
        <VCol
          v-for="kpi in props.kpiItems"
          :key="kpi.key"
          cols="6"
        >
          <VCard class="h-100">
            <VCardText class="d-flex align-center gap-4">
              <VAvatar
                :color="kpi.color"
                variant="tonal"
                size="44"
                rounded
              >
                <VIcon
                  :icon="kpi.icon"
                  size="22"
                />
              </VAvatar>

              <div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ kpi.label }}
                </div>
                <div class="text-h5 font-weight-medium mt-1">
                  {{ kpi.value }}
                </div>
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </VCol>
  </VRow>
</template>
