/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục menu 'Thanh toán' trong nhóm SHOP trên Sidebar.
 * =====================================================================
 *
 * Đặt tại `order = 60.48`, `position = 'top'` để nằm ngay dưới mục
 * `'Vận chuyển'` (`60.47`) và ngay trên `'Sản phẩm'` (`60.5`) trong nhóm `'SHOP'`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: xác định thứ tự hiển thị trên sidebar Vuexy.
 * - default export: mảng item điều hướng tới danh sách Thanh toán & Công nợ.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Mảng cấu hình menu điều hướng cho VerticalNav / HorizontalNav.
 * =====================================================================
 */
export const order = 60.48

export const position = 'top'

export default [
  {
    title: 'Thanh toán',
    icon: { icon: 'tabler-cash-register' },
    to: 'admin-payment-payments-list',
  },
]
