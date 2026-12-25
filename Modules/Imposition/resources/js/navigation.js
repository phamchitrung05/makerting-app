/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục menu Sidebar cho module Imposition.
 * =====================================================================
 *
 * Đặt `order = 60.45`, `position = 'top'` để nằm ngay dưới nhóm `'SHOP'`
 * (`Order`, `Sản phẩm`, `Dịch vụ`), đồng bộ luồng vận hành báo giá & in ấn.
 * =====================================================================
 */
export const order = 60.45

export const position = 'top'

export default [
  {
    title: 'Bình file In ấn',
    icon: { icon: 'tabler-layout-grid-add' },
    to: 'admin-imposition',
  },
]
