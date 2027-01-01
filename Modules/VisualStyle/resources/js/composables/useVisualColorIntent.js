/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý lượt đọc và bản sửa màu riêng cho từng form thiết kế.
 * CÁC HÀM/METHOD TRONG FILE:
 * - useVisualColorIntent(): tạo trạng thái hiển thị, theo dõi câu và vòng đời form.
 * - cancel(), reset(): hủy lượt đọc, vô hiệu lượt gửi cũ và dọn dữ liệu.
 * - read(), edit(): dùng chung lượt đọc, ưu tiên thay đổi của nhân viên.
 * - resolveForSubmit(), preparePayload(): chờ kết quả và ghép màu nếu có.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Câu yêu cầu, hàm API → trạng thái và thao tác form.
 * =====================================================================
 */
import { computed, onScopeDispose, shallowRef, toValue, watch } from 'vue'
import { cleanVisualColorIntent, editVisualColorIntent } from '../utils/visualColorIntent'

/**
 * INPUT: Ref hoặc getter nội dung, hàm đọc màu nhận tín hiệu hủy.
 * OUTPUT: Trạng thái thẻ và thao tác đọc, sửa, gửi, đặt lại.
 * SIDE EFFECT: Hủy ngay khi đổi câu hoặc rời màn hình.
 */
export function useVisualColorIntent(brief, readColorIntent) {
  const text = computed(() => (toValue(brief) ?? '').trim())
  const last = shallowRef(null)
  const pending = shallowRef(null)
  const current = computed(() => last.value?.manual || last.value?.text === text.value ? last.value : null)
  let revision = 0

  const state = computed(() => ({
    intent: current.value?.intent ?? null,
    manual: Boolean(current.value?.manual),
    changed: Boolean(current.value?.manual && current.value.text !== text.value),
    notice: current.value?.notice || '',
    loading: Boolean(pending.value),
    canRead: Boolean(text.value && !pending.value && (last.value?.text !== text.value || last.value?.notice)),
  }))

  /** INPUT: Không. OUTPUT: Vô hiệu cả lần gửi đang chờ dù API không hỗ trợ hủy. */
  function cancel() {
    revision++
    pending.value?.controller.abort()
    pending.value = null
  }

  /** INPUT: Không. OUTPUT: Form mới không kế thừa màu, kể cả khi nạp lại cùng câu. */
  function reset() {
    cancel()
    last.value = null
  }

  watch(text, cancel, { flush: 'sync' })
  onScopeDispose(reset)

  /**
   * CHỨC NĂNG: Gộp blur và gửi, chỉ bấm đọc lại mới thay bản sửa hoặc thử lại câu vừa lỗi.
   * INPUT: Cờ đọc lại chủ động. OUTPUT: Promise hoàn tất sau tối đa 15 giây.
   * SIDE EFFECT: Gọi API, lưu thông báo. EXCEPTION: Lỗi đọc không ngăn gửi.
   */
  function read(explicit = false) {
    if (pending.value)
      return pending.value.promise
    if (!state.value.canRead || (!explicit && (state.value.manual || last.value?.text === text.value)))
      return

    const sentence = text.value
    const controller = new AbortController()
    const { signal } = controller
    const timer = setTimeout(() => controller.abort(), 15000)
    const aborted = new Promise(resolve => signal.addEventListener('abort', () => resolve(null), { once: true }))

    last.value = null

    const request = Promise.resolve().then(() => signal.aborted ? null : readColorIntent(sentence, { signal }))

    const promise = Promise.race([request, aborted])
      .catch(() => null)
      .then(data => {
        if (pending.value?.controller !== controller)
          return

        const raw = data?.color_intent
        if (!Array.isArray(raw?.roles) || !Array.isArray(raw?.avoid) || !Array.isArray(raw?.questions)) {
          last.value = {
            text: sentence,
            notice: 'Chưa đọc được màu. Khi gửi, hệ thống sẽ dò theo từ khóa nếu bạn chưa chọn màu thủ công.',
          }

          return
        }
        last.value = {
          text: sentence,
          intent: cleanVisualColorIntent(raw),
          notice: data.notice || (data.fallback ? 'Hệ thống tạm dò theo từ khóa. Hãy kiểm tra lại màu.' : ''),
        }
      })
      .finally(() => {
        clearTimeout(timer)
        if (pending.value?.controller === controller)
          pending.value = null
      })

    pending.value = { controller, promise }

    return promise
  }

  /** INPUT: Thay đổi một mục. OUTPUT: Bản sửa gắn với câu gốc, kể cả khi xóa màu cuối. */
  function edit(change) {
    const previous = current.value

    cancel()
    last.value = {
      text: previous?.text ?? text.value,
      intent: editVisualColorIntent(previous?.intent, change),
      manual: true,
    }
  }

  /** INPUT: Không. OUTPUT: Ba danh sách đã xác nhận, hoặc null nếu không có kết quả tin cậy. */
  async function resolveForSubmit() {
    const start = revision

    await read()

    return start === revision && current.value?.intent ? cleanVisualColorIntent(current.value.intent) : null
  }

  /**
   * INPUT: Dữ liệu form tại lúc bấm gửi. OUTPUT: Dữ liệu kèm màu, nguyên bản khi lỗi đọc,
   * hoặc null để bỏ lần gửi đã lỗi thời do đổi câu, đổi ca hoặc rời form.
   */
  async function preparePayload(payload) {
    const start = revision
    const intent = await resolveForSubmit()
    if (revision !== start)
      return null

    return intent ? { ...payload, overrides: { ...payload.overrides, 'color_intent': intent } } : payload
  }

  return { state, read, edit, reset, resolveForSubmit, preparePayload }
}
