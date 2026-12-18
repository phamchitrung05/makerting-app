/*
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký card Lịch sử giao hàng lên trang chi tiết Khách hàng.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA MODULE:
 * - INPUT : Bản ghi `customer` tại `CustomerEdit`.
 * - OUTPUT: Cấu hình panel `ShippingHistoryCard`.
 * =====================================================================
 */
import ShippingHistoryCard from './components/ShippingHistoryCard.vue'

export const order = 20

export default [
  {
    key: 'customer-shipping-history',
    component: ShippingHistoryCard,
    getProps: customer => ({
      customerId: customer.id,
      canCreate: false,
      title: 'Lịch sử các đợt giao hàng của khách',
      subtitle: 'Danh sách toàn bộ phiếu xuất từ Kho ký gửi và giao đơn hàng cho khách này',
    }),
  },
]
