/*
 * =====================================================================
 * CHỨC NĂNG FILE: Gom các panel mở rộng cho trang chi tiết Khách hàng (`CustomerEdit`).
 * =====================================================================
 *
 * Dùng `import.meta.glob` theo mô hình Registry của `navigation.js` để các
 * module tầng trên (`CustomerStock`, `Shipping`, `Payment`...) tự đăng ký
 * card hiển thị trên trang chi tiết khách hàng mà `Customer` không cần
 * import cứng chéo module.
 *
 * CÁC HÀM EXPORT:
 * - getCustomerDetailPanels(): trả về danh sách panel đã sắp xếp theo `order`.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : Các file `Modules/<Name>/resources/js/customerDetailPanels.js`.
 * - OUTPUT: Array<{ key: string, component: Component, getProps: Function }>.
 * =====================================================================
 */
import { markRaw } from 'vue'

const panelModules = import.meta.glob(
  '../../../../*/resources/js/customerDetailPanels.js',
  { eager: true },
)

const resolvedPanels = Object.entries(panelModules)
  .map(([file, mod]) => ({
    file,
    order: mod.order ?? 100,
    panels: Array.isArray(mod.default) ? mod.default : [],
  }))
  .sort((a, b) => a.order - b.order)
  .flatMap(entry => entry.panels)
  .filter(panel => panel && panel.component)
  .map(panel => ({
    ...panel,
    component: markRaw(panel.component),
    getProps: typeof panel.getProps === 'function' ? panel.getProps : () => ({}),
  }))

/**
 * CHỨC NĂNG: Trả về danh sách panel mở rộng cho trang chi tiết khách hàng.
 * INPUT: không. OUTPUT: Array<Object>.
 */
export function getCustomerDetailPanels() {
  return resolvedPanels
}
