/*
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký card Kho ký gửi lên trang chi tiết Khách hàng.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA MODULE:
 * - INPUT : Bản ghi `customer` tại `CustomerEdit`.
 * - OUTPUT: Cấu hình panel `CustomerConsignmentStockCard`.
 * =====================================================================
 */
import CustomerConsignmentStockCard from './components/CustomerConsignmentStockCard.vue'

export const order = 10

export default [
  {
    key: 'customer-consignment-stock',
    component: CustomerConsignmentStockCard,
    getProps: customer => ({
      customerId: customer.id,
    }),
  },
]
