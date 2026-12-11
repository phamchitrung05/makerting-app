<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route chỉnh sửa sản phẩm.
  =====================================================================

  Đọc `route.params.id` và truyền sang `ProductEdit` tại route
  `/admin/product/products/edit/:id` (`admin-product-products-edit-id`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - productId: computed từ `route.params.id`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id`.
  - OUTPUT: Render `ProductEdit`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import ProductEdit from '../../../views/ProductEdit.vue'

definePage({ meta: { layout: 'default' } })

const route = useRoute()
const productId = computed(() => route.params.id)
</script>

<template>
  <ProductEdit :product-id="productId" />
</template>
