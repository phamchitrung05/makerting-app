/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo redirect gốc và route bổ sung cho Vue Router.
 * =====================================================================
 *
 * INPUT/OUTPUT:
 * - redirects: chuyển hướng `/` theo trạng thái đăng nhập về `login` hoặc `admin-omni-inbox-chat`.
 * - routes: mảng route bổ sung (hiện chỉ giữ redirect tương thích).
 * =====================================================================
 */

export const redirects = [
  {
    path: '/',
    name: 'index',
    redirect: to => {
      const userData = useCookie('userData')
      const accessToken = useCookie('accessToken')
      const isLoggedIn = !!(userData.value && accessToken.value)

      if (!isLoggedIn)
        return { name: 'login', query: to.query }

      return { name: 'admin-omni-inbox-chat' }
    },
  },
  {
    path: '/admin/media/media',
    name: 'admin-media-legacy-redirect',
    redirect: () => ({ name: 'admin-media' }),
  },
]

export const routes = []
