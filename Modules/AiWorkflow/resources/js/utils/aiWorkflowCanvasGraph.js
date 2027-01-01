/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hàm thuần chuẩn hóa graph, cổng nối và biến Canvas.
 * CÁC HÀM/METHOD TRONG FILE: resolveHandleColor, decorateAiWorkflowEdge,
 * hydrateAiWorkflowGraph, serializeAiWorkflowGraph, getAiWorkflowDeclaredSlots,
 * getAiWorkflowDeclaredStateKeys, highlightAiWorkflowEdges.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Node/edge/catalog → graph, màu, danh sách biến.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { MarkerType } from '@vue-flow/core'
import { getNodeOutputHandles, getWorkflowHandleMeta } from './aiWorkflowMeta'

/** INPUT: cổng/node/catalog. OUTPUT: màu theme dùng cho dây nối. */
function resolveHandleColor(handleKey, sourceNode, catalogNodes) {
  const handles = sourceNode ? getNodeOutputHandles(sourceNode, catalogNodes) : []
  const matched = handles.find(h => h.key === handleKey)
  const colorName = matched?.color || getWorkflowHandleMeta(handleKey).color

  return `rgb(var(--v-theme-${colorName}))`
}

/** INPUT: dây, node map và catalog. OUTPUT: cấu hình VueFlow gồm nhãn/màu/mũi tên. */
export function decorateAiWorkflowEdge(rawEdge, nodeMap, catalogNodes = []) {
  const sourceNode = nodeMap.get(rawEdge.source)
  const handleKey = rawEdge.sourceHandle || 'out'
  const stroke = resolveHandleColor(handleKey, sourceNode, catalogNodes)

  const defaultLabel = rawEdge.label !== undefined
    ? rawEdge.label
    : (getNodeOutputHandles(sourceNode, catalogNodes).find(h => h.key === handleKey)?.label || '')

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

/** INPUT: workflow API và catalog. OUTPUT: graph đã chuẩn hóa, không sửa payload. */
export function hydrateAiWorkflowGraph(wf, catalogNodes = []) {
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

  const edges = rawEdges
    .filter(e => e && nodeMap.has(String(e.source)) && nodeMap.has(String(e.target)))
    .map(e => decorateAiWorkflowEdge(e, nodeMap, catalogNodes))

  const viewport = rawGraph.viewport && typeof rawGraph.viewport === 'object'
    ? {
      x: Number(rawGraph.viewport.x ?? 40),
      y: Number(rawGraph.viewport.y ?? 40),
      zoom: Number(rawGraph.viewport.zoom ?? 0.92),
    }
    : { x: 40, y: 40, zoom: 0.92 }


  return { nodes: hydratedNodes, edges, viewport }
}

/** INPUT: graph và viewport hiện tại. OUTPUT: JSON sạch để lưu/kiểm định. */
export function serializeAiWorkflowGraph(nodes, edges, viewport, currentViewport = null) {
  const cleanViewport = currentViewport && typeof currentViewport === 'object'
    ? {
      x: Math.round(Number(currentViewport.x ?? viewport.x)),
      y: Math.round(Number(currentViewport.y ?? viewport.y)),
      zoom: Number(Number(currentViewport.zoom ?? viewport.zoom).toFixed(2)),
    }
    : viewport

  const cleanNodes = nodes.map(n => ({
    id: n.id,
    type: n.type,
    position: {
      x: Math.round(Number(n.position?.x ?? 0)),
      y: Math.round(Number(n.position?.y ?? 0)),
    },
    data: JSON.parse(JSON.stringify(n.data || {})),
  }))

  const cleanEdges = edges.map(e => ({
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

/** INPUT: nodes. OUTPUT: slots khai báo duy nhất theo tên. */
export function getAiWorkflowDeclaredSlots(nodes) {
  const found = new Map()
  for (const node of nodes) {
    if (node?.type !== 'collect_brief' || !Array.isArray(node.data?.slots))
      continue

    for (const slot of node.data.slots) {
      const key = String(slot?.key || '').trim()
      if (key && !found.has(key))
        found.set(key, { key, label: slot.label || key, type: slot.type || 'string' })
    }
  }

  return Array.from(found.values())
}

/** INPUT: nodes. OUTPUT: biến kết quả của PHP/AI Tool và Agent; thêm _first khi bật. */
export function getAiWorkflowDeclaredStateKeys(nodes) {
  const keys = new Set()
  for (const node of nodes) {
    if (['tool_action', 'ai_tool_action', 'agent_step'].includes(node?.type) && node.data?.output_key) {
      const outKey = String(node.data.output_key).trim()
      if (outKey) {
        if (['tool_action', 'ai_tool_action'].includes(node.type) && node.data?.extract_first_item === true)
          keys.add(`${outKey}_first`)

        keys.add(outKey)
      }
    }
  }

  return Array.from(keys)
}

/** INPUT: edges và ID đang trace. OUTPUT: bản sao trạng thái sáng/độ dày dây nối. */
export function highlightAiWorkflowEdges(edges, edgeId) {
  return edges.map(edge => {
    const isActive = edgeId !== null && edge.id === edgeId
    const handleKey = edge.sourceHandle || 'out'

    return {
      ...edge,
      animated: isActive || handleKey === 'timeout' || handleKey === 'waiting',
      style: {
        ...(edge.style || {}),
        strokeWidth: isActive ? 3.8 : 2.2,
        filter: isActive ? 'drop-shadow(0 0 6px rgba(var(--v-theme-success), 0.7))' : undefined,
      },
    }
  })
}
