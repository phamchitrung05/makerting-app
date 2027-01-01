/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable điều phối UI cho màn hình Cài đặt AI & Mô hình
 * (`AiModelsTab.vue` và các tab/dialog con).
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Toàn bộ dữ liệu domain AI (`providers`, `models`, `capabilities`, `aiSettings`)
 *   đọc/ghi qua `useAiConfigStore` (`Modules/CoreAi`), KHÔNG nhân bản dữ liệu.
 * - Composable chỉ quản lý trạng thái UI cục bộ của màn hình: tab đang chọn,
 *   form Cài đặt mặc định, đóng/mở 3 dialog, thông báo snackbar và các thao tác
 *   ping/sync kết hợp phản hồi người dùng.
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - initAiModelsTab()      : nạp providers+models, form meta và aiSettings.
 * - applyAiSettings()      : đổ `ai.aiSettings.values` vào form `defaults`, gồm tầng Fast.
 * - saveDefaults()         : lưu `PUT /settings/ai`, dọn id mồ côi & bắt 409 conflict.
 * - testPing() / syncProviderModels() / testModelPing() / syncAllProviders().
 * - openCreateProviderDialog / openEditProviderDialog / openCapabilitiesDialog / openModelDialog.
 * - addDemoModel(payload)  : thêm model vào danh mục demo cục bộ Tab 3.
 * - goToTab(tab) / notify(text, color).
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: state reactive, computed options và action handlers cho `AiModelsTab`.
 * =====================================================================
 */
import { computed, reactive, ref, watch } from 'vue'
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'
import { firstErrorMessage, isConflictError } from '@/utils/api'
import { createDefaultModelCatalog } from '../data/aiModelsStaticData'

/** INPUT: Store AI. OUTPUT: State UI, options Văn bản/Fast và các thao tác cấu hình. */
export function useAiModelsTab() {
  const ai = useAiConfigStore()

  const activeTab = ref('overview')
  const syncingAll = ref(false)
  const defaultsSaving = ref(false)
  const defaultsConflict = ref(false)
  const snack = ref({ show: false, text: '', color: 'success' })

  const providerDialogOpen = ref(false)
  const providerEditing = ref(null)

  const capDialogOpen = ref(false)
  const capEditing = ref(null)

  const modelDialogOpen = ref(false)
  const aiModelCatalog = ref(createDefaultModelCatalog())

  const defaults = reactive({
    textModel: null,
    fastModel: null,
    imageModel: null,
    videoModel: null,
    language: 'vi',
  })

  const textModelOptions = computed(() =>
    ai.buildOptionsByCaps(['text_generation', 'structured_output'], defaults.textModel),
  )

  const imageModelOptions = computed(() =>
    ai.buildOptionsByCaps(['image_generation'], defaults.imageModel),
  )

  const fastModelOptions = computed(() =>
    ai.buildOptionsByCaps(['text_generation', 'structured_output'], defaults.fastModel),
  )

  const videoModelOptions = computed(() =>
    ai.buildVideoOptions(defaults.videoModel),
  )

  const staleDefaultLabels = computed(() => ai.getStaleDefaultLabels(defaults))

  /**
   * CHỨC NĂNG: Hiển thị snackbar thông báo kết quả thao tác trong tab AI & Mô hình.
   * INPUT: text (string), color (string). OUTPUT: void.
   */
  function notify(text, color = 'success') {
    snack.value = { show: true, text, color }
  }

  /**
   * CHỨC NĂNG: Chuyển sang tab ngang nội bộ tương ứng.
   * INPUT: tab (string). OUTPUT: void.
   */
  function goToTab(tab) {
    if (tab)
      activeTab.value = tab
  }

  /**
   * CHỨC NĂNG: Đổ cài đặt AI vào form, giữ Fast trống khi dùng Văn bản mặc định.
   * INPUT: không. OUTPUT: void.
   */
  function applyAiSettings() {
    const v = ai.aiSettings.values || {}

    defaults.textModel = v.default_text_model_id != null && v.default_text_model_id !== '' ? Number(v.default_text_model_id) : null
    defaults.fastModel = v.default_fast_model_id != null && v.default_fast_model_id !== '' ? Number(v.default_fast_model_id) : null
    defaults.imageModel = v.default_image_model_id != null && v.default_image_model_id !== '' ? Number(v.default_image_model_id) : null
    defaults.videoModel = v.default_video_model_id != null && v.default_video_model_id !== '' ? Number(v.default_video_model_id) : null
    defaults.language = v.default_language || 'vi'
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Lưu card Cài đặt mặc định, gồm Fast, qua `PUT /settings/ai` (khóa version).
   * =====================================================================
   * INPUT: không (đọc từ `defaults`).
   * OUTPUT: Promise<boolean> (true nếu lưu thành công).
   * SIDE EFFECT: dọn ID model mồ côi nếu đã nạp xong models, bắt 409 conflict để reload.
   * =====================================================================
   */
  async function saveDefaults() {
    defaultsSaving.value = true
    defaultsConflict.value = false
    try {
      const clean = id => {
        if (id == null || id === '')
          return null

        if (ai.modelsReady && ai.findModelOption(Number(id)) === null)
          return null

        return Number(id)
      }

      await ai.saveAiSettings({
        'default_text_model_id': clean(defaults.textModel),
        'default_fast_model_id': clean(defaults.fastModel),
        'default_image_model_id': clean(defaults.imageModel),
        'default_video_model_id': clean(defaults.videoModel),
        'default_language': defaults.language || 'vi',
      })
      notify('Đã lưu cài đặt mặc định thành công')

      return true
    } catch (e) {
      const status = e?.status ?? e?.data?.status ?? e?.response?.status

      if (status === 409 || isConflictError(e)) {
        defaultsConflict.value = true
        await ai.fetchAiSettings({ force: true })
        applyAiSettings()
        notify('Cấu hình vừa bị người khác sửa — đã tải bản mới nhất.', 'warning')
      } else {
        notify(firstErrorMessage(e) || e?.data?.message || e?.message || 'Lưu thất bại', 'error')
      }

      return false
    } finally {
      defaultsSaving.value = false
    }
  }

  /**
   * CHỨC NĂNG: Gọi test ping 1 nhà cung cấp AI qua `useAiConfigStore`.
   * INPUT: prov (Object). OUTPUT: Promise<void>.
   */
  async function testPing(prov) {
    if (!prov?.id)
      return

    try {
      await ai.testProvider(prov.id)
    } catch {
      // Lỗi đã được lưu vào test_status trong store để UI tự cập nhật.
    }
  }

  /**
   * CHỨC NĂNG: Đồng bộ danh sách model của 1 nhà cung cấp và hiển thị snackbar tóm tắt.
   * INPUT: prov (Object). OUTPUT: Promise<void>.
   */
  async function syncProviderModels(prov) {
    if (!prov?.id)
      return

    try {
      const data = await ai.syncProvider(prov.id)
      const created = data?.created ?? 0
      const deleted = data?.deleted ?? 0
      const synced = data?.synced ?? 0

      notify(`Đồng bộ xong: ${synced} model${created ? `, ${created} mới` : ''}${deleted ? `, dọn ${deleted} cũ` : ''}`)
    } catch (e) {
      notify(e?.data?.message ?? e?.message ?? 'Đồng bộ thất bại', 'error')
    }
  }

  /**
   * CHỨC NĂNG: Gọi test ping riêng cho 1 model thuộc provider đang chọn.
   * INPUT: model (Object). OUTPUT: Promise<void>.
   */
  async function testModelPing(model) {
    if (!model?.id || !ai.selectedProvider?.id)
      return

    await ai.testModel(ai.selectedProvider.id, model.id)
  }

  /**
   * CHỨC NĂNG: Kiểm tra kết nối tuần tự cho toàn bộ nhà cung cấp.
   * INPUT: không. OUTPUT: Promise<void>.
   */
  async function syncAllProviders() {
    syncingAll.value = true
    try {
      await ai.testAllProviders()
    } finally {
      syncingAll.value = false
    }
  }

  /**
   * CHỨC NĂNG: Mở dialog thêm nhà cung cấp AI mới.
   * INPUT: không. OUTPUT: void.
   */
  function openCreateProviderDialog() {
    providerEditing.value = null
    providerDialogOpen.value = true
  }

  /**
   * CHỨC NĂNG: Mở dialog chỉnh sửa cấu hình cho nhà cung cấp AI có sẵn.
   * INPUT: prov (Object). OUTPUT: void.
   */
  function openEditProviderDialog(prov) {
    providerEditing.value = prov?._raw ?? prov
    providerDialogOpen.value = true
  }

  /**
   * CHỨC NĂNG: Mở dialog chỉnh capabilities cho 1 mô hình AI.
   * INPUT: model (Object). OUTPUT: void.
   */
  function openCapabilitiesDialog(model) {
    capEditing.value = model
    capDialogOpen.value = true
  }

  /**
   * CHỨC NĂNG: Mở dialog thêm mô hình AI vào danh mục demo.
   * INPUT: không. OUTPUT: void.
   */
  function openModelDialog() {
    modelDialogOpen.value = true
  }

  /**
   * CHỨC NĂNG: Thêm bản ghi model mới từ `AddAiModelDialog` vào danh mục demo cục bộ.
   * INPUT: payload (Object). OUTPUT: void.
   */
  function addDemoModel(payload) {
    aiModelCatalog.value.push({
      id: Math.max(0, ...aiModelCatalog.value.map(m => m.id)) + 1,
      ...payload,
    })
  }

  /**
   * CHỨC NĂNG: Nạp song song providers+models, metadata form và aiSettings khi tab mount.
   * INPUT: không. OUTPUT: Promise<void>.
   */
  async function initAiModelsTab() {
    await Promise.allSettled([
      ai.ensureLoaded({ withModels: true }),
      ai.fetchFormMeta(),
      ai.fetchAiSettings(),
    ])
    applyAiSettings()
  }

  watch(
    () => ai.aiSettings.values,
    () => {
      applyAiSettings()
    },
    { deep: true },
  )

  return {
    ai,
    activeTab,
    syncingAll,
    defaults,
    defaultsSaving,
    defaultsConflict,
    textModelOptions,
    fastModelOptions,
    imageModelOptions,
    videoModelOptions,
    staleDefaultLabels,
    snack,
    providerDialogOpen,
    providerEditing,
    capDialogOpen,
    capEditing,
    modelDialogOpen,
    aiModelCatalog,
    notify,
    goToTab,
    applyAiSettings,
    saveDefaults,
    testPing,
    syncProviderModels,
    testModelPing,
    syncAllProviders,
    openCreateProviderDialog,
    openEditProviderDialog,
    openCapabilitiesDialog,
    openModelDialog,
    addDemoModel,
    initAiModelsTab,
  }
}
