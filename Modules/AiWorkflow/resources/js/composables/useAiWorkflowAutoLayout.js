/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable căn chỉnh tọa độ tự động trên Canvas bằng
 * thuật toán đồ thị có hướng `@dagrejs/dagre` (`useAiWorkflowAutoLayout`).
 * CÁC HÀM/METHOD TRONG FILE: estimateNodeHeight, useAiWorkflowAutoLayout,
 * computeAutoLayoutPositions.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): graph, hướng và catalog → tọa độ node.
 * =====================================================================
 */
import { graphlib, layout } from '@dagrejs/dagre'
import { getNodeOutputHandles } from '../utils/aiWorkflowMeta'

const DEFAULT_NODE_WIDTH = 290
const BASE_NODE_HEIGHT = 150
const PER_HANDLE_HEIGHT = 26

/** INPUT: node và catalog. OUTPUT: chiều cao đủ chứa các cổng đang hiển thị. */
function estimateNodeHeight(node, catalogNodes = []) {
  const handleCount = getNodeOutputHandles(node, catalogNodes).length

  return BASE_NODE_HEIGHT + Math.max(0, handleCount - 1) * PER_HANDLE_HEIGHT
}

/** INPUT: không có. OUTPUT: hàm tính bố cục thuần, không sửa graph đầu vào. */
export function useAiWorkflowAutoLayout() {
  /**
   * CHỨC NĂNG: Tính toán bản đồ `{ [nodeId]: { x, y } }` xếp luồng sạch sẽ từ trái sang phải (`LR`).
   * INPUT: nodes, edges, direction, catalogNodes. OUTPUT: tọa độ theo ID, tính cả cổng plugin.
   */
  function computeAutoLayoutPositions(nodes = [], edges = [], direction = 'LR', catalogNodes = []) {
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
      const height = estimateNodeHeight(node, catalogNodes)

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
