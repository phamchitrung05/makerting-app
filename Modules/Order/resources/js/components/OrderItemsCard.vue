<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối danh sách sản phẩm đặt hàng theo từng hàng 6 cột (`items`).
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

function onSelectVariant(index, variantId) {
  const row = form.value.items[index]
  if (!row)
    return

  if (!variantId) {
    row.product_variant_id = null
    row.variant_name = ''

    return
  }

  const variant = variantsFor(row).find(v => Number(v.id) === Number(variantId))
  if (!variant)
    return

  row.product_variant_id = Number(variant.id)
  row.variant_name = variant.name
  row.unit_price = Number(variant.price ?? row.unit_price)
  if (variant.sku)
    row.sku = variant.sku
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
      <template #title>
        Danh sách sản phẩm đặt hàng
      </template>
      <template #subtitle>
        Chọn từ danh mục sản phẩm có sẵn hoặc nhập trực tiếp sản phẩm, SKU và dịch vụ in ly trên từng hàng
      </template>
      <template #append>
        <VBtn
          variant="tonal"
          color="primary"
          size="small"
          prepend-icon="tabler-plus"
          :disabled="disabled"
          @click="addItem"
        >
          Thêm dòng
        </VBtn>
      </template>
    </VCardItem>

    <VCardText>
      <VAlert
        v-if="props.errors.items"
        type="error"
        variant="tonal"
        class="mb-4"
      >
        {{ props.errors.items }}
      </VAlert>

      <div class="order-items-table">
        <!-- Header 1 hàng (desktop md+) -->
        <div class="order-items-table__header d-none d-md-grid">
          <div class="order-items-table__th">
            Sản phẩm <span class="text-error">*</span>
          </div>
          <div class="order-items-table__th">
            SKU <span class="text-error">*</span>
          </div>
          <div class="order-items-table__th">
            Đơn giá <span class="text-error">*</span>
          </div>
          <div class="order-items-table__th">
            Số lượng <span class="text-error">*</span>
          </div>
          <div class="order-items-table__th">
            Dịch vụ in ly
          </div>
          <div class="order-items-table__th">
            Tiền sản phẩm <span class="text-error">*</span>
          </div>
          <div />
        </div>

        <!-- Danh sách từng hàng sản phẩm -->
        <div class="d-flex flex-column gap-3">
          <div
            v-for="(item, idx) in form.items"
            :key="idx"
            class="order-items-table__row rounded border pa-3 pa-md-2"
          >
            <!-- Cột 1: Sản phẩm* -->
            <div class="order-items-table__cell">
              <span class="d-md-none text-caption font-weight-medium mb-1 d-block">
                Sản phẩm <span class="text-error">*</span>
              </span>
              <AppCombobox
                :model-value="item.product_name"
                placeholder="Chọn hoặc nhập tên sản phẩm..."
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
                :rules="[v => !!(typeof v === 'object' ? v?.name : v)?.trim() || 'Vui lòng nhập sản phẩm']"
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

              <AppSelect
                v-if="variantsFor(item).length"
                :model-value="item.product_variant_id"
                placeholder="Chọn biến thể..."
                :items="variantsFor(item)"
                item-title="name"
                item-value="id"
                clearable
                density="compact"
                hide-details="auto"
                class="mt-2"
                :disabled="disabled"
                @update:model-value="val => onSelectVariant(idx, val)"
              />
            </div>

            <!-- Cột 2: SKU* -->
            <div class="order-items-table__cell">
              <span class="d-md-none text-caption font-weight-medium mb-1 d-block">
                SKU <span class="text-error">*</span>
              </span>
              <AppTextField
                v-model="item.sku"
                placeholder="VD: LY-PP-500"
                maxlength="80"
                density="compact"
                hide-details="auto"
                :disabled="disabled"
                :rules="[v => !!(v && String(v).trim()) || 'Vui lòng nhập SKU']"
                :error-messages="props.errors[`items.${idx}.sku`]"
              />
            </div>

            <!-- Cột 3: Đơn giá* -->
            <div class="order-items-table__cell">
              <span class="d-md-none text-caption font-weight-medium mb-1 d-block">
                Đơn giá <span class="text-error">*</span>
              </span>
              <AppTextField
                v-model.number="item.unit_price"
                type="number"
                min="0"
                step="100"
                placeholder="0"
                density="compact"
                hide-details="auto"
                :disabled="disabled"
                :rules="[v => (v !== '' && v !== null && Number(v) >= 0) || 'Nhập đơn giá']"
                :error-messages="props.errors[`items.${idx}.unit_price`]"
              />
            </div>

            <!-- Cột 4: Số lượng* -->
            <div class="order-items-table__cell">
              <span class="d-md-none text-caption font-weight-medium mb-1 d-block">
                Số lượng <span class="text-error">*</span>
              </span>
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

            <!-- Cột 5: Dịch vụ in ly -->
            <div class="order-items-table__cell">
              <span class="d-md-none text-caption font-weight-medium mb-1 d-block">
                Dịch vụ in ly
              </span>
              <AppTextField
                v-model="item.specifications_note"
                placeholder="Dịch vụ in ly (sẽ nối Product)..."
                maxlength="1000"
                density="compact"
                hide-details="auto"
                :disabled="disabled"
              />
            </div>

            <!-- Cột 6: Tiền sản phẩm* -->
            <div class="order-items-table__cell">
              <span class="d-md-none text-caption font-weight-medium mb-1 d-block">
                Tiền sản phẩm <span class="text-error">*</span>
              </span>
              <AppTextField
                :model-value="formatOrderMoney(lineTotal(item))"
                density="compact"
                hide-details="auto"
                readonly
                disabled
              />
            </div>

            <!-- Nút xóa hàng -->
            <div class="order-items-table__action d-flex justify-end align-center">
              <VBtn
                v-if="form.items.length > 1"
                icon="tabler-trash"
                size="small"
                color="error"
                variant="text"
                :disabled="disabled"
                @click="removeItem(idx)"
              />
            </div>
          </div>
        </div>
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped lang="scss">
.order-items-table__header,
.order-items-table__row {
  display: grid;
  grid-template-columns: 1fr;
  gap: 12px;
  align-items: start;
}

.order-items-table__header {
  padding: 8px;
  margin-bottom: 8px;
  border-radius: 6px;
  background: rgba(var(--v-theme-on-surface), 0.04);
}

.order-items-table__th {
  font-size: 0.8125rem;
  font-weight: 600;
  color: rgba(var(--v-theme-on-surface), 0.78);
  white-space: nowrap;
}

@media (min-width: 960px) {
  .order-items-table__header,
  .order-items-table__row {
    grid-template-columns:
      minmax(210px, 2.5fr)
      minmax(115px, 1.15fr)
      minmax(115px, 1.15fr)
      minmax(90px, 0.85fr)
      minmax(160px, 1.8fr)
      minmax(125px, 1.2fr)
      40px;
  }

  .order-items-table__action {
    min-height: 40px;
  }
}
</style>
