/*
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo redirect gốc của khu vực Admin và route bổ sung
 * cho Vue Router (chỉ hoạt động dưới tiền tố `/admin/*`).
 * =====================================================================
 *
 * INPUT/OUTPUT:
 * - redirects: chuyển hướng `/admin` theo trạng thái đăng nhập về `admin-login`
 *   hoặc `admin-omni-inbox-chat`; giữ redirect tương thích media cũ.
 * - routes: mảng route bổ sung.
 * =====================================================================
 */

export const redirects = [
  {
    path: '/admin',
    name: 'admin-index',
    redirect: to => {
      const userData = useCookie('userData')
      const accessToken = useCookie('accessToken')
      const isLoggedIn = !!(userData.value && accessToken.value)

      if (!isLoggedIn)
        return { name: 'admin-login', query: to.query }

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
