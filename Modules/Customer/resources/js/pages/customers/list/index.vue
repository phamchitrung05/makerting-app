<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách khách hàng CRM.
  =====================================================================

  Trang shell ghép nối `CustomerList` tại route
  `/admin/customer/customers/list` (`admin-customer-customers-list`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (ủy quyền toàn bộ logic cho `CustomerList`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/customer/customers/list`.
  - OUTPUT: Render `CustomerList`.
  =====================================================================
-->
<script setup>
import CustomerList from '../../../views/CustomerList.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <CustomerList />
</template>
