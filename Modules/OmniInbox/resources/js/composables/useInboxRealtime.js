/**
 * =====================================================================
 * CHỨC NĂNG FILE: Composable kết nối WebSocket real-time tới Laravel Reverb
 * qua `laravel-echo` + `pusher-js`, xác thực bằng Sanctum Bearer token.
 * =====================================================================
 *
 * Lắng nghe Private Channel `omni-inbox.inbox` cho 5 sự kiện chuẩn:
 * - `.inbox.message.inbound`
 * - `.inbox.message.outbound`
 * - `.inbox.conversation.escalated`
 * - `.inbox.conversation.updated`
 * - `.inbox.conversation.typing`
 *
 * Tự động đọc `accessToken` cookie qua `authorizer` tùy biến, theo dõi trạng
 * thái kết nối (`connected` / `disconnected`) và gọi `onReconnect` để đồng bộ
 * lại dữ liệu nếu mạng từng bị gián đoạn.
 * =====================================================================
 */
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { computed, onBeforeUnmount, ref } from 'vue'

const REALTIME_EVENTS = [
  '.inbox.message.inbound',
  '.inbox.message.outbound',
  '.inbox.conversation.escalated',
  '.inbox.conversation.updated',
  '.inbox.conversation.typing',
]

/**
 * CHỨC NĂNG: Đọc cấu hình Reverb từ biến môi trường Vite với fallback theo `window.location`.
 * INPUT: không. OUTPUT: { key, host, port, scheme, forceTLS }.
 */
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

/**
 * CHỨC NĂNG: Tạo và quản lý phiên Laravel Echo cho màn hình Live Chat OmniInbox.
 * INPUT: { onEvent?: (payload: Object) => void, onReconnect?: () => void }.
 * OUTPUT: { connectionState, isConnected, isConfigured, connect, disconnect }.
 */
export function useInboxRealtime({ onEvent, onReconnect } = {}) {
  const cfg = resolveReverbConfig()
  const isConfigured = Boolean(cfg.key)
  const connectionState = ref(isConfigured ? 'idle' : 'disabled')
  const isConnected = computed(() => connectionState.value === 'connected')

  let echoInstance = null
  let hasConnectedOnce = false

  function connect() {
    if (!isConfigured || echoInstance || typeof window === 'undefined')
      return

    window.Pusher = Pusher
    connectionState.value = 'connecting'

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
              callback(err instanceof Error ? err : new Error('Broadcast auth network error'), null)
            }
          })()
        },
      }),
    })

    const pusherConnection = echoInstance.connector?.pusher?.connection
    if (pusherConnection) {
      pusherConnection.bind('state_change', ({ current }) => {
        connectionState.value = current || 'disconnected'
        if (current === 'connected') {
          if (hasConnectedOnce)
            onReconnect?.()
          hasConnectedOnce = true
        }
      })
    }

    const privateChannel = echoInstance.private('omni-inbox.inbox')

    REALTIME_EVENTS.forEach(eventName => {
      privateChannel.listen(eventName, payload => {
        onEvent?.(payload)
      })
    })
  }

  function disconnect() {
    if (!echoInstance)
      return

    try {
      echoInstance.leave('omni-inbox.inbox')
      echoInstance.disconnect()
    } catch {
      // Bỏ qua lỗi khi đóng socket lúc unmount
    } finally {
      echoInstance = null
      connectionState.value = isConfigured ? 'disconnected' : 'disabled'
    }
  }

  onBeforeUnmount(() => {
    disconnect()
  })

  return {
    connectionState,
    isConnected,
    isConfigured,
    connect,
    disconnect,
  }
}
