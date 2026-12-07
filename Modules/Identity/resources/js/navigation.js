/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo mục điều hướng sidebar cho module Identity.
 * =====================================================================
 * Tạo nhóm phân cách 'USER & ROLE' chứa:
 * - User (`admin-identity-users`)
 * - Nhân sự & Quyền (Nhóm kênh + Vai trò & Quyền)
 *
 * INPUT/OUTPUT:
 * - export const order: thứ tự gom trong nhóm điều hướng dưới cùng.
 * - default export: mảng nav item theo chuẩn Vuexy (`{ heading }`, `{ title, icon, to | children }`).
 * =====================================================================
 */
export const order = 10

export default [
  { heading: 'USER & ROLE' },
  {
    title: 'User',
    icon: { icon: 'tabler-user' },
    to: 'admin-identity-users-list',
  },
  {
    title: 'Nhân sự & Quyền',
    icon: { icon: 'tabler-shield-lock' },
    children: [
      { title: 'Nhóm kênh', to: 'admin-identity-channel-groups' },
      { title: 'Vai trò & Quyền', to: 'admin-identity-roles-list' },
    ],
  },
]
