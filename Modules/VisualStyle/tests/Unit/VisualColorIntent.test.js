/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra ý màu của hai form bằng Vue và API giả, không cần trình duyệt.
 * CÁC HÀM/METHOD TRONG FILE: setup() tạo phạm vi riêng, các ca kiểm tra đọc, sửa và gửi.
 * CÁCH CHẠY (dự án chưa có bộ chạy test JS, dùng esbuild sẵn có của Vite):
 *   npx esbuild Modules/VisualStyle/tests/Unit/VisualColorIntent.test.js --bundle --platform=node --format=esm
 *     --outfile=node_modules/.cache/visual-color.test.mjs
 *   node node_modules/.cache/visual-color.test.mjs
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Câu giả, phản hồi và đồng hồ giả → kiểm tra trạng thái và dữ liệu gửi.
 * =====================================================================
 */
/* eslint-disable camelcase */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { effectScope, shallowRef } from 'vue'
import { useVisualColorIntent } from '../../resources/js/composables/useVisualColorIntent'
import { cleanVisualColorIntent, editVisualColorIntent } from '../../resources/js/utils/visualColorIntent'

const white = { role: 'background', hex: '#FFFFFF', name: 'trắng' }
const red = { role: 'text', hex: '#FF0000', name: 'đỏ' }
const empty = { roles: [], avoid: [], questions: [] }
const result = { color_intent: { ...empty, roles: [white], source: 'ai' } }

/** INPUT: Ngữ cảnh test và hàm đọc giả. OUTPUT: Form tự dọn phạm vi sau mỗi ca. */
function setup(t, reader) {
  const scope = effectScope()
  const text = shallowRef('Nền trắng')
  const api = t.mock.fn(reader)
  const form = scope.run(() => useVisualColorIntent(text, api))

  t.after(() => scope.stop())

  return { form, text, api, scope }
}

test('Không đọc câu rỗng, gộp blur với gửi, bỏ nguồn và không đọc lại câu cũ', async t => {
  const response = Promise.withResolvers()
  const { form, text, api } = setup(t, () => response.promise)

  text.value = '  '
  assert.equal(await form.resolveForSubmit(), null)
  text.value = ' Nền trắng '

  const reading = form.read()
  const submitting = form.preparePayload({ overrides: { keep: true } })

  assert.equal(form.state.value.loading, true)
  response.resolve(result)
  await reading
  assert.deepEqual(await submitting, { overrides: { keep: true, color_intent: { ...empty, roles: [white] } } })
  await form.read(true)
  assert.equal(api.mock.callCount(), 1)
  assert.equal(api.mock.calls[0].arguments[0], 'Nền trắng')
})

test('Gửi ngay sẽ đọc trước, kể cả kết quả theo từ khóa không có màu', async t => {
  const { form } = setup(t, async () => ({ color_intent: empty, fallback: true, notice: 'Kiểm tra màu' }))

  assert.deepEqual(await form.preparePayload({}), { overrides: { color_intent: empty } })
  assert.equal(form.state.value.notice, 'Kiểm tra màu')
})

test('Lỗi mạng, 429, 5xx hoặc thiếu dữ liệu không tạo ghi đè rỗng và vẫn sửa tay được', async t => {
  for (const error of [new Error(), { status: 429 }, { status: 503 }, null]) {
    const { form } = setup(t, async () => {
      if (error)
        throw error

      return {}
    })

    await form.read()
    assert.deepEqual(await form.preparePayload({}), {})
    assert.match(form.state.value.notice, /từ khóa/)
    form.edit({ group: 'roles', index: -1, color: red })
    assert.deepEqual(await form.resolveForSubmit(), { ...empty, roles: [red] })
  }
})

test('Câu vừa lỗi chỉ thử lại khi bấm đọc lại, không tự gọi khi rời ô hoặc gửi', async t => {
  let failing = true

  const { form, api } = setup(t, async () => {
    if (failing)
      throw new Error()

    return result
  })

  await form.read()
  await form.read()
  await form.preparePayload({})
  assert.equal(api.mock.callCount(), 1)
  assert.equal(form.state.value.canRead, true)
  failing = false
  await form.read(true)
  assert.deepEqual(form.state.value.intent.roles, [white])
  assert.equal(form.state.value.canRead, false)
})

test('Hết 15 giây vẫn gửi dù API bỏ qua tín hiệu hủy', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] })

  const { form, api } = setup(t, () => new Promise(() => {}))
  const submission = form.preparePayload({})

  await Promise.resolve()
  t.mock.timers.tick(14999)
  assert.equal(form.state.value.loading, true)
  t.mock.timers.tick(1)
  assert.deepEqual(await submission, {})
  assert.equal(api.mock.calls[0].arguments[1].signal.aborted, true)
  assert.ok(form.state.value.notice)
})

test('Giữ sửa tay và câu hỏi đã xóa cho đến khi chủ động đọc câu mới', async t => {
  const { form, text, api } = setup(t, async () => ({ color_intent: { ...empty, questions: ['Xanh nào?'] } }))

  await form.read()
  form.edit({ group: 'roles', index: -1, color: red })
  form.edit({ group: 'questions', index: 0 })
  text.value = 'Chữ xanh'
  await form.read()
  assert.equal(form.state.value.changed, true)
  assert.deepEqual(await form.resolveForSubmit(), { ...empty, roles: [red] })
  assert.equal(api.mock.callCount(), 1)
  form.edit({ group: 'roles', index: 0 })
  assert.deepEqual(await form.resolveForSubmit(), empty)
  await form.read(true)
  assert.equal(form.state.value.manual, false)
  assert.equal(api.mock.callCount(), 2)
})

test('Không dùng phản hồi muộn, không gửi nhầm khi đổi câu, nạp ca hoặc rời form', async t => {
  const late = Promise.withResolvers()
  const { form, api, text, scope } = setup(t, value => value === 'Mới' ? result : late.promise)
  const old = form.preparePayload({})

  await Promise.resolve()
  text.value = 'Mới'
  await form.read()
  late.resolve({ color_intent: empty })
  assert.equal(await old, null)
  assert.deepEqual(form.state.value.intent.roles, [white])
  assert.equal(api.mock.calls[0].arguments[1].signal.aborted, true)
  for (const reset of [form.reset, () => scope.stop()]) {
    form.reset()

    const submit = form.preparePayload({})

    await Promise.resolve()
    reset()
    assert.equal(await submit, null)
    assert.equal(api.mock.calls.at(-1).arguments[1].signal.aborted, true)
    assert.equal(form.state.value.intent, null)
  }
})

test('Giới hạn dữ liệu, mã màu và vai trò theo API, giữ nhiều màu nhấn', () => {
  const accent = { ...red, role: 'accent' }
  const avoid = { ...white, role: null }

  const clean = cleanVisualColorIntent({
    roles: [null, { ...white, hex: '#123' }, { ...white, role: 'sai' }, red, { ...red, hex: '#aabbcc', name: 'a'.repeat(45), extra: true }, accent, accent],
    avoid: Array(9).fill(avoid),
    questions: [null, '  ', ...Array(6).fill('x'.repeat(201))],
    source: 'staff',
  })

  assert.deepEqual(clean.roles, [{ role: 'text', hex: '#AABBCC', name: 'a'.repeat(40) }, accent, accent])
  assert.deepEqual(clean.avoid, Array(8).fill(avoid))
  assert.deepEqual(clean.questions, Array(5).fill('x'.repeat(200)))
  assert.equal(cleanVisualColorIntent({ roles: Array(10).fill(accent) }).roles.length, 8)
})

test('Đổi chỗ vai trò, thêm và bỏ màu cần tránh mà không sửa dữ liệu gốc', () => {
  const original = { ...empty, roles: [white, red] }
  const swapped = editVisualColorIntent(original, { group: 'roles', index: 0, color: { ...white, role: 'text' } })
  const updated = editVisualColorIntent(swapped, { group: 'avoid', index: -1, color: red })

  assert.deepEqual(swapped.roles, [{ ...white, role: 'text' }, { ...red, role: 'background' }])
  assert.deepEqual(original.roles, [white, red])
  assert.deepEqual(updated.avoid, [red])
  assert.deepEqual(editVisualColorIntent(updated, { group: 'avoid', index: 0 }), swapped)
})
