/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable xử lý tải lên tệp Media (chọn file & kéo-thả
 * trực tiếp vào cột giữa) và đồng bộ kết quả sau khi lưu ảnh AI.
 * =====================================================================
 *
 * CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
 * - hasDragFiles(event)   : kiểm tra sự kiện kéo-thả có mang tệp thật hay không.
 * - uploadFiles(fileList) : validate kích thước (<= 50MB), upload 1/nhiều tệp,
 *                           đồng bộ qua `store.syncViewAfterUpload` và làm mới stats/folders.
 * - onUploadClick()       : kích hoạt hộp thoại chọn tệp ẩn (`fileInput`).
 * - onFilesChosen(event)  : đọc danh sách tệp từ input và gọi `uploadFiles`.
 * - onGridDragEnter/Over/Leave/Drop : quản lý trạng thái overlay kéo-thả vùng lưới.
 * - onAiImageSaved(asset) : đưa ảnh AI vừa lưu từ dialog vào đầu cột giữa.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE (tổng thể):
 * - INPUT : options `{ onScrollTop?: () => Promise<void>|void }`.
 * - OUTPUT: `{ fileInput, isDraggingOver, onUploadClick, onFilesChosen,
 *             uploadFiles, onGridDragEnter, onGridDragOver, onGridDragLeave,
 *             onGridDrop, onAiImageSaved }`.
 * =====================================================================
 */
import { ref } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useMediaAssetStore } from '../stores/mediaAsset'

const MAX_UPLOAD_BYTES = 50 * 1024 * 1024

export function useMediaLibraryUpload({ onScrollTop } = {}) {
  const store = useMediaAssetStore()
  const snackbar = useSnackbar()

  const fileInput = ref(null)
  const isDraggingOver = ref(false)
  let dragCounter = 0

  /**
   * CHỨC NĂNG: Hiển thị thông báo snackbar ngắn gọn.
   * INPUT: text (string), color (string). OUTPUT: void.
   */
  function showNotice(text, color = 'success') {
    snackbar.show(text, { color })
  }

  /**
   * CHỨC NĂNG: Kiểm tra sự kiện kéo-thả có mang file thật từ máy người dùng không.
   * INPUT: event (DragEvent). OUTPUT: boolean.
   */
  function hasDragFiles(event) {
    return Array.from(event?.dataTransfer?.types || []).includes('Files')
  }

  /**
   * =====================================================================
   * CHỨC NĂNG: Validate và upload 1 hoặc nhiều tệp, đưa lên đầu cột giữa
   * và tự mở cột chi tiết phải.
   * =====================================================================
   * INPUT: fileList (FileList|Array<File>).
   * OUTPUT: Promise<void>.
   * SIDE EFFECT: cập nhật `store.uploading`, `store.uploadingFiles`, gọi API upload,
   *              đồng bộ filter/items và làm mới folders/stats.
   * =====================================================================
   */
  async function uploadFiles(fileList) {
    const files = Array.from(fileList || [])
    if (!files.length || store.uploading)
      return

    const invalid = files.find(f => f.size <= 0 || f.size > MAX_UPLOAD_BYTES)
    if (invalid) {
      showNotice(
        invalid.size <= 0
          ? `Tệp "${invalid.name}" rỗng (0 byte), không thể tải lên.`
          : `Tệp "${invalid.name}" vượt quá giới hạn 50 MB.`,
        'error',
      )

      return
    }

    const targetFolder = store.filters.folder || 'root'

    store.uploading = true
    store.uploadingFiles = files.map((f, idx) => ({
      key: `uploading-${Date.now()}-${idx}`,
      name: f.name,
      size: f.size,
    }))

    try {
      let uploaded = []
      if (files.length === 1) {
        const asset = await store.upload(files[0], { folder: targetFolder }, { prepend: false })
        if (asset)
          uploaded = [asset]
      } else {
        uploaded = await store.uploadMany(files, { folder: targetFolder }, { prepend: false }) || []
      }

      await store.syncViewAfterUpload(uploaded)
      await onScrollTop?.()
      store.uploading = false
      await Promise.all([store.loadFolders(), store.loadStats()])

      if (uploaded.length === 1)
        showNotice(`Đã tải lên "${uploaded[0].title}" và đưa vào cột giữa.`)
      else if (uploaded.length > 1)
        showNotice(`Đã tải lên ${uploaded.length} tệp tin vào cột giữa.`)
    } catch (err) {
      const message = err?.status === 413
        ? 'Tệp vượt quá giới hạn dung lượng upload của máy chủ.'
        : firstErrorMessage(err)

      showNotice(message, 'error')
    } finally {
      store.uploading = false
      store.uploadingFiles = []
    }
  }

  /**
   * CHỨC NĂNG: Đưa ảnh AI vừa lưu từ dialog vào đầu cột giữa, cập nhật cây thư mục và stats.
   * INPUT: asset (MediaAsset). OUTPUT: Promise<void>.
   */
  async function onAiImageSaved(asset) {
    if (!asset?.id)
      return

    await store.syncViewAfterUpload([asset])
    await onScrollTop?.()
    await Promise.all([store.loadFolders(), store.loadStats()])
    showNotice(`Đã lưu ảnh AI "${asset.title}" vào thư viện.`)
  }

  /**
   * CHỨC NĂNG: Mở cửa sổ chọn tệp cục bộ từ thẻ `<input type="file">`.
   * INPUT: không. OUTPUT: void.
   */
  function onUploadClick() {
    fileInput.value?.click()
  }

  /**
   * CHỨC NĂNG: Nhận danh sách tệp từ input file, reset value để cho phép chọn lại cùng tệp.
   * INPUT: event (Event). OUTPUT: Promise<void>.
   */
  async function onFilesChosen(event) {
    const files = Array.from(event.target.files || [])

    event.target.value = ''
    await uploadFiles(files)
  }

  /**
   * CHỨC NĂNG: Bật overlay kéo-thả khi người dùng kéo tệp vào vùng lưới giữa.
   * INPUT: event (DragEvent). OUTPUT: void.
   */
  function onGridDragEnter(event) {
    if (!hasDragFiles(event))
      return

    dragCounter++
    isDraggingOver.value = true
  }

  /**
   * CHỨC NĂNG: Duy trì trạng thái overlay khi đang rê tệp trên vùng lưới giữa.
   * INPUT: event (DragEvent). OUTPUT: void.
   */
  function onGridDragOver(event) {
    if (hasDragFiles(event))
      isDraggingOver.value = true
  }

  /**
   * CHỨC NĂNG: Giảm bộ đếm drag và tắt overlay khi tệp rời khỏi vùng lưới giữa.
   * INPUT: không. OUTPUT: void.
   */
  function onGridDragLeave() {
    dragCounter = Math.max(0, dragCounter - 1)
    if (dragCounter === 0)
      isDraggingOver.value = false
  }

  /**
   * CHỨC NĂNG: Nhận danh sách tệp thả vào vùng lưới giữa và bắt đầu upload.
   * INPUT: event (DragEvent). OUTPUT: Promise<void>.
   */
  async function onGridDrop(event) {
    dragCounter = 0
    isDraggingOver.value = false
    if (!hasDragFiles(event))
      return

    await uploadFiles(event.dataTransfer?.files)
  }

  return {
    fileInput,
    isDraggingOver,
    onUploadClick,
    onFilesChosen,
    uploadFiles,
    onGridDragEnter,
    onGridDragOver,
    onGridDragLeave,
    onGridDrop,
    onAiImageSaved,
  }
}
