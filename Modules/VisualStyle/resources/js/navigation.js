/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục menu Sidebar cho module VisualStyle.
 * =====================================================================
 * Đặt ngay sau WritingStyle (order = 62, position = 'top') với 2 mục con:
 * 1. Hồ sơ Visual Styles (/admin/visual-style/list)
 * 2. Kho Chất liệu & Pinterest (/admin/visual-style/ingredients)
 * =====================================================================
 */
export const order = 63

export const position = 'top'

export default [
  {
    title: 'Visual Styles',
    icon: { icon: 'tabler-photo-spark' },
    children: [
      {
        title: 'Hồ sơ Visual Styles',
        to: 'admin-visual-style-list',
      },
      {
        title: 'Kho Chất liệu & Pinterest',
        to: 'admin-visual-style-ingredients',
      },
    ],
  },
]
