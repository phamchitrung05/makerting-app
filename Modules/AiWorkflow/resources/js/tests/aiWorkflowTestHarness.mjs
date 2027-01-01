/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nạp SFC và dựng cây Vue trong bộ nhớ để tự kiểm tra không cần DOM.
 * CÁC HÀM/METHOD TRONG FILE: moduleFor, loadAiWorkflowTestModule, mountAiWorkflowTest,
 * visitAiWorkflowTestTree; renderer mô phỏng thao tác host, không mô phỏng logic editor.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): file/props → component thật, cây UI và sự kiện.
 * =====================================================================
 */
import fs from 'node:fs/promises'
import path from 'node:path'
import vm from 'node:vm'
import { fileURLToPath } from 'node:url'
import { compileScript, parse } from '@vue/compiler-sfc'
import { createRenderer, h, nextTick } from 'vue'

const moduleCache = new Map()

/** INPUT: tên module và file gọi. OUTPUT: module ESM; API mạng được thay bằng stub. */
async function moduleFor(specifier, parent) {
  let id = specifier.startsWith('.') ? path.resolve(path.dirname(parent), specifier) : specifier
  if (path.isAbsolute(id) && !path.extname(id))
    id += '.js'
  if (moduleCache.has(id))
    return moduleCache.get(id)

  let result
  if (id.endsWith('aiWorkflowApi.js')) {
    result = new vm.SyntheticModule(['aiWorkflowApi'], function () { this.setExport('aiWorkflowApi', {}) })
  } else if (path.isAbsolute(id)) {
    let source = await fs.readFile(id, 'utf8')
    if (id.endsWith('.vue')) {
      const { descriptor, errors } = parse(source, { filename: id })
      if (errors.length)
        throw errors[0]
      source = compileScript(descriptor, { id, inlineTemplate: true }).content
    }
    result = new vm.SourceTextModule(source, { identifier: id })
  } else {
    const imported = await import(id)

    result = new vm.SyntheticModule(Object.keys(imported), function () {
      for (const key of Object.keys(imported))
        this.setExport(key, imported[key])
    }, { identifier: id })
  }
  moduleCache.set(id, result)

  return result
}

/** INPUT: đường dẫn từ thư mục js. OUTPUT: namespace module đã biên dịch và thực thi. */
export async function loadAiWorkflowTestModule(relativePath) {
  const file = fileURLToPath(new URL(`../${relativePath}`, import.meta.url))
  const module = await moduleFor(file, file)

  if (module.status === 'unlinked')
    await module.link((specifier, parent) => moduleFor(specifier, parent.identifier))
  if (module.status === 'linked')
    await module.evaluate()

  return module.namespace
}

const renderer = createRenderer({
  createElement: type => ({ type, props: {}, children: [] }),
  createText: text => ({ type: '#text', text }),
  createComment: text => ({ type: '#comment', text }),
  setText: (node, text) => { node.text = text },
  setElementText: (node, text) => { node.text = text; node.children = [] },
  patchProp: (node, key, previous, value) => { node.props[key] = value },
  parentNode: node => node.parent,
  nextSibling: node => node.parent?.children[node.parent.children.indexOf(node) + 1] || null,
  insert(node, parent, anchor = null) {
    if (node.parent)
      node.parent.children.splice(node.parent.children.indexOf(node), 1)
    node.parent = parent
    parent.children.splice(anchor ? parent.children.indexOf(anchor) : parent.children.length, 0, node)
  },
  remove(node) {
    node.parent?.children.splice(node.parent.children.indexOf(node), 1)
  },
})

/** INPUT: component/props và patch handler. OUTPUT: cây UI, emit DOM giả lập, unmount. */
export function mountAiWorkflowTest(component, props, onPatch = () => {}) {
  const root = { children: [] }
  const app = renderer.createApp({ render: () => h(component, { ...props, onPatch }) })

  for (const name of ['AppTextField', 'AppTextarea', 'AppSelect', 'AppAutocomplete', 'VSwitch', 'VChip', 'VBtn', 'VExpansionPanels', 'VExpansionPanel', 'VExpansionPanelText', 'VListItem', 'VDivider', 'VAvatar', 'VIcon', 'VRow', 'VCol']) {
    app.component(name, { props: { modelValue: { type: [String, Number, Boolean, Object, Array], default: undefined } }, setup: (props, { attrs, slots }) => () => h(name, { ...attrs, modelValue: props.modelValue }, slots.default?.()) })
  }
  app.config.warnHandler = message => { throw new Error(message) }
  app.mount(root)

  return {
    root,
    unmount: () => app.unmount(),
    find: predicate => visitAiWorkflowTestTree(root).find(predicate),
    async fire(node, event, value) {
      if (!node?.props[event])
        throw new Error(`Thiếu sự kiện ${event}`)
      node.props[event](value)
      await nextTick()
    },
  }
}

/** INPUT: node host. OUTPUT: các phần tử hiển thị; không đọc state nội bộ component. */
export function visitAiWorkflowTestTree(node) {
  return [node, ...(node.children || []).flatMap(visitAiWorkflowTestTree)]
}
