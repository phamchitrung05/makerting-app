/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục menu 'Kho ký gửi' trong nhóm SHOP trên Sidebar.
 * =====================================================================
 *
 * Đặt tại `order = 60.48`, `position = 'top'` để nằm dưới `'Tồn kho'` (`60.45`)
 * trong nhóm `'SHOP'`.
 *
 * CÁC HÀM/HẰNG SỐ TRONG FILE:
 * - order / position: xác định thứ tự hiển thị trên sidebar Vuexy.
 * - default export: mảng item điều hướng tới danh sách Kho ký gửi.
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
    title: 'Kho ký gửi',
    icon: { icon: 'tabler-packages' },
    to: 'admin-customer-stock-stocks-list',
  },
]
