/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable theo dõi Live Trace bước chạy trên Canvas
 * (`useAiWorkflowLiveTrace.js`).
 * =====================================================================
 *
 * Kết hợp 2 nguồn:
 * 1. Laravel Reverb Private Channel `ai-workflow.workflow.{workflowId}`
 *    (event `.workflow.run.step`, tự bỏ qua nếu chưa cấu hình Reverb).
 * 2. Hàm `playSteps(steps, onFocusNode)` phát lại tuần tự từng bước từ
 *    response Sandbox API hoặc khi bấm **Replay trên Canvas** ở màn hình Runs.
 * =====================================================================
 */
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { onBeforeUnmount, shallowRef } from 'vue'
import { useAiWorkflowCanvasStore } from '../stores/aiWorkflowCanvas'

function resolveReverbConfig() {
  const runtime = typeof window !== 'undefined' && window.__REVERB_CONFIG__ ? window.__REVERB_CONFIG__ : {}
  const key = String(runtime.key || import.meta.env.VITE_REVERB_APP_KEY || '').trim()
  const isHttps = typeof window !== 'undefined' && window.location.protocol === 'https:'
  const scheme = String(runtime.scheme || import.meta.env.VITE_REVERB_SCHEME || (isHttps ? 'https' : 'http')).trim()
  const host = String(runtime.host || import.meta.env.VITE_REVERB_HOST || (typeof window !== 'undefined' ? window.location.hostname : 'localhost')).trim()
  const defaultPort = scheme === 'https' ? 443 : 80
  const port = Number(runtime.port || import.meta.env.VITE_REVERB_PORT || defaultPort)

  return {
    key,
    host,
    port,
    scheme,
    forceTLS: scheme === 'https',
  }
}

export function useAiWorkflowLiveTrace() {
  const canvasStore = useAiWorkflowCanvasStore()
  const isReplaying = shallowRef(false)
  const isConnected = shallowRef(false)

  let echoInstance = null
  let subscribedChannelName = null
  let replayTimers = []

  function clearReplayTimers() {
    for (const timer of replayTimers)
      clearTimeout(timer)

    replayTimers = []
    isReplaying.value = false
  }

  function resolveEdgeIdForStep(step) {
    if (!step?.node_id || !step?.edge_handle_taken)
      return null

    const matched = canvasStore.edges.find(
      edge => edge.source === step.node_id && (edge.sourceHandle || 'out') === step.edge_handle_taken,
    )

    return matched?.id || null
  }

  /**
   * CHỨC NĂNG: Phát lại hiệu ứng đèn sáng tuần tự đi qua từng Node & dây nối.
   */
  function playSteps(steps = [], { stepDelayMs = 620, onStepFocus = null } = {}) {
    clearReplayTimers()

    if (!Array.isArray(steps) || steps.length === 0)
      return

    isReplaying.value = true

    const visited = []

    steps.forEach((step, idx) => {
      const timer = setTimeout(() => {
        const nodeId = step?.node_id || null
        if (nodeId && !visited.includes(nodeId))
          visited.push(nodeId)

        const edgeId = resolveEdgeIdForStep(step)

        canvasStore.setTraceHighlight(nodeId, edgeId, [...visited])

        if (typeof onStepFocus === 'function' && nodeId)
          onStepFocus(nodeId)

        if (idx === steps.length - 1)
          isReplaying.value = false
      }, idx * stepDelayMs)

      replayTimers.push(timer)
    })
  }

  function stopTrace() {
    clearReplayTimers()
    canvasStore.clearTraceHighlight()
  }

  function disconnect() {
    if (!echoInstance)
      return

    try {
      if (subscribedChannelName)
        echoInstance.leave(subscribedChannelName)

      echoInstance.disconnect()
    } catch {
      // Bỏ qua lỗi khi đóng socket.
    }

    echoInstance = null
    subscribedChannelName = null
    isConnected.value = false
  }

  /**
   * CHỨC NĂNG: Đăng ký lắng nghe Private Channel của quy trình trên Reverb (tùy chọn).
   */
  function connect(workflowId, onLiveStep = null) {
    const cfg = resolveReverbConfig()
    if (!cfg.key || !workflowId || typeof window === 'undefined')
      return

    disconnect()
    window.Pusher = Pusher

    try {
      echoInstance = new Echo({
        broadcaster: 'reverb',
        key: cfg.key,
        wsHost: cfg.host,
        wsPort: cfg.port,
        wssPort: cfg.port,
        forceTLS: cfg.forceTLS,
        enabledTransports: ['ws', 'wss'],
        authorizer: channel => ({
          authorize: (socketId, callback) => {
            const token = useCookie('accessToken').value

            /* eslint-disable camelcase -- Laravel broadcasting auth payload */
            const body = JSON.stringify({
              socket_id: socketId,
              channel_name: channel.name,
            })
            /* eslint-enable camelcase */

            ;(async () => {
              try {
                const res = await fetch('/api/broadcasting/auth', {
                  method: 'POST',
                  headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    ...(token ? { Authorization: `Bearer ${token}` } : {}),
                  },
                  body,
                })

                const data = await res.json().catch(() => ({}))
                if (!res.ok) {
                  callback(new Error(data?.message || `Broadcast auth failed (${res.status})`), null)

                  return
                }

                callback(null, data)
              } catch (err) {
                callback(err instanceof Error ? err : new Error('Broadcast auth error'), null)
              }
            })()
          },
        }),
      })

      subscribedChannelName = `ai-workflow.workflow.${workflowId}`

      const channel = echoInstance.private(subscribedChannelName)

      channel.listen('.workflow.run.step', payload => {
        if (payload?.node_id) {
          const edgeId = resolveEdgeIdForStep(payload)

          canvasStore.setTraceHighlight(payload.node_id, edgeId)
        }

        if (typeof onLiveStep === 'function')
          onLiveStep(payload)
      })

      isConnected.value = true
    } catch {
      disconnect()
    }
  }

  onBeforeUnmount(() => {
    clearReplayTimers()
    disconnect()
  })

  return {
    isReplaying,
    isConnected,
    playSteps,
    stopTrace,
    connect,
    disconnect,
  }
}
