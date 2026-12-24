/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable căn chỉnh tọa độ tự động trên Canvas bằng
 * thuật toán đồ thị có hướng `@dagrejs/dagre` (`useAiWorkflowAutoLayout`).
 * =====================================================================
 */
import { graphlib, layout } from '@dagrejs/dagre'
import { getNodeOutputHandles } from '../utils/aiWorkflowMeta'

const DEFAULT_NODE_WIDTH = 290
const BASE_NODE_HEIGHT = 150
const PER_HANDLE_HEIGHT = 26

function estimateNodeHeight(node) {
  const handleCount = getNodeOutputHandles(node).length

  return BASE_NODE_HEIGHT + Math.max(0, handleCount - 1) * PER_HANDLE_HEIGHT
}

export function useAiWorkflowAutoLayout() {
  /**
   * CHỨC NĂNG: Tính toán bản đồ `{ [nodeId]: { x, y } }` xếp luồng sạch sẽ từ trái sang phải (`LR`).
   */
  function computeAutoLayoutPositions(nodes = [], edges = [], direction = 'LR') {
    if (!Array.isArray(nodes) || nodes.length === 0)
      return {}

    const g = new graphlib.Graph()

    g.setDefaultEdgeLabel(() => ({}))
    g.setGraph({
      rankdir: direction,
      nodesep: 56,
      ranksep: 118,
      marginx: 48,
      marginy: 48,
    })

    const dimensions = new Map()

    for (const node of nodes) {
      const width = DEFAULT_NODE_WIDTH
      const height = estimateNodeHeight(node)

      dimensions.set(node.id, { width, height })
      g.setNode(node.id, { width, height })
    }

    for (const edge of edges) {
      if (g.hasNode(edge.source) && g.hasNode(edge.target))
        g.setEdge(edge.source, edge.target)
    }

    layout(g)

    const positionMap = {}
    for (const node of nodes) {
      const computedNode = g.node(node.id)
      const dim = dimensions.get(node.id) || { width: DEFAULT_NODE_WIDTH, height: BASE_NODE_HEIGHT }
      if (!computedNode)
        continue

      positionMap[node.id] = {
        x: Math.round(computedNode.x - dim.width / 2),
        y: Math.round(computedNode.y - dim.height / 2),
      }
    }

    return positionMap
  }

  return {
    computeAutoLayoutPositions,
  }
}
