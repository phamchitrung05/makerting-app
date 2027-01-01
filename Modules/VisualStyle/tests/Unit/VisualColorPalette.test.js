/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra chuyển kiểu, sửa tay và lưu bảng màu bằng API giả.
 * CÁC HÀM/METHOD TRONG FILE: suggestions() giả lập gợi ý, setup() tạo bản nháp riêng.
 * CÁCH CHẠY:
 *   npx esbuild Modules/VisualStyle/tests/Unit/VisualColorPalette.test.js --bundle --platform=node --format=esm | node --input-type=module
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Màu mẫu và phản hồi giả → kiểm tra lưới và dữ liệu gửi.
 * =====================================================================
 */
/* eslint-disable camelcase */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { reactive } from 'vue'
import { useVisualPaletteHarmony } from '../../resources/js/composables/useVisualPaletteHarmony'
import {
  copyVisualPaletteColors, ingredientPaletteColors, prioritizeVisualAccent, swapVisualPaletteRole,
  visualHarmonyPayload, visualPalettePayload,
} from '../../resources/js/utils/visualColorPalette'

const source = [
  { role: 'primary', hex: '#133458', ratio: 0.4 },
  { role: 'accent', hex: '#FFAABB', ratio: 0.1 },
  { role: 'secondary', hex: '#86C79A', ratio: 0.3 },
  { role: 'accent', hex: '#EDCA32', ratio: 0.2 },
]

const pair = [source[0].hex, source[2].hex]

/** INPUT: Cặp màu được gửi hoặc tự chọn. OUTPUT: Hai kiểu mẫu với màu khác bản đã lưu. */
function suggestions({ mains = pair } = {}) {
  const colors = [
    { role: 'primary', hex: mains[0] },
    { role: 'secondary', hex: mains[1] },
    { role: 'accent', hex: '#FF3333' },
    { role: 'accent', hex: '#FF8888' },
  ]

  return {
    mains,
    detected: 'square',
    options: [
      { key: 'analogous', colors },
      { key: 'square', colors: [...colors, { role: 'text', hex: '#FFFFFF' }] },
    ],
  }
}

/** INPUT: Ngữ cảnh test và API giả. OUTPUT: Bản nháp và thao tác trong một form riêng. */
function setup(t, reader = suggestions) {
  const draft = reactive({ colors: [] })
  const request = t.mock.fn(reader)
  const form = useVisualPaletteHarmony(draft, request)

  t.after(form.cancel)

  return { draft, request, ...form }
}

test('Đưa màu nhấn lên đầu, giữ vị trí vai trò khác và thứ tự tương đối của các màu còn lại', () => {
  const last = { role: 'accent', hex: '#CCAA00' }
  const colors = [...source, last]

  assert.deepEqual(prioritizeVisualAccent(colors, 4), [source[0], last, source[2], source[1], source[3]])
  assert.deepEqual(colors, [...source, last])
  for (const index of [0, 1, -1, 9])
    assert.equal(prioritizeVisualAccent(colors, index), colors)
})

test('Bản gốc độc lập, giữ tỷ lệ 0 và chỉ gửi các trường API cho phép', () => {
  const rows = [{ ...source[0], ratio: 0, extra: true }, source[1]]
  const original = copyVisualPaletteColors(rows)

  rows[0].role = 'text'
  assert.deepEqual(original, [{ ...source[0], ratio: 0 }, source[1]])
  assert.deepEqual(visualPalettePayload(rows, null, original), {
    harmony: null, colors: [{ ...original[0], role: 'text' }, source[1]],
  })
  assert.deepEqual(visualPalettePayload(source, 'square', original), {
    colors: source, harmony: 'square', source_colors: original,
  })
})

test('Chỉ gửi hai mã phân biệt thuộc bảng gốc, để máy tự chọn cho bảng một màu', () => {
  for (const invalid of [[], [pair[0]], [pair[0], pair[0]], [pair[0], '#EEEEEE'], [...pair, source[1].hex]])
    assert.deepEqual(visualHarmonyPayload(source, invalid), { colors: source })
  assert.deepEqual(visualHarmonyPayload(source, pair.map(hex => hex.toLowerCase())), { colors: source, mains: pair })
  assert.deepEqual(visualHarmonyPayload([source[0]], pair), { colors: [source[0]] })
})

test('Sửa gốc gọi lại API, chọn kiểu và chỉnh tay không làm mất màu gốc hoặc vai trò', async t => {
  const { draft, request, state, reset, edit, select } = setup(t)

  await reset(source)

  const edited = swapVisualPaletteRole(prioritizeVisualAccent(draft.colors, 3), 0, 'text')

  await edit(edited)
  assert.deepEqual(request.mock.calls[1].arguments[0], { colors: edited })
  assert.equal(state.detected, 'square')
  select('analogous')
  assert.deepEqual(draft.colors, suggestions().options[0].colors)
  select('square')
  assert.deepEqual(draft.colors, suggestions().options[1].colors)
  edit(draft.colors.slice(0, -1))
  edit(prioritizeVisualAccent(draft.colors, 3))
  assert.equal(state.key, 'square')
  assert.equal(draft.colors[2].hex, '#FF8888')
  assert.deepEqual(state.source, edited)
  select(null)
  assert.deepEqual(draft.colors, edited)
  assert.equal(request.mock.callCount(), 2)
})

test('Mở và thử lại giữ nguyên màu đã lưu, lấy cặp theo vai trò dù thứ tự khác', async t => {
  const { draft, request, reset, retry, state, changeMain, select } = setup(t)

  request.mock.mockImplementationOnce(() => { throw new Error('Lỗi mạng') })

  const saved = [source[2], source[3], source[0]]
  const analysis = { ingredient_dna: { fields: { harmony: 'square', color_roles: saved } }, palette_source_colors: source }

  await reset(ingredientPaletteColors({ latest_analysis: analysis }), analysis)
  assert.equal(state.failed, true)
  assert.equal(state.key, 'square')
  assert.deepEqual(state.mains, pair)
  assert.deepEqual(request.mock.calls[0].arguments[0], { colors: source, mains: pair })
  await retry()
  assert.equal(state.failed, false)
  select('square')
  assert.deepEqual(draft.colors, saved)
  await changeMain(0, pair[1])
  assert.deepEqual(request.mock.calls[2].arguments[0].mains, [...pair].reverse())
  assert.equal(state.key, 'square')
  assert.deepEqual(draft.colors, suggestions({ mains: [...pair].reverse() }).options[1].colors)
  select(null)
  assert.deepEqual(draft.colors, source)
})

test('Bảng cũ một màu vẫn phối được và lưu được màu gốc dù API lỗi', async t => {
  const { draft, reset, state, request, retry, select } = setup(t)
  const colors = ingredientPaletteColors({ python_metrics_json: { palette: [{ hex: pair[0] }] } })

  request.mock.mockImplementationOnce(() => ({}))
  await reset(colors, {})
  assert.equal(state.failed, true)
  assert.deepEqual(visualPalettePayload(draft.colors, state.key, state.source), { colors, harmony: null })
  await retry()
  select('square')
  assert.equal(state.key, 'square')
  select(null)
  assert.deepEqual(draft.colors, colors)
  assert.deepEqual(request.mock.calls[1].arguments[0], { colors })
})

test('Đổi cặp lỗi giữ lưới cũ, thử lại đúng cặp và bỏ cặp khi một mã bị xóa khỏi nguồn', async t => {
  const { draft, reset, state, request, retry, select, edit, changeMain } = setup(t)

  await reset(source)
  select('square')

  const before = copyVisualPaletteColors(draft.colors)
  const next = [source[1].hex, pair[1]]

  request.mock.mockImplementationOnce(() => Promise.reject(new Error('Lỗi mạng')))

  const changing = changeMain(0, next[0])

  assert.equal(state.changing, true)
  await changing
  assert.equal(state.failed, true)
  assert.equal(state.changing, false)
  assert.deepEqual(state.mains, pair)
  assert.deepEqual(draft.colors, before)
  await retry()
  assert.deepEqual(request.mock.calls[2].arguments[0].mains, next)
  assert.deepEqual(state.mains, next)
  assert.equal(draft.colors[0].hex, next[0])
  select(null)
  await edit(source.filter(color => color.hex !== next[0]))
  assert.ok(!Object.hasOwn(request.mock.calls[3].arguments[0], 'mains'))
})

test('Đổi màu chính liên tiếp, đóng hộp hoặc đổi nguồn đều hủy và bỏ qua phản hồi cũ', async t => {
  const late = Promise.withResolvers()
  const { request, reset, edit, state, select, draft, changeMain, cancel } = setup(t, () => late.promise)

  request.mock.mockImplementationOnce(suggestions)
  await reset(source)
  select('square')

  const first = changeMain(0, source[1].hex)
  const second = changeMain(1, source[3].hex)

  assert.equal(request.mock.calls[1].arguments[1].aborted, true)
  assert.deepEqual(request.mock.calls[2].arguments[0].mains, [source[1].hex, source[3].hex])
  select(null)

  const latest = edit(source.slice(0, 2))

  assert.equal(request.mock.calls[2].arguments[1].aborted, true)
  cancel()
  assert.equal(request.mock.calls[3].arguments[1].aborted, true)
  late.resolve(suggestions())
  await Promise.all([first, second, latest])
  assert.deepEqual(draft.colors, source.slice(0, 2))
  assert.deepEqual(state.options, [])
  assert.equal(state.loading, false)
  assert.equal(state.failed, false)
})
