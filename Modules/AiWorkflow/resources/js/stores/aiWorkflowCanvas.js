/*
 * =====================================================================
 * CHỨC NĂNG FILE: Pinia Store quản lý trạng thái phiên làm việc trên
 * Bảng vẽ Visual Canvas `@vue-flow/core` (`useAiWorkflowCanvasStore`).
 * =====================================================================
 *
 * Tuân thủ quy tắc 3 phần đối xứng trong `FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - File: `stores/aiWorkflowCanvas.js`
 * - Export: `useAiWorkflowCanvasStore`
 * - ID: `'aiWorkflowCanvas'`
 * =====================================================================
 */
/* eslint-disable camelcase */
import { defineStore } from 'pinia'
import { computed, ref, shallowRef } from 'vue'
import { useAiWorkflowStore } from './aiWorkflow'
import { highlightAiWorkflowEdges, decorateAiWorkflowEdge, hydrateAiWorkflowGraph, serializeAiWorkflowGraph, getAiWorkflowDeclaredSlots, getAiWorkflowDeclaredStateKeys } from '../utils/aiWorkflowCanvasGraph'
import {
  createDefaultWorkflowNode,
  getNodeOutputHandles,
} from '../utils/aiWorkflowMeta'

export const useAiWorkflowCanvasStore = defineStore('aiWorkflowCanvas', () => {
  const store = useAiWorkflowStore()
  const catalogNodes = computed(() => store.catalog.node_types)
  const workflow = ref(null)
  const nodes = ref([])
  const edges = ref([])
  const viewport = ref({ x: 40, y: 40, zoom: 0.92 })

  const selectedNodeId = shallowRef(null)
  const selectedEdgeId = shallowRef(null)
  const inspectorMode = shallowRef(null) // 'node' | 'edge' | 'settings' | null
  const isDirty = shallowRef(false)

  const validationErrors = ref([])
  const validating = shallowRef(false)
  const activeTraceNodeId = shallowRef(null)
  const activeTraceEdgeId = shallowRef(null)
  const visitedTraceNodeIds = ref([])

  const selectedNode = computed(() => nodes.value.find(node => node.id === selectedNodeId.value) || null)

  const selectedEdge = computed(() => edges.value.find(edge => edge.id === selectedEdgeId.value) || null)

  const errorsByNodeId = computed(() => {
    const map = {}
    for (const err of validationErrors.value) {
      const nId = err?.node_id
      if (!nId)
        continue

      if (!map[nId])
        map[nId] = []

      map[nId].push(err)
    }

    return map
  })

  const declaredSlots = computed(() => getAiWorkflowDeclaredSlots(nodes.value))
  const declaredStateKeys = computed(() => getAiWorkflowDeclaredStateKeys(nodes.value))

  /** Làm mới màu/nhãn dây theo catalog. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function rebuildEdgeStyles() {
    const nodeMap = new Map(nodes.value.map(n => [n.id, n]))

    edges.value = edges.value.map(edge => decorateAiWorkflowEdge(edge, nodeMap, catalogNodes.value))
  }

  /**
   * INPUT: workflow API. OUTPUT: nạp Canvas, xóa dirty/selection/trace.
   */
  function hydrateFromWorkflow(wf) {
    workflow.value = wf ? JSON.parse(JSON.stringify(wf)) : null

    const graph = hydrateAiWorkflowGraph(wf, catalogNodes.value)

    nodes.value = graph.nodes
    edges.value = graph.edges
    viewport.value = graph.viewport
    selectedNodeId.value = null
    selectedEdgeId.value = null
    inspectorMode.value = null
    validationErrors.value = []
    activeTraceNodeId.value = null
    activeTraceEdgeId.value = null
    visitedTraceNodeIds.value = []
    isDirty.value = false
  }

  /**
   * INPUT: viewport. OUTPUT: graph_json sạch, không sửa store.
   */
  function serializeGraph(currentViewport = null) {
    return serializeAiWorkflowGraph(nodes.value, edges.value, viewport.value, currentViewport)
  }

  /** Chọn node và mở editor. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function selectNode(nodeId) {
    selectedEdgeId.value = null
    selectedNodeId.value = nodeId
    inspectorMode.value = nodeId ? 'node' : null
  }

  /** Chọn dây và mở editor. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function selectEdge(edgeId) {
    selectedNodeId.value = null
    selectedEdgeId.value = edgeId
    inspectorMode.value = edgeId ? 'edge' : null
  }

  /** Mở cấu hình chung. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function openSettingsInspector() {
    selectedNodeId.value = null
    selectedEdgeId.value = null
    inspectorMode.value = 'settings'
  }

  /** Đóng inspector và xóa lựa chọn. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function closeInspector() {
    selectedNodeId.value = null
    selectedEdgeId.value = null
    inspectorMode.value = null
  }

  /** Tạo node theo defaults/catalog, chặn Trigger trùng. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function addNode(type, position) {
    if (type === 'trigger' && nodes.value.some(n => n.type === 'trigger'))
      return { ok: false, reason: 'Mỗi quy trình chỉ có duy nhất 1 node Trigger điểm đầu.' }

    const created = createDefaultWorkflowNode(type, position, null, catalogNodes.value.find(node => node.value === type))
    if (type === 'trigger' && workflow.value?.trigger_type)
      created.data.trigger_type = workflow.value.trigger_type

    nodes.value = [...nodes.value, created]
    isDirty.value = true
    selectNode(created.id)

    return { ok: true, node: created }
  }

  /** Lưu tọa độ node sau kéo. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function updateNodePosition(nodeId, nextPosition) {
    const idx = nodes.value.findIndex(n => n.id === nodeId)
    if (idx === -1)
      return

    nodes.value[idx] = {
      ...nodes.value[idx],
      position: {
        x: Math.round(Number(nextPosition?.x ?? 0)),
        y: Math.round(Number(nextPosition?.y ?? 0)),
      },
    }
    isDirty.value = true
  }

  /** Hợp nhất dữ liệu node, giữ dây hợp lệ theo catalog. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function updateNodeData(nodeId, nextDataPatch) {
    const idx = nodes.value.findIndex(n => n.id === nodeId)
    if (idx === -1)
      return

    const current = nodes.value[idx]

    const mergedData = {
      ...(current.data || {}),
      ...nextDataPatch,
    }

    const updatedNode = { ...current, data: mergedData }

    const nextNodes = [...nodes.value]

    nextNodes[idx] = updatedNode
    nodes.value = nextNodes

    // Loại bỏ các dây nối có sourceHandle không còn tồn tại sau khi đổi cấu hình nhánh/chế độ.
    const allowedSet = new Set(getNodeOutputHandles(updatedNode, catalogNodes.value).map(h => h.key))

    edges.value = edges.value.filter(e => e.source !== nodeId || allowedSet.has(e.sourceHandle || 'out'))
    rebuildEdgeStyles()
    isDirty.value = true
  }

  /** Xóa node, dây liên quan và lỗi. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function removeNode(nodeId) {
    if (!nodeId)
      return

    nodes.value = nodes.value.filter(n => n.id !== nodeId)
    edges.value = edges.value.filter(e => e.source !== nodeId && e.target !== nodeId)
    validationErrors.value = validationErrors.value.filter(err => err?.node_id !== nodeId)

    if (selectedNodeId.value === nodeId)
      closeInspector()

    isDirty.value = true
  }

  /** Nối node, thay dây cũ tại cùng cổng nguồn. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function connectNodes(connection) {
    const source = String(connection?.source || '')
    const target = String(connection?.target || '')
    const sourceHandle = String(connection?.sourceHandle || 'out')
    const targetHandle = String(connection?.targetHandle || 'in')

    if (!source || !target || source === target)
      return

    const targetNode = nodes.value.find(n => n.id === target)
    if (targetNode?.type === 'trigger')
      return

    const nodeMap = new Map(nodes.value.map(n => [n.id, n]))

    // Mỗi cổng ra (source + sourceHandle) giữ 1 dây đích rõ ràng để đồ thị deterministic 100%.
    const filtered = edges.value.filter(
      e => !(e.source === source && (e.sourceHandle || 'out') === sourceHandle),
    )

    const newEdge = decorateAiWorkflowEdge({
      id: `e_${source}_${sourceHandle}_${target}_${Date.now().toString(36)}`,
      source,
      target,
      sourceHandle,
      targetHandle,
    }, nodeMap, catalogNodes.value)

    edges.value = [...filtered, newEdge]
    isDirty.value = true
  }

  /** Đổi nhãn dây nối. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function updateEdgeLabel(edgeId, nextLabel) {
    const idx = edges.value.findIndex(e => e.id === edgeId)
    if (idx === -1)
      return

    const nextEdges = [...edges.value]

    nextEdges[idx] = { ...nextEdges[idx], label: String(nextLabel ?? '') }
    edges.value = nextEdges
    isDirty.value = true
  }

  /** Xóa dây và đóng editor nếu đang chọn. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function removeEdge(edgeId) {
    if (!edgeId)
      return

    edges.value = edges.value.filter(e => e.id !== edgeId)
    if (selectedEdgeId.value === edgeId)
      closeInspector()

    isDirty.value = true
  }

  /** Cập nhật workflow và đồng bộ Trigger. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function updateWorkflowMeta(patch = {}) {
    if (!workflow.value)
      return

    workflow.value = {
      ...workflow.value,
      ...patch,
    }

    if (patch.trigger_type) {
      const trigNode = nodes.value.find(n => n.type === 'trigger')
      if (trigNode)
        updateNodeData(trigNode.id, { trigger_type: patch.trigger_type })
    }

    isDirty.value = true
  }

  /** Áp dụng vị trí sau căn chỉnh. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function applyLayoutPositions(positionMap) {
    if (!positionMap || typeof positionMap !== 'object')
      return

    nodes.value = nodes.value.map(node => {
      const pos = positionMap[node.id]
      if (!pos)
        return node

      return {
        ...node,
        position: {
          x: Math.round(pos.x),
          y: Math.round(pos.y),
        },
      }
    })
    isDirty.value = true
  }

  /** Cập nhật lỗi kiểm định. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function setValidationErrors(errors) {
    validationErrors.value = Array.isArray(errors) ? errors : []
  }

  /** Cập nhật workflow và bỏ cờ thay đổi. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function markSaved(updatedWorkflow) {
    if (updatedWorkflow && typeof updatedWorkflow === 'object') {
      workflow.value = {
        ...workflow.value,
        ...updatedWorkflow,
      }
    }
    isDirty.value = false
  }

  /** Đánh dấu node/dây trong trace. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function setTraceHighlight(nodeId = null, edgeId = null, visitedIds = null) {
    activeTraceNodeId.value = nodeId
    activeTraceEdgeId.value = edgeId

    if (Array.isArray(visitedIds))
      visitedTraceNodeIds.value = visitedIds

    edges.value = highlightAiWorkflowEdges(edges.value, edgeId)
  }

  /** Xóa đánh dấu trace. INPUT: tham số action. OUTPUT: cập nhật store, không gọi API. */
  function clearTraceHighlight() {
    setTraceHighlight(null, null, [])
  }

  return {
    workflow, nodes, edges, viewport,
    selectedNodeId, selectedEdgeId, inspectorMode, isDirty,
    validationErrors, validating, activeTraceNodeId, activeTraceEdgeId,
    visitedTraceNodeIds, selectedNode, selectedEdge, errorsByNodeId,
    declaredSlots, declaredStateKeys, hydrateFromWorkflow, serializeGraph,
    selectNode, selectEdge, openSettingsInspector, closeInspector,
    addNode, updateNodePosition, updateNodeData, removeNode,
    connectNodes, updateEdgeLabel, removeEdge, updateWorkflowMeta,
    applyLayoutPositions, setValidationErrors, setTraceHighlight, clearTraceHighlight,
    markSaved,
  }
})
