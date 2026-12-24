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
import { MarkerType } from '@vue-flow/core'
import { defineStore } from 'pinia'
import { computed, ref, shallowRef } from 'vue'
import {
  createDefaultWorkflowNode,
  getNodeOutputHandles,
  getWorkflowHandleMeta,
} from '../utils/aiWorkflowMeta'

const HANDLE_STROKE_BY_COLOR = {
  primary: '#7367F0',
  success: '#28C76F',
  warning: '#FF9F43',
  error: '#EA5455',
  info: '#00CFE8',
  secondary: '#82868B',
}

function resolveHandleColorHex(handleKey, sourceNode) {
  const handles = sourceNode ? getNodeOutputHandles(sourceNode) : []
  const matched = handles.find(h => h.key === handleKey)
  const colorName = matched?.color || getWorkflowHandleMeta(handleKey).color

  return HANDLE_STROKE_BY_COLOR[colorName] || HANDLE_STROKE_BY_COLOR.primary
}

function decorateEdge(rawEdge, nodeMap) {
  const sourceNode = nodeMap.get(rawEdge.source)
  const handleKey = rawEdge.sourceHandle || 'out'
  const stroke = resolveHandleColorHex(handleKey, sourceNode)

  const defaultLabel = rawEdge.label !== undefined
    ? rawEdge.label
    : (getNodeOutputHandles(sourceNode).find(h => h.key === handleKey)?.label || '')

  return {
    id: String(rawEdge.id || `e_${rawEdge.source}_${handleKey}_${rawEdge.target}`),
    source: String(rawEdge.source),
    target: String(rawEdge.target),
    sourceHandle: handleKey,
    targetHandle: rawEdge.targetHandle || 'in',
    type: 'smoothstep',
    label: defaultLabel,
    animated: handleKey === 'timeout' || handleKey === 'waiting',
    style: {
      stroke,
      strokeWidth: 2.2,
    },
    markerEnd: {
      type: MarkerType.ArrowClosed,
      color: stroke,
    },
    labelBgPadding: [6, 4],
    labelBgBorderRadius: 6,
  }
}

export const useAiWorkflowCanvasStore = defineStore('aiWorkflowCanvas', () => {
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

  const selectedNode = computed(() => {
    if (!selectedNodeId.value)
      return null

    return nodes.value.find(n => n.id === selectedNodeId.value) || null
  })

  const selectedEdge = computed(() => {
    if (!selectedEdgeId.value)
      return null

    return edges.value.find(e => e.id === selectedEdgeId.value) || null
  })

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

  const declaredSlots = computed(() => {
    const found = new Map()
    for (const node of nodes.value) {
      if (node?.type !== 'collect_brief' || !Array.isArray(node.data?.slots))
        continue

      for (const slot of node.data.slots) {
        const key = String(slot?.key || '').trim()
        if (key && !found.has(key))
          found.set(key, { key, label: slot.label || key, type: slot.type || 'string' })
      }
    }

    return Array.from(found.values())
  })

  const declaredStateKeys = computed(() => {
    const keys = new Set()
    for (const node of nodes.value) {
      if ((node?.type === 'tool_action' || node?.type === 'agent_step') && node.data?.output_key) {
        const outKey = String(node.data.output_key).trim()
        if (outKey) {
          if (node.type === 'tool_action' && node.data?.extract_first_item)
            keys.add(`${outKey}_first`)

          keys.add(outKey)
        }
      }
    }

    return Array.from(keys)
  })

  function rebuildEdgeStyles() {
    const nodeMap = new Map(nodes.value.map(n => [n.id, n]))

    edges.value = edges.value.map(edge => decorateEdge(edge, nodeMap))
  }

  /**
   * CHỨC NĂNG: Nạp dữ liệu quy trình từ API vào state Canvas (reset dirty & selection).
   */
  function hydrateFromWorkflow(wf) {
    workflow.value = wf ? JSON.parse(JSON.stringify(wf)) : null

    const rawGraph = wf?.graph_json && typeof wf.graph_json === 'object'
      ? wf.graph_json
      : { nodes: [], edges: [] }

    const rawNodes = Array.isArray(rawGraph.nodes) ? rawGraph.nodes : []
    const rawEdges = Array.isArray(rawGraph.edges) ? rawGraph.edges : []

    const hydratedNodes = rawNodes.map((n, idx) => ({
      id: String(n.id || `node_${idx + 1}`),
      type: String(n.type || 'trigger'),
      position: {
        x: Number(n.position?.x ?? 120 + idx * 300),
        y: Number(n.position?.y ?? 200),
      },
      data: n.data && typeof n.data === 'object'
        ? JSON.parse(JSON.stringify(n.data))
        : {},
    }))

    const nodeMap = new Map(hydratedNodes.map(n => [n.id, n]))

    nodes.value = hydratedNodes
    edges.value = rawEdges
      .filter(e => e && nodeMap.has(String(e.source)) && nodeMap.has(String(e.target)))
      .map(e => decorateEdge(e, nodeMap))

    viewport.value = rawGraph.viewport && typeof rawGraph.viewport === 'object'
      ? {
        x: Number(rawGraph.viewport.x ?? 40),
        y: Number(rawGraph.viewport.y ?? 40),
        zoom: Number(rawGraph.viewport.zoom ?? 0.92),
      }
      : { x: 40, y: 40, zoom: 0.92 }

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
   * CHỨC NĂNG: Xuất payload `graph_json` sạch để lưu xuống DB hoặc gửi kiểm định.
   */
  function serializeGraph(currentViewport = null) {
    const cleanViewport = currentViewport && typeof currentViewport === 'object'
      ? {
        x: Math.round(Number(currentViewport.x ?? viewport.value.x)),
        y: Math.round(Number(currentViewport.y ?? viewport.value.y)),
        zoom: Number(Number(currentViewport.zoom ?? viewport.value.zoom).toFixed(2)),
      }
      : viewport.value

    const cleanNodes = nodes.value.map(n => ({
      id: n.id,
      type: n.type,
      position: {
        x: Math.round(Number(n.position?.x ?? 0)),
        y: Math.round(Number(n.position?.y ?? 0)),
      },
      data: JSON.parse(JSON.stringify(n.data || {})),
    }))

    const cleanEdges = edges.value.map(e => ({
      id: e.id,
      source: e.source,
      sourceHandle: e.sourceHandle || 'out',
      target: e.target,
      targetHandle: e.targetHandle || 'in',
      label: e.label || '',
    }))

    return {
      viewport: cleanViewport,
      nodes: cleanNodes,
      edges: cleanEdges,
    }
  }

  function selectNode(nodeId) {
    selectedEdgeId.value = null
    selectedNodeId.value = nodeId
    inspectorMode.value = nodeId ? 'node' : null
  }

  function selectEdge(edgeId) {
    selectedNodeId.value = null
    selectedEdgeId.value = edgeId
    inspectorMode.value = edgeId ? 'edge' : null
  }

  function openSettingsInspector() {
    selectedNodeId.value = null
    selectedEdgeId.value = null
    inspectorMode.value = 'settings'
  }

  function closeInspector() {
    selectedNodeId.value = null
    selectedEdgeId.value = null
    inspectorMode.value = null
  }

  function addNode(type, position) {
    if (type === 'trigger' && nodes.value.some(n => n.type === 'trigger'))
      return { ok: false, reason: 'Mỗi quy trình chỉ có duy nhất 1 node Trigger điểm đầu.' }

    const created = createDefaultWorkflowNode(type, position)
    if (type === 'trigger' && workflow.value?.trigger_type)
      created.data.trigger_type = workflow.value.trigger_type

    nodes.value = [...nodes.value, created]
    isDirty.value = true
    selectNode(created.id)

    return { ok: true, node: created }
  }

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

  function updateNodeData(nodeId, nextDataPatch) {
    const idx = nodes.value.findIndex(n => n.id === nodeId)
    if (idx === -1)
      return

    const current = nodes.value[idx]

    const mergedData = {
      ...(current.data || {}),
      ...nextDataPatch,
    }

    const updatedNode = {
      ...current,
      data: mergedData,
    }

    const nextNodes = [...nodes.value]

    nextNodes[idx] = updatedNode
    nodes.value = nextNodes

    // Loại bỏ các dây nối có sourceHandle không còn tồn tại sau khi đổi cấu hình nhánh/chế độ.
    const allowedSet = new Set(getNodeOutputHandles(updatedNode).map(h => h.key))

    edges.value = edges.value.filter(e => e.source !== nodeId || allowedSet.has(e.sourceHandle || 'out'))
    rebuildEdgeStyles()
    isDirty.value = true
  }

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

    const newEdge = decorateEdge({
      id: `e_${source}_${sourceHandle}_${target}_${Date.now().toString(36)}`,
      source,
      target,
      sourceHandle,
      targetHandle,
    }, nodeMap)

    edges.value = [...filtered, newEdge]
    isDirty.value = true
  }

  function updateEdgeLabel(edgeId, nextLabel) {
    const idx = edges.value.findIndex(e => e.id === edgeId)
    if (idx === -1)
      return

    const nextEdges = [...edges.value]

    nextEdges[idx] = {
      ...nextEdges[idx],
      label: String(nextLabel ?? ''),
    }
    edges.value = nextEdges
    isDirty.value = true
  }

  function removeEdge(edgeId) {
    if (!edgeId)
      return

    edges.value = edges.value.filter(e => e.id !== edgeId)
    if (selectedEdgeId.value === edgeId)
      closeInspector()

    isDirty.value = true
  }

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

  function setValidationErrors(errors) {
    validationErrors.value = Array.isArray(errors) ? errors : []
  }

  function markSaved(updatedWorkflow) {
    if (updatedWorkflow && typeof updatedWorkflow === 'object') {
      workflow.value = {
        ...workflow.value,
        ...updatedWorkflow,
      }
    }
    isDirty.value = false
  }

  function setTraceHighlight(nodeId = null, edgeId = null, visitedIds = null) {
    activeTraceNodeId.value = nodeId
    activeTraceEdgeId.value = edgeId

    if (Array.isArray(visitedIds))
      visitedTraceNodeIds.value = visitedIds

    edges.value = edges.value.map(edge => {
      const isActive = edgeId !== null && edge.id === edgeId
      const handleKey = edge.sourceHandle || 'out'

      return {
        ...edge,
        animated: isActive || handleKey === 'timeout' || handleKey === 'waiting',
        style: {
          ...(edge.style || {}),
          strokeWidth: isActive ? 3.8 : 2.2,
          filter: isActive ? 'drop-shadow(0 0 6px rgba(40, 199, 111, 0.7))' : undefined,
        },
      }
    })
  }

  function clearTraceHighlight() {
    setTraceHighlight(null, null, [])
  }

  return {
    workflow,
    nodes,
    edges,
    viewport,
    selectedNodeId,
    selectedEdgeId,
    inspectorMode,
    isDirty,
    validationErrors,
    validating,
    activeTraceNodeId,
    activeTraceEdgeId,
    visitedTraceNodeIds,
    selectedNode,
    selectedEdge,
    errorsByNodeId,
    declaredSlots,
    declaredStateKeys,
    hydrateFromWorkflow,
    serializeGraph,
    selectNode,
    selectEdge,
    openSettingsInspector,
    closeInspector,
    addNode,
    updateNodePosition,
    updateNodeData,
    removeNode,
    connectNodes,
    updateEdgeLabel,
    removeEdge,
    updateWorkflowMeta,
    applyLayoutPositions,
    setValidationErrors,
    setTraceHighlight,
    clearTraceHighlight,
    markSaved,
  }
})
