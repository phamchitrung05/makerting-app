/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý luồng Phối đa phương án & chốt gu
 * (`useVisualExplorationStore`).
 * =====================================================================
 * Tuân thủ quy ước 3 phần đối xứng:
 * - File: `stores/visualExploration.js`
 * - Export: `useVisualExplorationStore`
 * - ID: `'visualExploration'`
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - loadPalettes(): Nạp riêng các bảng dùng chung đã phân tích, không đổi bộ lọc Kho.
 * - planPack(payload): Lập công thức bộ phương án mới và tick sẵn mẫu chưa có ảnh.
 * - loadPack(id, opts): Tải bộ phương án; hỗ trợ tải ngầm không làm mất tick.
 * - loadRecent(params): Tải danh sách 10 bộ phương án gần đây.
 * - generate(ids): Gửi yêu cầu tạo ảnh cho các mẫu đã chọn.
 * - selectVariant(payload): Chốt mẫu đã chọn cho khách.
 * - loadTasteProfile(customerId): Tải gu đã nhớ của khách, chống đè phản hồi trễ.
 * - toggleVariantCheck(variantId): Bật/tắt tick chọn một mẫu.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import { visualIngredientApi } from '../services/visualIngredientApi'
import { visualExplorationApi } from '../services/visualExplorationApi'

export const useVisualExplorationStore = defineStore('visualExploration', () => {
  const palettes = shallowRef([])
  const loadingPalettes = shallowRef(false)
  const paletteError = shallowRef('')

  /**
   * CHỨC NĂNG: Nạp các trang bảng màu, giữ dữ liệu gọn cho ô chọn.
   * INPUT: Không. OUTPUT: Cập nhật danh sách và lỗi. SIDE EFFECT: Đọc API Kho.
   */
  async function loadPalettes() {
    if (loadingPalettes.value)
      return

    loadingPalettes.value = true
    paletteError.value = ''
    try {
      const options = []
      let lastPage = 1
      for (let page = 1; page <= lastPage; page++) {
        const data = await visualIngredientApi.list({
          page, per_page: 100, ingredient_category: 'color_palette', analyzed: 1, include_style_images: 1,
        })

        lastPage = data.pagination?.last_page ?? 1
        for (const item of data.items) {
          const color = item.latest_analysis?.raw_dna_json?.color_mood
          const hexes = color?.palette_hex?.length ? color.palette_hex : color?.color_roles?.map(row => row.hex)
          if (item.usage_scope === 'library_shared' && !item.needs_reanalysis && hexes?.length)
            options.push({ value: item.id, title: item.title || `Bảng màu #${item.id}`, hexes })
        }
      }
      palettes.value = options
    } catch {
      palettes.value = []
      paletteError.value = 'Không tải được bảng màu. Bạn vẫn có thể để hệ thống tự thử.'
    } finally {
      loadingPalettes.value = false
    }
  }

  const pack = ref(null)
  const recentPacks = ref([])
  const tasteProfile = ref(null)
  const checkedVariantIds = ref([])

  const planning = shallowRef(false)
  const submitting = shallowRef(false)
  const selecting = shallowRef(false)
  const loadingPack = shallowRef(false)
  const loadingRecent = shallowRef(false)
  const loadingTasteProfile = shallowRef(false)

  // Bộ đếm tuần tự chống phản hồi trễ từ pack cũ hoặc khách cũ đè trạng thái hiện tại
  let packVersion = 0
  let packLoadSeq = 0
  let silentPollSeq = 0
  let tasteRequestSeq = 0

  /**
   * CHỨC NĂNG: Trả về danh sách ID mẫu chưa có ảnh (`planned`, `failed`) để tick sẵn khi mở bộ.
   * INPUT : packData (Object|null).
   * OUTPUT: Array<number>.
   */
  function getDefaultCheckedIds(packData) {
    if (!packData || packData.status === 'selected' || !Array.isArray(packData.variants))
      return []

    return packData.variants
      .filter(variant => variant.status === 'planned' || variant.status === 'failed')
      .map(variant => variant.id)
  }

  /**
   * CHỨC NĂNG: Giữ nguyên lựa chọn tick của người dùng khi tải ngầm, chỉ bỏ ID không còn tồn tại.
   * INPUT : packData (Object|null).
   * OUTPUT: Array<number>.
   */
  function preserveCheckedIds(packData) {
    if (!packData || packData.status === 'selected' || !Array.isArray(packData.variants))
      return []

    const validIds = new Set(packData.variants.map(variant => Number(variant.id)))

    return checkedVariantIds.value.filter(id => validIds.has(Number(id)))
  }

  /**
   * CHỨC NĂNG: Cập nhật hoặc thêm mới một bộ vào đầu danh sách bộ gần đây (tối đa 10 bộ).
   * INPUT : packData (Object|null).
   * OUTPUT: void.
   */
  function upsertRecentPack(packData) {
    if (!packData?.id)
      return

    const existingIndex = recentPacks.value.findIndex(item => Number(item.id) === Number(packData.id))
    const nextList = [...recentPacks.value]

    if (existingIndex >= 0)
      nextList.splice(existingIndex, 1, packData)
    else
      nextList.unshift(packData)

    recentPacks.value = nextList.slice(0, 10)
  }

  /**
   * CHỨC NĂNG: Bật hoặc tắt trạng thái chọn của một mẫu trong bộ hiện tại.
   * INPUT : variantId (number).
   * OUTPUT: void.
   */
  function toggleVariantCheck(variantId) {
    const targetId = Number(variantId)
    const exists = checkedVariantIds.value.some(id => Number(id) === targetId)

    checkedVariantIds.value = exists
      ? checkedVariantIds.value.filter(id => Number(id) !== targetId)
      : [...checkedVariantIds.value, variantId]
  }

  /**
   * CHỨC NĂNG: Lập công thức bộ phương án mới từ yêu cầu khách hàng.
   * INPUT : payload (Object).
   * OUTPUT: Promise<Object|null> — pack vừa lập.
   * SIDE EFFECT: Gọi API POST /explorations/plan, cập nhật pack, checkedVariantIds, recentPacks.
   */
  async function planPack(payload) {
    const seq = ++packVersion

    planning.value = true
    try {
      const data = await visualExplorationApi.plan(payload)
      if (seq !== packVersion)
        return null

      const nextPack = data?.pack ?? null

      pack.value = nextPack
      checkedVariantIds.value = getDefaultCheckedIds(nextPack)
      upsertRecentPack(nextPack)

      return nextPack
    }
    finally {
      planning.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải chi tiết một bộ phương án theo ID (hỗ trợ tải ngầm cho polling).
   * INPUT : id (number|string), opts ({ silent?: boolean }).
   * OUTPUT: Promise<Object|null> — pack đã tải hoặc null nếu bị vượt bởi yêu cầu mới hơn.
   * SIDE EFFECT: Cập nhật pack, recentPacks; giữ nguyên tick khi `silent=true`.
   */
  async function loadPack(id, { silent = false } = {}) {
    if (!id)
      return null

    const targetId = Number(id)

    if (silent) {
      const baseVersion = packVersion
      const mySilentSeq = ++silentPollSeq
      const data = await visualExplorationApi.show(targetId)

      if (baseVersion !== packVersion || mySilentSeq !== silentPollSeq)
        return null
      if (Number(pack.value?.id) !== targetId)
        return null

      const nextPack = data?.pack ?? null

      pack.value = nextPack
      checkedVariantIds.value = preserveCheckedIds(nextPack)
      upsertRecentPack(nextPack)

      return nextPack
    }

    const seq = ++packVersion
    const loadSeq = ++packLoadSeq

    loadingPack.value = true
    try {
      const data = await visualExplorationApi.show(targetId)
      if (seq !== packVersion)
        return null

      const nextPack = data?.pack ?? null

      pack.value = nextPack
      checkedVariantIds.value = getDefaultCheckedIds(nextPack)
      upsertRecentPack(nextPack)

      return nextPack
    }
    finally {
      if (loadSeq === packLoadSeq)
        loadingPack.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải danh sách các bộ phương án gần đây.
   * INPUT : params (Object, mặc định `{ per_page: 10 }`).
   * OUTPUT: Promise<Array>.
   */
  async function loadRecent(params = { per_page: 10 }) {
    loadingRecent.value = true
    try {
      const data = await visualExplorationApi.list({ per_page: 10, ...params })
      const items = Array.isArray(data?.items) ? data.items : []

      recentPacks.value = items

      return items
    }
    finally {
      loadingRecent.value = false
    }
  }

  /**
   * CHỨC NĂNG: Gửi yêu cầu tạo ảnh cho các mẫu đã chọn (hoặc danh sách ID truyền vào).
   * INPUT : ids (Array<number>, mặc định lấy từ checkedVariantIds).
   * OUTPUT: Promise<Object|null> — kết quả trả về từ API generate.
   * SIDE EFFECT: Gọi API POST /explorations/{id}/generate, cập nhật pack và bỏ tick các mẫu vừa gửi.
   */
  async function generate(ids = null) {
    const currentPackId = pack.value?.id
    const targetIds = Array.isArray(ids) ? ids : checkedVariantIds.value

    if (!currentPackId || !targetIds.length)
      return null

    const seq = ++packVersion

    submitting.value = true
    try {
      const data = await visualExplorationApi.generate(currentPackId, {
        variant_ids: targetIds,
      })

      if (seq !== packVersion)
        return null

      const nextPack = data?.pack ?? null
      const submittedSet = new Set(targetIds.map(Number))

      pack.value = nextPack
      checkedVariantIds.value = preserveCheckedIds(nextPack).filter(
        id => !submittedSet.has(Number(id)),
      )
      upsertRecentPack(nextPack)

      return data
    }
    finally {
      submitting.value = false
    }
  }

  /**
   * CHỨC NĂNG: Chốt một phương án trong bộ hiện tại kèm góp ý và phần mượn.
   * INPUT : payload ({ variant_id, feedback?, hybrid_sections? }).
   * OUTPUT: Promise<Object|null> — pack sau khi chốt.
   * SIDE EFFECT: Gọi API POST /explorations/{id}/select, cập nhật pack và xóa chọn tick.
   */
  async function selectVariant(payload) {
    const currentPackId = pack.value?.id
    if (!currentPackId)
      return null

    const seq = ++packVersion

    selecting.value = true
    try {
      const data = await visualExplorationApi.select(currentPackId, payload)
      if (seq !== packVersion)
        return null

      const nextPack = data?.pack ?? null

      pack.value = nextPack
      checkedVariantIds.value = []
      upsertRecentPack(nextPack)

      return nextPack
    }
    finally {
      selecting.value = false
    }
  }

  /**
   * CHỨC NĂNG: Tải hồ sơ gu đã nhớ của khách hàng; bỏ qua phản hồi trễ từ khách cũ.
   * INPUT : customerId (number|string|null).
   * OUTPUT: Promise<Object|null> — hồ sơ gu hoặc null.
   */
  async function loadTasteProfile(customerId) {
    const seq = ++tasteRequestSeq

    if (!customerId) {
      tasteProfile.value = null
      loadingTasteProfile.value = false

      return null
    }

    loadingTasteProfile.value = true
    try {
      const data = await visualExplorationApi.tasteProfile(customerId)
      if (seq !== tasteRequestSeq)
        return null

      const profile = data?.profile ?? null

      tasteProfile.value = profile

      return profile
    }
    catch (err) {
      if (seq !== tasteRequestSeq)
        return null

      tasteProfile.value = null
      throw err
    }
    finally {
      if (seq === tasteRequestSeq)
        loadingTasteProfile.value = false
    }
  }

  return {
    palettes,
    loadingPalettes,
    paletteError,
    loadPalettes,
    pack,
    recentPacks,
    tasteProfile,
    checkedVariantIds,
    planning,
    submitting,
    selecting,
    loadingPack,
    loadingRecent,
    loadingTasteProfile,
    toggleVariantCheck,
    planPack,
    loadPack,
    loadRecent,
    generate,
    selectVariant,
    loadTasteProfile,
  }
})
