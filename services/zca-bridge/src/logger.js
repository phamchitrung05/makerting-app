/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo logger có gắn timestamp cục bộ cho `zca-bridge`.
 * =====================================================================
 *
 * Dùng thống nhất cho `server.js`, `ZaloSessionManager` và `WebhookClient`
 * để mọi dòng log trong `storage/logs/zca-bridge.log` đều kèm thời gian
 * chính xác (`YYYY-MM-DD HH:mm:ss.SSS`), thuận tiện đối soát sự cố.
 * =====================================================================
 */

/**
 * CHỨC NĂNG: Định dạng thời gian hiện tại theo chuẩn `YYYY-MM-DD HH:mm:ss.SSS`.
 * INPUT: date (Date). OUTPUT: string.
 */
export function formatLogTimestamp(date = new Date()) {
  const pad2 = n => String(n).padStart(2, '0')
  const pad3 = n => String(n).padStart(3, '0')

  return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())} `
    + `${pad2(date.getHours())}:${pad2(date.getMinutes())}:${pad2(date.getSeconds())}.${pad3(date.getMilliseconds())}`
}

/**
 * CHỨC NĂNG: Khởi tạo wrapper logger có gắn timestamp cho `info`, `warn`, `error`, `log`.
 * INPUT: sink (Console-like object). OUTPUT: { info, warn, error, log }.
 */
export function createBridgeLogger(sink = console) {
  const emit = (method, ...args) => {
    const prefix = `[${formatLogTimestamp()}]`
    const fn = typeof sink[method] === 'function' ? sink[method].bind(sink) : sink.log.bind(sink)
    fn(prefix, ...args)
  }

  return {
    log: (...args) => emit('log', ...args),
    info: (...args) => emit('info', ...args),
    warn: (...args) => emit('warn', ...args),
    error: (...args) => emit('error', ...args),
  }
}
