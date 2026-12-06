/*
 * =====================================================================
 * CHỨC NĂNG FILE: Gom toàn bộ mục menu điều hướng ngang từ các Modules đang bật.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE: default export -> mảng nav item đã lọc bỏ `{ heading }`.
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : các file `Modules/<Name>/resources/js/navigation.js` qua `import.meta.glob`.
 * - OUTPUT: array nav item dùng cho `<HorizontalNavLayout :nav-items>`.
 * =====================================================================
 */

const moduleNavModules = import.meta.glob(
  '../../../../Modules/*/resources/js/navigation.js',
  { eager: true },
)

const sortedModuleNav = Object.entries(moduleNavModules)
  .map(([file, mod]) => ({
    file,
    order: mod.order ?? 100,
    position: mod.position ?? 'bottom',
    items: mod.default ?? [],
  }))
  .sort((a, b) => a.order - b.order)

const stripHeadings = items => items.filter(item => !('heading' in item))

const topModuleNav = sortedModuleNav
  .filter(entry => entry.position === 'top')
  .flatMap(entry => stripHeadings(entry.items))

const bottomModuleNav = sortedModuleNav
  .filter(entry => entry.position !== 'top')
  .flatMap(entry => stripHeadings(entry.items))

export default [...topModuleNav, ...bottomModuleNav]
