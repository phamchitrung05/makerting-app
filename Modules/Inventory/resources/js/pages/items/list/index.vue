<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách Tồn kho (`/admin/inventory/items/list`).
  =====================================================================
-->
<script setup>
import InventoryList from '../../../views/InventoryList.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <InventoryList />
</template>
