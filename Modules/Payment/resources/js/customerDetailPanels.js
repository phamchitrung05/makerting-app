/*
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký card Lịch sử thanh toán lên trang chi tiết Khách hàng.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA MODULE:
 * - INPUT : Bản ghi `customer` tại `CustomerEdit`.
 * - OUTPUT: Cấu hình panel `PaymentHistoryCard`.
 * =====================================================================
 */
import PaymentHistoryCard from './components/PaymentHistoryCard.vue'

export const order = 30

export default [
  {
    key: 'customer-payment-history',
    component: PaymentHistoryCard,
    getProps: customer => ({
      customerId: customer.id,
      canCreate: false,
      title: 'Lịch sử thanh toán & Công nợ của khách',
      subtitle: 'Toàn bộ giao dịch đặt cọc, thu nhiều đợt và hoàn tiền của khách hàng này',
    }),
  },
]
