<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách Kho hàng ký gửi (`/admin/customer-stock/stocks/list`).
  =====================================================================

  Là vỏ route mỏng (Composition Surface) giữ cấu trúc gọn nhẹ theo chuẩn
  FRONTEND-FOLDER-NAMING-STANDARD và ủy quyền toàn bộ giao diện cho `CustomerStockList`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo `definePage` layout mặc định).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/customer-stock/stocks/list`.
  - OUTPUT: Render màn hình `<CustomerStockList />`.
  =====================================================================
-->
<script setup>
import CustomerStockList from '../../../views/CustomerStockList.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <CustomerStockList />
</template>
