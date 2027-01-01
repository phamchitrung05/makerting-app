/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra hành vi Canvas giai đoạn 3 không gọi HTTP/AI.
 * CÁC HÀM/METHOD TRONG FILE: aiWorkflowUiStub, loadAiWorkflowUiTest, flushAiWorkflowUi;
 * các ca test metadata, graph, store, editor, Runs, phiên bản và Sandbox qua sự kiện UI.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): fixture giả → assert; lỗi làm tiến trình thất bại.
 * Chạy: node --experimental-vm-modules Modules/AiWorkflow/resources/js/tests/aiWorkflowCanvasPhase3.test.mjs
 * =====================================================================
 */
/* eslint-disable camelcase */
import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { test } from 'node:test'
import vm from 'node:vm'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createPinia, setActivePinia } from 'pinia'
import * as vue from 'vue'
import { nextTick, reactive } from 'vue'
import { loadAiWorkflowTestModule, mountAiWorkflowTest, visitAiWorkflowTestTree } from './aiWorkflowTestHarness.mjs'

const meta = await loadAiWorkflowTestModule('utils/aiWorkflowMeta.js')
const schema = await loadAiWorkflowTestModule('utils/aiWorkflowSchemaFields.js')
const { useAiWorkflowStore } = await loadAiWorkflowTestModule('stores/aiWorkflow.js')
const { useAiWorkflowCanvasStore } = await loadAiWorkflowTestModule('stores/aiWorkflowCanvas.js')
const { default: ToolEditor } = await loadAiWorkflowTestModule('components/inspector/AiWorkflowToolFieldsEditor.vue')
const { default: DynamicFields } = await loadAiWorkflowTestModule('components/inspector/AiWorkflowDynamicSchemaFields.vue')
const { default: Palette } = await loadAiWorkflowTestModule('components/AiWorkflowNodePalette.vue')
const { default: Settings } = await loadAiWorkflowTestModule('components/inspector/AiWorkflowGlobalSettingsEditor.vue')
const plugin = { value: 'example.plugin', label: 'Khối mở rộng', group_key: 'ai', execution_mode: 'llm', default_handles: ['accepted', 'rejected'], default_data: { config: { enabled: true } } }

/** INPUT: tên UI. OUTPUT: vỏ hiển thị slot để test component thật không cần trình duyệt. */
function aiWorkflowUiStub(name) {
  return { setup: (_, { attrs, slots }) => () => vue.h(name, attrs, [slots.default?.(), slots.footer?.()]) }
}

/** INPUT: file, phụ thuộc giả. OUTPUT: module thật; chỉ thay router, thông báo và UI dùng chung. */
async function loadAiWorkflowUiTest(relativePath, mocks = {}) {
  const source = await readFile(new URL(`../${relativePath}`, import.meta.url), 'utf8')

  const code = relativePath.endsWith('.vue')
    ? compileScript(parse(source).descriptor, { id: relativePath, inlineTemplate: true }).content
    : source

  const module = new vm.SourceTextModule(code)

  await module.link(async specifier => {
    let exports = mocks[specifier]
    if (!exports && specifier === 'vue')
      exports = vue
    if (!exports && specifier === '@/components/dialogs/AppDialogLayout.vue')
      exports = { default: aiWorkflowUiStub('AppDialogLayout') }
    if (!exports && specifier === '@modules/Core/resources/js/components/CoreMetricRow.vue')
      exports = { default: aiWorkflowUiStub('CoreMetricRow') }
    if (!exports && specifier === '@/composables/useSiteDateFormat')
      exports = { useSiteDateFormat: () => ({ ensureSiteDateFormat() {}, formatDateTime: () => '—' }) }
    if (!exports && specifier === '@/composables/useSnackbar')
      exports = { useSnackbar: () => ({ success() {}, info() {}, warning() {}, error() {} }) }
    if (!exports && specifier === '@/utils/api')
      exports = { firstErrorMessage: error => error.message }
    if (!exports && specifier.startsWith('.'))
      exports = await loadAiWorkflowTestModule(`${path.posix.join(path.posix.dirname(relativePath), specifier)}.js`)
    assert.ok(exports, `Thiếu mock: ${specifier}`)

    return new vm.SyntheticModule(Object.keys(exports), function () {
      for (const [key, value] of Object.entries(exports))
        this.setExport(key, value)
    })
  })
  await module.evaluate()
  if (module.namespace.default) {
    module.namespace.default.components = Object.fromEntries([
      'VAlert',
      'AppCombobox',
      'VCard',
      'VCardText',
      'VCardActions',
      'VDialog',
      'VDataTableServer',
      'VNavigationDrawer',
      'VProgressCircular',
      'VTabs',
      'VTab',
      'VImg',
    ].map(name => [name, aiWorkflowUiStub(name)]))
  }

  return module.namespace
}

/** INPUT: không có. OUTPUT: hoàn tất promise API giả và cập nhật Vue trước khi assert. */
async function flushAiWorkflowUi() {
  await new Promise(resolve => setImmediate(resolve))
  await nextTick()
}

test('Router đọc props.branches, không tham chiếu activeNode và cập nhật nhánh qua patch', async () => {
  const source = await readFile(new URL('../components/inspector/AiWorkflowRouterEditor.vue', import.meta.url), 'utf8')
  const { default: RouterEditor } = await loadAiWorkflowTestModule('components/inspector/AiWorkflowRouterEditor.vue')
  const props = reactive({ data: { branches: [{ key: 'sale', label: 'Bán hàng', keywords: ['tem'] }] } })
  const mounted = mountAiWorkflowTest(RouterEditor, props, patch => { props.data = { ...props.data, ...patch } })

  assert.doesNotMatch(source, /\bactiveNode\b/)
  assert.equal(mounted.find(node => node.props?.label === 'Tên hiển thị nhánh').props.modelValue, 'Bán hàng')
  await mounted.fire(mounted.find(node => node.props?.label === 'Tên hiển thị nhánh'), 'onUpdate:modelValue', 'Tư vấn')
  assert.equal(props.data.branches[0].label, 'Tư vấn')
  props.data = { branches: null }
  await nextTick()
  assert.equal(mounted.find(node => node.props?.label === 'Tên hiển thị nhánh'), undefined)
  await mounted.fire(mounted.find(node => node.props?.['prepend-icon'] === 'tabler-plus'), 'onClick')
  assert.equal(props.data.branches.length, 1)
  mounted.unmount()
})

test('Agent chỉ hiện nhánh phản hồi và cổng chờ khi chờ khách ở chế độ trả lời', () => {
  const data = { response_routes: [{ key: 'confirmed', label: 'Đã xác nhận' }, { key: '' }, null] }
  const handles = patch => meta.getNodeOutputHandles({ type: 'agent_step', data: { ...data, ...patch } }).map(handle => handle.key)

  assert.deepEqual(handles({ wait_for_reply: false, collaboration_mode: 'reply_customer' }), ['next', 'escalate'])
  assert.deepEqual(handles({ wait_for_reply: true, collaboration_mode: 'background_return' }), ['next', 'escalate'])
  assert.deepEqual(handles({ wait_for_reply: true, collaboration_mode: 'reply_customer' }), ['next', 'confirmed', 'slot_changed', 'timeout', 'escalate'])
  assert.deepEqual(handles({}), ['next', 'escalate'])
})

test('ba mẫu bán hàng bật AI nhận diện tín hiệu mua dự phòng', async () => {
  const { AI_WORKFLOW_TEMPLATES } = await loadAiWorkflowTestModule('data/aiWorkflowStaticData.js')

  for (const key of ['sales_multi_product_hub', 'sticker_decal_quote', 'cup_print_draft_order']) {
    const template = AI_WORKFLOW_TEMPLATES.find(item => item.key === key)
    const triggers = template.graph_json.nodes.filter(node => node.type === 'trigger')

    assert.ok(triggers.length > 0)
    assert.ok(triggers.every(node => node.data.ai_entry_fallback === true), key)
  }
})

test('thống kê graph dùng catalog để đếm plugin AI, chờ và PHP, giữ API cũ', () => {
  const graph = { nodes: [{ type: plugin.value }, { type: 'plugin.pause' }, { type: 'plugin.php' }, { type: 'trigger' }], edges: [{ source: 'a', target: 'b' }] }
  const catalog = [plugin, { value: 'plugin.pause', execution_mode: 'pause' }, { value: 'plugin.php', execution_mode: 'php' }]

  assert.deepEqual(meta.summarizeWorkflowGraph(graph, catalog), { nodesCount: 4, edgesCount: 1, phpNodes: 2, aiNodes: 1, pauseNodes: 1 })
  assert.equal(meta.summarizeWorkflowGraph(graph).phpNodes, 4)
  assert.equal(meta.summarizeWorkflowGraph(null, catalog).nodesCount, 0)
})

test('output_key cho xóa và gõ tự do, chỉ chuẩn hóa/fallback khi blur', async () => {
  const { default: AgentEditor } = await loadAiWorkflowUiTest('components/inspector/AiWorkflowAgentStepEditor.vue')
  const props = reactive({ data: { output_key: 'last_agent' } })
  const mounted = mountAiWorkflowTest(AgentEditor, props, patch => { props.data = { ...props.data, ...patch } })
  const field = () => mounted.find(node => node.props?.label === 'Biến lưu kết quả chặng (output_key)')

  await mounted.fire(field(), 'onUpdate:modelValue', '')
  assert.equal(field().props.modelValue, '')
  await mounted.fire(field(), 'onBlur')
  assert.equal(field().props.modelValue, 'last_agent')
  await mounted.fire(field(), 'onUpdate:modelValue', 'Báo giá mới')
  assert.equal(field().props.modelValue, 'Báo giá mới')
  await mounted.fire(field(), 'onBlur')
  assert.equal(field().props.modelValue, 'bao_gia_moi')
  mounted.unmount()
})

test('store giữ KPI shadow và kết thúc tải khi API lỗi', async () => {
  setActivePinia(createPinia())

  const store = useAiWorkflowStore()
  const { aiWorkflowApi } = await loadAiWorkflowTestModule('services/aiWorkflowApi.js')

  assert.equal(store.runsSummary.shadow, 0)
  aiWorkflowApi.listRuns = async () => ({ items: [], summary: { shadow: '7', live: 2 } })
  await store.fetchRuns(1)
  assert.equal(store.runsSummary.shadow, 7)
  aiWorkflowApi.listRuns = async () => ({ summary: {} })
  await store.fetchRuns(1)
  assert.equal(store.runsSummary.shadow, 0)
  aiWorkflowApi.listRuns = async () => { throw new Error('Lỗi tải phiên') }
  await assert.rejects(store.fetchRuns(1), /Lỗi tải phiên/)
  assert.equal(store.loadingRuns, false)
})

test('Runs tải một lần khi chọn KPI, đổi trang; nhóm chờ có lựa chọn khách và duyệt', async () => {
  setActivePinia(createPinia())

  const store = useAiWorkflowStore()
  const requests = []
  const route = reactive({ params: { id: 1 } })

  store.fetchWorkflow = async () => ({ id: 1 })
  store.fetchRuns = async (_, params) => { requests.push(params) }

  const { default: Runs } = await loadAiWorkflowUiTest('views/AiWorkflowRunsWorkspace.vue', { 'vue-router': { useRoute: () => route, useRouter: () => ({ push() {} }) } })
  const mounted = mountAiWorkflowTest(Runs, {})
  const metric = () => mounted.find(node => node.type === 'CoreMetricRow')
  const table = () => mounted.find(node => node.type === 'VDataTableServer')

  await flushAiWorkflowUi()
  assert.equal(requests.length, 1)
  await mounted.fire(table(), 'onUpdate:options', { page: 1, itemsPerPage: 15 })
  assert.equal(requests.length, 1)
  await mounted.fire(metric(), 'onSelect', 'live')
  assert.equal(requests.length, 2)
  await mounted.fire(metric(), 'onSelect', 'live')
  assert.equal(requests.length, 3)
  await mounted.fire(table(), 'onUpdate:options', { page: 3, itemsPerPage: 15 })
  assert.equal(requests.length, 4)
  await mounted.fire(metric(), 'onSelect', 'failed')
  assert.equal(requests.length, 5)
  await mounted.fire(table(), 'onUpdate:options', { page: 1, itemsPerPage: 15 })
  assert.equal(requests.length, 5)
  assert.equal(requests.at(-1).status, 'failed')
  assert.equal(requests.at(-1).run_mode, undefined)
  await mounted.fire(metric(), 'onSelect', 'waiting')
  assert.equal(requests.length, 5)
  assert.ok(mounted.find(node => node.type === 'VAlert' && node.props.title === 'Chọn phiên đang chờ'))
  await mounted.fire(mounted.find(node => node.type === 'VBtn' && node.children.some(child => child.text?.trim() === 'Chờ duyệt')), 'onClick')
  assert.equal(requests.at(-1).status, 'waiting_approval')
  assert.equal(requests.length, 6)
  await mounted.fire(metric(), 'onSelect', 'waiting_input')
  assert.equal(requests.at(-1).status, 'waiting_input')
  assert.equal(requests.length, 7)
  for (const [flags, label, color] of [
    [{ is_sandbox: true, is_shadow: true }, 'Sandbox', 'warning'],
    [{ is_sandbox: false, is_shadow: true }, 'Shadow', 'info'],
    [{ is_sandbox: false, is_shadow: false }, 'Live', 'success'],
  ]) {
    store.currentRun = { id: 1, ...flags }
    await nextTick()

    const chip = mounted.find(node => node.type === 'VChip' && node.children.some(child => child.text?.trim() === label))

    assert.equal(chip.props.color, color)
  }
  mounted.unmount()
})

test('phiên bản chặn xuất bản/khôi phục khi Canvas chưa lưu; báo lỗi API khi đã lưu', async () => {
  setActivePinia(createPinia())

  const store = useAiWorkflowStore()
  const props = reactive({ workflow: { id: 1 }, modelValue: true, isDirty: true })
  let publishCount = 0
  let rollbackCount = 0

  store.versions = [{ id: 2, version: 2, graph_json: {} }]
  store.fetchVersions = async () => store.versions
  store.publishWorkflow = async () => { publishCount++; throw new Error('Xuất bản thất bại') }
  store.rollbackToVersion = async () => { rollbackCount++ }

  const { default: Versions } = await loadAiWorkflowUiTest('components/dialogs/AiWorkflowVersionsDialog.vue')
  const mounted = mountAiWorkflowTest(Versions, props)
  const publish = () => mounted.find(node => node.props?.['prepend-icon'] === 'tabler-rocket')
  const rollback = () => mounted.find(node => node.props?.['prepend-icon'] === 'tabler-history')

  assert.equal(publish().props.disabled, true)
  assert.equal(rollback().props.disabled, true)
  await mounted.fire(publish(), 'onClick')
  await mounted.fire(rollback(), 'onClick')
  assert.equal(publishCount, 0)
  assert.equal(rollbackCount, 0)
  props.isDirty = false
  await nextTick()
  await mounted.fire(publish(), 'onClick')
  await flushAiWorkflowUi()
  assert.equal(publishCount, 1)
  assert.ok(visitAiWorkflowTestTree(mounted.root).some(node => node.text?.includes('Xuất bản thất bại')))
  mounted.unmount()
})

test('auto-layout dành chiều cao theo số cổng plugin và không sửa graph', async () => {
  const { useAiWorkflowAutoLayout } = await loadAiWorkflowTestModule('composables/useAiWorkflowAutoLayout.js')
  const { computeAutoLayoutPositions } = useAiWorkflowAutoLayout()
  const nodes = [{ id: 'plugin', type: plugin.value }, { id: 'end', type: 'trigger' }]
  const edges = [{ source: 'plugin', target: 'end' }]
  const catalog = [{ ...plugin, default_handles: ['a', 'b', 'c', 'd', 'e'] }]
  const without = computeAutoLayoutPositions(nodes, edges, 'TB')
  const withCatalog = computeAutoLayoutPositions(nodes, edges, 'TB', catalog)

  assert.equal(withCatalog.end.y - without.end.y, 4 * 26)
  assert.equal(nodes[0].position, undefined)
  assert.deepEqual(computeAutoLayoutPositions(null, [], 'LR', catalog), {})
})

test('nhãn bước tiếng Việt và màu trace dùng theme', async () => {
  const { highlightAiWorkflowEdges } = await loadAiWorkflowTestModule('utils/aiWorkflowCanvasGraph.js')

  assert.deepEqual(['completed', 'paused', 'failed', 'skipped'].map(meta.getAiWorkflowStepStatusLabel), ['Hoàn tất', 'Đang chờ', 'Lỗi', 'Bỏ qua'])
  assert.equal(meta.getAiWorkflowStepStatusLabel('unknown'), 'Chưa rõ trạng thái')
  assert.match(highlightAiWorkflowEdges([{ id: 'a' }], 'a')[0].style.filter, /var\(--v-theme-success\)/)
})

test('Canvas giữ sửa đổi chưa lưu và bỏ qua kết quả phiên bản thuộc quy trình khác', async () => {
  const route = reactive({ params: {} })
  const warnings = []
  const hydrated = []
  const canvasStore = { isDirty: true, hydrateFromWorkflow: workflow => hydrated.push(workflow) }

  const { useAiWorkflowCanvasInteraction } = await loadAiWorkflowUiTest('composables/useAiWorkflowCanvasInteraction.js', {
    'vue-router': { useRoute: () => route },
    '@/composables/useSnackbar': { useSnackbar: () => ({ warning: message => warnings.push(message) }) },
    './useAiWorkflowLiveTrace': { useAiWorkflowLiveTrace: () => ({ stopTrace() {}, connect() {}, disconnect() {} }) },
  })

  let handlers

  const mounted = mountAiWorkflowTest({
    setup() {
      handlers = useAiWorkflowCanvasInteraction({ store: {}, canvasStore, workflowId: vue.ref(1), flow: {} })

      return () => null
    },
  }, {})

  handlers.onVersionsUpdated({ id: 1 })
  assert.equal(hydrated.length, 0)
  assert.equal(warnings.length, 1)
  canvasStore.isDirty = false
  handlers.onVersionsUpdated({ id: 2 })
  assert.equal(hydrated.length, 0)
  handlers.onVersionsUpdated({ id: 1 })
  assert.deepEqual(hydrated, [{ id: 1 }])
  mounted.unmount()
})

test('Sandbox khởi tạo lại theo key workflow, bỏ hội thoại/lỗi và run_id cũ', async () => {
  setActivePinia(createPinia())

  const store = useAiWorkflowStore()
  const calls = []

  store.simulateWorkflow = async (workflowId, payload) => {
    calls.push({ workflowId, payload })

    return { run: { id: 99, status: 'waiting_input', last_error: 'Lỗi phiên cũ' }, result: { replies: [{ text: 'Phản hồi phiên cũ' }] } }
  }

  const source = await readFile(new URL('../views/AiWorkflowCanvasWorkspace.vue', import.meta.url), 'utf8')
  const { default: Sandbox } = await loadAiWorkflowUiTest('components/AiWorkflowSandboxDrawer.vue')
  const props = reactive({ workflowId: 1 })

  const mounted = mountAiWorkflowTest({
    props: ['workflowId'],
    setup: componentProps => () => vue.h(Sandbox, { key: componentProps.workflowId, workflowId: componentProps.workflowId }),
  }, props)

  const send = async text => {
    await mounted.fire(mounted.find(node => node.props?.placeholder === 'Nhập tin nhắn khách hàng...'), 'onUpdate:modelValue', text)
    await mounted.fire(mounted.find(node => node.props?.icon === 'tabler-send'), 'onClick')
    await flushAiWorkflowUi()
  }

  assert.match(source, /<AiWorkflowSandboxDrawer\s[^>]*:key="workflowId"/)
  assert.match(source, /<AiWorkflowVersionsDialog\s[^>]*:is-dirty="canvasStore.isDirty"/)
  await send('Tin nhắn phiên cũ')
  assert.ok(visitAiWorkflowTestTree(mounted.root).some(node => node.text?.includes('Lỗi phiên cũ')))
  await send('Tiếp tục phiên cũ')
  assert.equal(calls[1].payload.run_id, 99)
  props.workflowId = 2
  await nextTick()
  assert.equal(visitAiWorkflowTestTree(mounted.root).some(node => node.text?.includes('phiên cũ')), false)
  await send('Tin nhắn mới')
  assert.equal(calls[2].workflowId, 2)
  assert.equal(calls[2].payload.run_id, undefined)
  mounted.unmount()
})

test('metadata chuẩn hóa nhóm, override catalog, AI Tool và plugin defaults độc lập', () => {
  assert.equal(meta.getWorkflowNodeMeta('tool_action').group, 'php_logic')
  assert.equal(meta.getWorkflowNodeMeta('collect_brief').group, 'flow_pause')
  assert.equal(meta.normalizeAiWorkflowGroup('php'), 'php_logic')
  assert.equal(meta.normalizeAiWorkflowGroup('pause'), 'flow_pause')
  assert.equal(meta.normalizeAiWorkflowGroup('unknown'), 'php_logic')

  const override = meta.getWorkflowNodeMeta('ai_tool_action', [{ value: 'ai_tool_action', label: 'AI mới', group_key: 'ai', color: 'info' }])

  assert.equal(override.label, 'AI mới')
  assert.equal(override.color, 'info')
  assert.deepEqual(meta.getNodeOutputHandles({ type: 'ai_tool_action' }).map(item => item.key), ['success', 'error'])
  assert.deepEqual(meta.getNodeOutputHandles({ type: plugin.value }, [plugin]).map(item => item.key), plugin.default_handles)
  assert.deepEqual(meta.getNodeOutputHandles({ type: 'unknown' }).map(item => item.key), ['out'])
  assert.equal(meta.getWorkflowNodeMeta(plugin.value, [plugin]).executionMode, 'llm')

  const a = meta.createDefaultWorkflowNode(plugin.value, { x: 10, y: 20 }, 'a', plugin)

  a.data.config.enabled = false
  assert.equal(plugin.default_data.config.enabled, true)

  const ai = meta.createDefaultWorkflowNode('ai_tool_action')

  assert.equal(ai.data.idempotency_mode, 'per_brief_version')
  assert.equal(ai.data.output_key, 'ai_tool_result')
  assert.equal(ai.data.queue_attachments_for_channel, true)
})

test('schema giữ biến, false/0, JSON lỗi và tags; chuẩn hóa options cả hai dạng', () => {
  for (const type of ['number', 'integer']) {
    assert.equal(schema.parseAiWorkflowField({ type }, '50'), 50)
    assert.equal(schema.parseAiWorkflowField({ type }, '1.5'), 1.5)
    assert.equal(schema.parseAiWorkflowField({ type }, '{{ slots.qty }}'), '{{ slots.qty }}')
    assert.equal(schema.parseAiWorkflowField({ type }, ''), '')
    assert.equal(schema.parseAiWorkflowField({ type }, 'Infinity'), 'Infinity')
  }
  assert.deepEqual(schema.parseAiWorkflowField({ type: 'tags' }, 'a, b, '), ['a', 'b'])
  assert.equal(schema.parseAiWorkflowField({ type: 'tags' }, '{{ slots.tags }}'), '{{ slots.tags }}')
  assert.equal(schema.formatAiWorkflowField({ type: 'tags' }, ['a', 'b']), 'a, b')
  assert.equal(schema.parseAiWorkflowField({ type: 'json' }, '{broken'), '{broken')
  assert.deepEqual(schema.parseAiWorkflowField({ type: 'json' }, '{"a":1}'), { a: 1 })
  assert.deepEqual(schema.parseAiWorkflowField({ type: 'json' }, '{"a":"{{ message }}"}'), { a: '{{ message }}' })
  assert.deepEqual(schema.aiWorkflowFieldOptions({ options: ['1:1', { label: 'Rộng', value: '4:3' }] }), [{ label: '1:1', value: '1:1' }, { label: 'Rộng', value: '4:3' }])
  assert.deepEqual(schema.aiWorkflowFieldDefaults([{ key: 'zero', default: 0 }, { key: 'off', default: false }, { key: 'skip', default: null }]), { zero: 0, off: false })
})

test('store giữ cổng plugin khi sửa, tạo defaults, khai báo state AI/PHP/Agent và serialize', () => {
  setActivePinia(createPinia())

  const store = useAiWorkflowStore()
  const canvas = useAiWorkflowCanvasStore()

  store.catalog.node_types = [plugin]
  canvas.hydrateFromWorkflow({ trigger_type: 'manual', graph_json: { nodes: [], edges: [] } })

  const source = canvas.addNode(plugin.value, { x: 5, y: 10 }).node
  const target = canvas.addNode('ai_tool_action').node

  canvas.connectNodes({ source: source.id, target: target.id, sourceHandle: 'accepted' })
  canvas.updateNodeData(source.id, { label: 'Đã đổi' })
  assert.equal(canvas.edges.length, 1)
  assert.equal(canvas.edges[0].sourceHandle, 'accepted')
  canvas.updateNodeData(target.id, { output_key: 'image', extract_first_item: true })
  canvas.addNode('tool_action')
  canvas.addNode('agent_step')
  assert.deepEqual(new Set(canvas.declaredStateKeys), new Set(['image', 'image_first', 'lookup_result', 'lookup_result_first', 'last_agent']))
  canvas.addNode('trigger')
  assert.equal(canvas.addNode('trigger').ok, false)
  assert.equal(canvas.nodes.find(node => node.type === 'trigger').data.trigger_type, 'manual')

  const graph = canvas.serializeGraph()

  canvas.hydrateFromWorkflow({ graph_json: graph })
  assert.equal(canvas.edges.length, 1)
  assert.equal(canvas.isDirty, false)
})

const tools = [
  { key: 'php.a', label: 'Công cụ A', workflow_category: 'B', is_workflow_callable: true, workflow_kind: 'php', workflow_fields: [{ key: 'prompt', label: 'Nội dung', type: 'text' }, { key: 'qty', label: 'Số lượng', type: 'integer', default: 0 }, { key: 'tags', label: 'Nhãn', type: 'tags' }] },
  { key: 'php.b', label: 'Công cụ B', workflow_category: 'A', is_workflow_callable: true, workflow_kind: 'php', workflow_fields: [{ key: 'enabled', type: 'boolean', default: false }] },
  { key: 'ai.a', label: 'Sinh ảnh', is_workflow_callable: true, workflow_kind: 'ai', workflow_fields: [] },
  { key: 'hidden', label: 'Ẩn', is_workflow_callable: false, workflow_kind: 'php' },
]

test('editor lọc tool, khôi phục nháp A/B, chèn đúng ô focus và giữ tham số legacy', async () => {
  const props = reactive({ nodeId: 'one', toolKind: 'php', tools, variableHints: ['{{ slots.qty }}'], data: { tool_key: 'php.a', arguments: { prompt: 'Nháp A', extra: { keep: true } } } })
  const mounted = mountAiWorkflowTest(ToolEditor, props, patch => { props.data = { ...props.data, ...patch } })
  const field = label => mounted.find(node => node.props?.label === label)
  const choose = key => mounted.fire(field('Công cụ PHP *'), 'onUpdate:modelValue', key)

  assert.deepEqual(field('Công cụ PHP *').props.items.map(item => item.key), ['php.b', 'php.a'])
  await mounted.fire(field('Số lượng'), 'onUpdate:modelValue', '50')
  await mounted.fire(field('Số lượng'), 'onFocus')
  await mounted.fire(mounted.find(node => node.type === 'VChip'), 'onClick')
  assert.equal(props.data.arguments.qty, '50 {{ slots.qty }}')
  assert.equal(props.data.arguments.prompt, 'Nháp A')
  await mounted.fire(field('extra'), 'onFocus')
  await mounted.fire(mounted.find(node => node.type === 'VChip'), 'onClick')
  assert.equal(props.data.arguments.extra, '{"keep":true} {{ slots.qty }}')
  await choose('php.b')
  assert.deepEqual(props.data.arguments, { enabled: false })
  await mounted.fire(mounted.find(node => node.type === 'VSwitch' && node.props.label === 'enabled'), 'onUpdate:modelValue', true)
  await choose('php.a')
  assert.equal(props.data.arguments.prompt, 'Nháp A')
  assert.equal(props.data.arguments.extra, '{"keep":true} {{ slots.qty }}')
  await choose('php.b')
  assert.equal(props.data.arguments.enabled, true)
  await choose('php.a')
  await mounted.fire(field('Tên tham số bổ sung'), 'onUpdate:modelValue', 'prompt')
  await mounted.fire(mounted.find(node => node.type === 'VBtn' && node.props['prepend-icon'] === 'tabler-plus'), 'onClick')
  assert.ok(field('Tên tham số bổ sung').props['error-messages'])
  assert.equal(props.data.arguments.prompt, 'Nháp A')
  await mounted.fire(field('Tên tham số bổ sung'), 'onUpdate:modelValue', 'new_key')
  await mounted.fire(mounted.find(node => node.type === 'VBtn' && node.props['prepend-icon'] === 'tabler-plus'), 'onClick')
  assert.equal(props.data.arguments.new_key, '')
  await mounted.fire(mounted.find(node => node.props?.title === 'Xóa tham số new_key'), 'onClick')
  assert.equal(Object.hasOwn(props.data.arguments, 'new_key'), false)
  props.nodeId = 'two'
  props.data = { tool_key: 'php.b', arguments: {} }
  await nextTick()
  await choose('php.a')
  assert.deepEqual(props.data.arguments, { qty: 0 })
  await mounted.fire(mounted.find(node => node.type === 'VChip'), 'onClick')
  assert.equal(props.data.arguments.prompt, '{{ slots.qty }}')
  mounted.unmount()
  props.data = { tool_key: 'php.b', arguments: {} }

  const reopened = mountAiWorkflowTest(ToolEditor, props, patch => { props.data = { ...props.data, ...patch } })

  await reopened.fire(reopened.find(node => node.props?.label === 'Công cụ PHP *'), 'onUpdate:modelValue', 'php.a')
  assert.deepEqual(props.data.arguments, { qty: 0 })
  reopened.unmount()
})

test('tool legacy không có catalog vẫn hiển thị và sửa được; tool AI chỉ thấy AI', async () => {
  const props = reactive({ nodeId: 'legacy', toolKind: 'ai', tools, data: { tool_key: 'removed', arguments: { legacy: 123 } }, variableHints: ['{{ message }}'] })
  const mounted = mountAiWorkflowTest(ToolEditor, props, patch => { props.data = { ...props.data, ...patch } })
  const select = mounted.find(node => node.props?.label === 'Công cụ AI *')

  assert.deepEqual(select.props.items.map(item => item.key), ['ai.a', 'removed'])
  assert.match(select.props.items[1].label, /Tương thích bản cũ/)
  await mounted.fire(mounted.find(node => node.props?.label === 'legacy'), 'onUpdate:modelValue', '{bad')
  assert.equal(props.data.arguments.legacy, '{bad')
  mounted.unmount()
})

test('plugin form phát patch và giữ số/nội suy; select tùy chọn có thể xóa', async () => {
  const props = reactive({ schema: [{ key: 'qty', label: 'Số lượng', type: 'number' }, { key: 'mode', label: 'Chế độ', type: 'select', default: 'a', options: ['a', 'b'] }], data: {} })
  const mounted = mountAiWorkflowTest(DynamicFields, props, patch => { props.data = { ...props.data, ...patch } })

  await mounted.fire(mounted.find(node => node.props?.label === 'Số lượng'), 'onUpdate:modelValue', '{{ slots.width_mm }}')
  assert.equal(props.data.qty, '{{ slots.width_mm }}')
  await mounted.fire(mounted.find(node => node.props?.label === 'Chế độ'), 'onUpdate:modelValue', null)
  assert.equal(mounted.find(node => node.props?.label === 'Chế độ').props.modelValue, null)
  mounted.unmount()
})

test('palette lấy toàn bộ catalog theo nhóm, tìm kiếm/xóa tìm kiếm và fallback tĩnh', async () => {
  const props = reactive({ catalogNodes: [plugin, { value: 'legacy.plugin', label: 'Cũ', group_key: 'pause' }, { value: 'unknown.plugin', group_key: 'unknown' }] })
  const mounted = mountAiWorkflowTest(Palette, props)
  const cards = () => visitAiWorkflowTestTree(mounted.root).filter(node => node.props?.draggable)

  assert.equal(cards().length, 3)
  assert.deepEqual(cards().map(card => card.parent.parent.children[0].text), ['Trí tuệ AI', 'Công cụ & Logic PHP', 'Chờ & Chuyển giao'])

  const search = mounted.find(node => node.props?.placeholder === 'Tìm nhanh loại Node...')

  await mounted.fire(search, 'onUpdate:modelValue', 'example')
  assert.equal(cards().length, 1)
  await mounted.fire(search, 'onUpdate:modelValue', null)
  assert.equal(cards().length, 3)
  props.catalogNodes = []
  await nextTick()
  assert.equal(cards().length, 9)
  mounted.unmount()
})

test('cài đặt chung giữ nguyên các khóa mở rộng khi đổi giới hạn bước', async () => {
  const props = reactive({ workflow: { settings_json: { custom: { retained: true }, quiet_hours: { start: '23:00', timezone: 'Asia/Bangkok' } } } })
  const mounted = mountAiWorkflowTest(Settings, props, patch => { props.workflow = { ...props.workflow, ...patch } })

  await mounted.fire(mounted.find(node => node.props?.label?.startsWith('Giới hạn cầu chì')), 'onUpdate:modelValue', 22)
  assert.equal(props.workflow.settings_json.max_steps_per_tick, 22)
  assert.deepEqual(props.workflow.settings_json.custom, { retained: true })
  assert.equal(props.workflow.settings_json.quiet_hours.timezone, 'Asia/Bangkok')
  mounted.unmount()
})
