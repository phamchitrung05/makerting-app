<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối danh sách sản phẩm / hạng mục đặt hàng (`items`).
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
        Chọn từ danh mục sản phẩm có sẵn hoặc tự nhập tên sản phẩm / quy cách in ấn riêng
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

      <div class="d-flex flex-column gap-4">
        <div
          v-for="(item, idx) in form.items"
          :key="idx"
          class="pa-4 rounded border bg-var-theme-background"
        >
          <div class="d-flex align-center justify-space-between mb-3">
            <span class="text-body-2 font-weight-medium text-primary">
              Hạng mục #{{ idx + 1 }}
            </span>
            <div class="d-flex align-center gap-3">
              <span class="text-body-2 font-weight-medium">
                Thành tiền: {{ formatOrderMoney(lineTotal(item)) }}
              </span>
              <VBtn
                v-if="form.items.length > 1"
                icon="tabler-trash"
                size="x-small"
                color="error"
                variant="tonal"
                :disabled="disabled"
                @click="removeItem(idx)"
              />
            </div>
          </div>

          <VRow>
            <VCol
              cols="12"
              :md="variantsFor(item).length ? 6 : 12"
            >
              <AppAutocomplete
                :model-value="item.product_id"
                label="Chọn sản phẩm từ hệ thống (tùy chọn)"
                placeholder="Tìm tên sản phẩm hoặc mã SKU..."
                :items="productOptions"
                item-title="name"
                item-value="id"
                :loading="lookupLoading"
                clearable
                no-filter
                :disabled="disabled"
                @update:search="onSearchProducts"
                @update:model-value="val => onSelectCatalogProduct(idx, val)"
              >
                <template #item="{ props: itemProps, item: opt }">
                  <VListItem v-bind="itemProps">
                    <template #subtitle>
                      {{ opt.raw.sku ? `SKU: ${opt.raw.sku} • ` : '' }}{{ formatOrderMoney(opt.raw.price) }}/{{ opt.raw.unit }}
                    </template>
                  </VListItem>
                </template>
              </AppAutocomplete>
            </VCol>

            <VCol
              v-if="variantsFor(item).length"
              cols="12"
              md="6"
            >
              <AppSelect
                :model-value="item.product_variant_id"
                label="Biến thể sản phẩm"
                :items="variantsFor(item)"
                item-title="name"
                item-value="id"
                clearable
                :disabled="disabled"
                @update:model-value="val => onSelectVariant(idx, val)"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="item.product_name"
                label="Tên sản phẩm hiển thị trên đơn *"
                placeholder="VD: Hộp giấy Kraft nắp gài 20x15x8cm"
                maxlength="191"
                :disabled="disabled"
                :rules="[v => !!(v && v.trim()) || 'Vui lòng nhập tên sản phẩm']"
                :error-messages="props.errors[`items.${idx}.product_name`]"
              />
            </VCol>

            <VCol
              cols="12"
              md="3"
            >
              <AppTextField
                v-model="item.sku"
                label="Mã SKU"
                placeholder="VD: HG-KR-01"
                maxlength="80"
                :disabled="disabled"
              />
            </VCol>

            <VCol
              cols="12"
              md="3"
            >
              <AppTextField
                v-model="item.unit"
                label="Đơn vị tính"
                placeholder="cái / hộp"
                maxlength="50"
                :disabled="disabled"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="item.quantity"
                type="number"
                min="1"
                step="1"
                label="Số lượng *"
                :disabled="disabled"
                :rules="[v => Number(v) >= 1 || 'Tối thiểu là 1']"
                :error-messages="props.errors[`items.${idx}.quantity`]"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="item.unit_price"
                type="number"
                min="0"
                step="100"
                label="Đơn giá (VNĐ) *"
                :disabled="disabled"
                :error-messages="props.errors[`items.${idx}.unit_price`]"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                :model-value="formatOrderMoney(lineTotal(item))"
                label="Thành tiền dòng"
                readonly
                disabled
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="item.specifications_note"
                label="Ghi chú quy cách / in ấn"
                placeholder="VD: Cán màng mờ, ép kim logo vàng, giao file thiết kế qua Zalo..."
                maxlength="1000"
                :disabled="disabled"
              />
            </VCol>
          </VRow>
        </div>
      </div>
    </VCardText>
  </VCard>
</template>
