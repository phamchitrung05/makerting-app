/*
 * =====================================================================
 * CHỨC NĂNG FILE: Đổi địa chỉ quản trị hiển thị trên trình duyệt theo Cài đặt.
 * =====================================================================
 * Trong code giao diện mọi route và link vẫn viết `/admin/...`. File này chỉ
 * đổi đoạn đầu khi đọc và ghi thanh địa chỉ, nên không phải sửa từng màn hình.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - currentAdminPath(): đường dẫn đang dùng, máy chủ gắn sẵn trong trang.
 * - replaceAdminPrefix(): thay đoạn đầu địa chỉ.
 * - withAdminPath(): bọc history của Vue Router.
 *
 * INPUT/OUTPUT: history gốc + tên đường dẫn → history hai chiều `/admin` ↔ `/<tên>`.
 * =====================================================================
 */
export const INTERNAL_ADMIN_PATH = 'admin'

/* CHỨC NĂNG: Đọc đường dẫn quản trị đang dùng. INPUT: không. OUTPUT: string, mặc định `admin`. */
export const currentAdminPath = () => window.__ADMIN_PATH__ || INTERNAL_ADMIN_PATH

/* CHỨC NĂNG: Thay đoạn đầu địa chỉ khi khớp trọn tên. INPUT: địa chỉ, tên cũ, tên mới. OUTPUT: địa chỉ mới. */
export function replaceAdminPrefix(location, from, to) {
  const prefix = `/${from}`
  const next = location[prefix.length]

  return location.startsWith(prefix) && (next === undefined || '/?#'.includes(next))
    ? `/${to}${location.slice(prefix.length)}`
    : location
}

/*
 * CHỨC NĂNG: Bọc history để Vue Router thấy `/admin/...`, còn người dùng thấy đường dẫn đã đặt.
 * INPUT: history của createWebHistory, tên đường dẫn. OUTPUT: history cùng giao diện với bản gốc.
 * SIDE EFFECT: không thêm gì ngoài thao tác của history gốc.
 */
export function withAdminPath(history, adminPath = currentAdminPath()) {
  if (adminPath === INTERNAL_ADMIN_PATH)
    return history

  const toInternal = location => replaceAdminPrefix(location, adminPath, INTERNAL_ADMIN_PATH)
  const toExternal = location => replaceAdminPrefix(location, INTERNAL_ADMIN_PATH, adminPath)

  return {
    base: history.base,
    get location() {
      return toInternal(history.location)
    },
    get state() {
      return history.state
    },
    push: (to, data) => history.push(toExternal(to), data),
    replace: (to, data) => history.replace(toExternal(to), data),
    go: (delta, triggerListeners) => history.go(delta, triggerListeners),
    listen: callback => history.listen((to, from, info) => callback(toInternal(to), toInternal(from), info)),
    createHref: location => history.createHref(toExternal(location)),
    destroy: () => history.destroy(),
  }
}
