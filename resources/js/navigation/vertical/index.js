/*
 * =====================================================================
 * CHỨC NĂNG FILE: Gom toàn bộ mục menu Sidebar dọc từ các Modules đang bật.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE: default export -> mảng nav item đã sắp xếp.
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : các file `Modules/<Name>/resources/js/navigation.js` qua `import.meta.glob`.
 * - OUTPUT: array nav item dùng cho `<VerticalNavLayout :nav-items>`.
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

const topModuleNav = sortedModuleNav
  .filter(entry => entry.position === 'top')
  .flatMap(entry => entry.items)

const bottomModuleNav = sortedModuleNav
  .filter(entry => entry.position !== 'top')
  .flatMap(entry => entry.items)

export default [...topModuleNav, ...bottomModuleNav]
