/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục menu 'Vận chuyển' trong nhóm SHOP trên Sidebar.
 * =====================================================================
 *
 * Đặt tại `order = 60.47`, `position = 'top'` để nằm ngay dưới mục
 * `'Kho ký gửi'` (`60.45`) và ngay trên `'Sản phẩm'` (`60.5`) trong nhóm `'SHOP'`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: xác định thứ tự hiển thị trên sidebar Vuexy.
 * - default export: mảng item điều hướng tới danh sách Phiếu giao hàng.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Không có.
 * - OUTPUT: Mảng cấu hình menu điều hướng cho VerticalNav / HorizontalNav.
 * =====================================================================
 */
export const order = 60.47

export const position = 'top'

export default [
  {
    title: 'Vận chuyển',
    icon: { icon: 'tabler-truck-delivery' },
    to: 'admin-shipping-shipments-list',
  },
]
