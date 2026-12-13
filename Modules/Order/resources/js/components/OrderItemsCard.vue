<!--
  =====================================================================
  CHỨC NĂNG FILE: Bảng repeater danh sách sản phẩm đặt hàng (`items`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { createDefaultOrderItem, formatOrderMoney } from '../data/orderStaticData'
import { orderApi } from '../services/orderApi'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderItemsCard' })

const productOptions = ref([])
const lookupLoading = shallowRef(false)
let debounceTimer = null

async function fetchProducts(keyword = '') {
  lookupLoading.value = true
  try {
    const res = await orderApi.lookupProducts({ search: keyword, limit: 20 })

    productOptions.value = Array.isArray(res?.items) ? res.items : []
  } catch {
    productOptions.value = []
  } finally {
    lookupLoading.value = false
  }
}

function onSearchProducts(val) {
  clearTimeout(debounceTimer)
  debounceTimer = setTimeout(() => {
    fetchProducts(val || '')
  }, 300)
}

function variantsFor(item) {
  if (!item?.product_id)
    return []

  const matched = productOptions.value.find(p => Number(p.id) === Number(item.product_id))

  return Array.isArray(matched?.variants) ? matched.variants : []
}

function skuOptionsFor(item) {
  return variantsFor(item)
    .filter(v => Boolean(v?.sku))
    .map(v => ({
      sku: String(v.sku),
      name: v.name,
      price: Number(v.price ?? 0),
      variant_id: Number(v.id),
    }))
}

function onSelectCatalogProduct(index, productId) {
  const row = form.value.items[index]
  if (!row)
    return

  if (!productId) {
    row.product_id = null
    row.product_variant_id = null
    row.variant_name = ''

    return
  }

  const product = productOptions.value.find(p => Number(p.id) === Number(productId))
  if (!product)
    return

  row.product_id = Number(product.id)
  row.product_name = product.name
  row.sku = product.sku || ''
  row.unit = product.unit || 'cái'
  row.unit_price = Number(product.price ?? 0)
  row.product_variant_id = null
  row.variant_name = ''

  if (Array.isArray(product.variants) && product.variants.length) {
    const defVariant = product.variants.find(v => v.is_default) || product.variants[0]
    if (defVariant) {
      row.product_variant_id = Number(defVariant.id)
      row.variant_name = defVariant.name
      row.unit_price = Number(defVariant.price ?? row.unit_price)
      if (defVariant.sku)
        row.sku = defVariant.sku
    }
  }
}

function onProductInput(index, val) {
  const row = form.value.items[index]
  if (!row)
    return

  if (val && typeof val === 'object') {
    onSelectCatalogProduct(index, val.id)

    return
  }

  const text = String(val ?? '')
  const matchedCatalog = productOptions.value.find(p => p.name === text)
  if (matchedCatalog && Number(row.product_id) === Number(matchedCatalog.id)) {
    row.product_name = text

    return
  }

  if (text !== row.product_name) {
    row.product_id = null
    row.product_variant_id = null
    row.variant_name = ''
  }

  row.product_name = text
}

function onSkuInput(index, val) {
  const row = form.value.items[index]
  if (!row)
    return

  if (val && typeof val === 'object') {
    row.sku = String(val.sku || '')
    row.product_variant_id = Number(val.variant_id)
    row.variant_name = val.name || ''
    row.unit_price = Number(val.price ?? row.unit_price)

    return
  }

  row.sku = String(val ?? '')
}

function addItem() {
  if (!Array.isArray(form.value.items))
    form.value.items = []

  form.value.items.push(createDefaultOrderItem())
}

function removeItem(index) {
  if (!Array.isArray(form.value.items) || form.value.items.length <= 1)
    return

  form.value.items.splice(index, 1)
}

function lineTotal(item) {
  return Math.max(1, Number(item?.quantity || 1)) * Math.max(0, Number(item?.unit_price || 0))
}

function formatAmountNumber(value) {
  return new Intl.NumberFormat('vi-VN').format(Math.round(Number(value || 0)))
}

onMounted(() => {
  fetchProducts()
})

onBeforeUnmount(() => {
  clearTimeout(debounceTimer)
})
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <template #prepend>
        <VIcon
          icon="tabler-box"
          size="22"
          class="text-medium-emphasis"
        />
      </template>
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
            <div class="order-repeater__th">
              Sản phẩm<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th">
              SKU<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th">
              Đơn giá<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th">
              Số lượng<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th">
              Dịch vụ in ly
            </div>
            <div class="order-repeater__th">
              Tiền sản phẩm<span class="text-error">*</span>
            </div>
            <div class="order-repeater__th order-repeater__th--action" />
          </div>

          <!-- Các dòng sản phẩm -->
          <div class="order-repeater__body">
            <div
              v-for="(item, idx) in form.items"
              :key="idx"
              class="order-repeater__row"
            >
              <!-- Sản phẩm* -->
              <div class="order-repeater__cell">
                <AppCombobox
                  :model-value="item.product_name"
                  placeholder="Chọn một tùy chọn"
                  :items="productOptions"
                  item-title="name"
                  item-value="id"
                  return-object
                  :loading="lookupLoading"
                  clearable
                  no-filter
                  density="compact"
                  hide-details="auto"
                  :disabled="disabled"
                  :rules="[v => !!(typeof v === 'object' ? v?.name : v)?.trim() || 'Vui lòng chọn hoặc nhập sản phẩm']"
                  :error-messages="props.errors[`items.${idx}.product_name`]"
                  @update:search="onSearchProducts"
                  @update:model-value="val => onProductInput(idx, val)"
                >
                  <template #item="{ props: itemProps, item: opt }">
                    <VListItem v-bind="itemProps">
                      <template #subtitle>
                        {{ opt.raw.sku ? `SKU: ${opt.raw.sku} • ` : '' }}{{ formatOrderMoney(opt.raw.price) }}/{{ opt.raw.unit }}
                      </template>
                    </VListItem>
                  </template>
                </AppCombobox>
              </div>

              <!-- SKU* -->
              <div class="order-repeater__cell">
                <AppCombobox
                  :model-value="item.sku"
                  placeholder="Chọn hoặc nhập SKU"
                  :items="skuOptionsFor(item)"
                  item-title="sku"
                  item-value="sku"
                  return-object
                  clearable
                  density="compact"
                  hide-details="auto"
                  :disabled="disabled"
                  :rules="[v => !!(typeof v === 'object' ? v?.sku : v)?.trim() || 'Vui lòng nhập SKU']"
                  :error-messages="props.errors[`items.${idx}.sku`]"
                  @update:model-value="val => onSkuInput(idx, val)"
                >
                  <template #item="{ props: skuProps, item: skuOpt }">
                    <VListItem v-bind="skuProps">
                      <template #subtitle>
                        {{ skuOpt.raw.name }} • {{ formatOrderMoney(skuOpt.raw.price) }}
                      </template>
                    </VListItem>
                  </template>
                </AppCombobox>
              </div>

              <!-- Đơn giá* -->
              <div class="order-repeater__cell">
                <AppTextField
                  v-model.number="item.unit_price"
                  type="number"
                  min="0"
                  step="100"
                  placeholder="0"
                  density="compact"
                  hide-details="auto"
                  class="order-repeater__currency-input"
                  :disabled="disabled"
                  :rules="[v => (v !== '' && v !== null && Number(v) >= 0) || 'Nhập đơn giá']"
                  :error-messages="props.errors[`items.${idx}.unit_price`]"
                >
                  <template #append-inner>
                    <span class="order-repeater__unit-addon">đ</span>
                  </template>
                </AppTextField>
              </div>

              <!-- Số lượng* -->
              <div class="order-repeater__cell">
                <AppTextField
                  v-model.number="item.quantity"
                  type="number"
                  min="1"
                  step="1"
                  placeholder="1"
                  density="compact"
                  hide-details="auto"
                  :disabled="disabled"
                  :rules="[v => Number(v) >= 1 || 'Tối thiểu là 1']"
                  :error-messages="props.errors[`items.${idx}.quantity`]"
                />
              </div>

              <!-- Dịch vụ in ly -->
              <div class="order-repeater__cell">
                <AppTextField
                  v-model="item.specifications_note"
                  placeholder=""
                  maxlength="1000"
                  density="compact"
                  hide-details="auto"
                  :disabled="disabled"
                />
              </div>

              <!-- Tiền sản phẩm* -->
              <div class="order-repeater__cell">
                <AppTextField
                  :model-value="formatAmountNumber(lineTotal(item))"
                  density="compact"
                  hide-details="auto"
                  class="order-repeater__currency-input"
                  readonly
                >
                  <template #append-inner>
                    <span class="order-repeater__unit-addon">đ</span>
                  </template>
                </AppTextField>
              </div>

              <!-- Xóa dòng -->
              <div class="order-repeater__cell order-repeater__cell--action">
                <VBtn
                  icon="tabler-trash"
                  size="small"
                  color="error"
                  variant="text"
                  :disabled="disabled || form.items.length <= 1"
                  @click="removeItem(idx)"
                />
              </div>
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
          :disabled="disabled"
          @click="addItem"
        >
          Thêm sản phẩm
        </VBtn>
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped lang="scss">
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
    48px;
}

.order-repeater__header {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.order-repeater__th {
  padding: 12px 10px;
  text-align: center;
  font-size: 0.875rem;
  font-weight: 600;
  color: rgba(var(--v-theme-on-surface), 0.87);
  border-right: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  white-space: nowrap;

  &:last-child {
    border-right: none;
  }
}

.order-repeater__row {
  align-items: start;
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));

  &:last-child {
    border-bottom: none;
  }
}

.order-repeater__cell {
  padding: 12px 8px;

  &--action {
    display: flex;
    align-items: center;
    justify-content: center;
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
  font-size: 0.875rem;
  color: rgba(var(--v-theme-on-surface), 0.68);
  border-left: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.02);
}
</style>
