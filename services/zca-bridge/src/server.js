/**
 * =====================================================================
 * CHỨC NĂNG FILE: HTTP Server nội bộ của `zca-bridge` giao tiếp 2 chiều
 * giữa `Modules/OmniInbox` (Laravel) và `ZaloSessionManager` (`zca-js`).
 * =====================================================================
 *
 * Toàn bộ endpoints `/sessions/*` được bảo vệ bởi header `X-Bridge-Secret`
 * (so sánh hằng thời gian `crypto.timingSafeEqual`). Endpoint `/health` mở
 * nội bộ để PM2 / Supervisor / Laravel kiểm tra sức khỏe tiến trình.
 *
 * CÁC HÀM EXPORT TRONG FILE:
 * - createBridgeApp(deps): khởi tạo Express app (dùng chung cho server thật và test).
 * - startServer(): đọc cấu hình và lắng nghe cổng HTTP cấu hình.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : REST requests từ `ZaloPersonalBridgeClient` của Laravel.
 * - OUTPUT: JSON response chuẩn hóa `{ ok, ... }`.
 * =====================================================================
 */
import crypto from 'node:crypto'
import { fileURLToPath } from 'node:url'
import express from 'express'
import { loadConfig } from './config.js'
import { createBridgeLogger } from './logger.js'
import { ChannelSendRateLimiter } from './rateLimiter.js'
import { BridgeError, ZaloSessionManager } from './sessionManager.js'
import { WebhookClient } from './webhookClient.js'

/**
 * CHỨC NĂNG: So sánh 2 chuỗi bí mật an toàn theo thời gian hằng (`timingSafeEqual`).
 * INPUT: provided (string), expected (string). OUTPUT: boolean.
 */
function safeSecretEquals(provided, expected) {
  if (!expected)
    return false

  const a = Buffer.from(String(provided || ''), 'utf8')
  const b = Buffer.from(String(expected), 'utf8')
  if (a.length !== b.length)
    return false

  return crypto.timingSafeEqual(a, b)
}

/**
 * CHỨC NĂNG: Dựng ứng dụng Express với middleware bảo mật và toàn bộ routes `/sessions/*`.
 * INPUT: deps ({ config?, sessionManager? }).
 * OUTPUT: { app: Express, sessionManager: ZaloSessionManager, config: Object }.
 */
export function createBridgeApp(deps = {}) {
  const config = deps.config || loadConfig()
  const logger = deps.logger || createBridgeLogger()
  const rateLimiter = deps.rateLimiter || new ChannelSendRateLimiter({
    minDelayMs: config.sendMinDelayMs,
    maxJitterMs: config.sendMaxJitterMs,
  })
  const webhookClient = deps.webhookClient || new WebhookClient({
    laravelBaseUrl: config.laravelBaseUrl,
    hmacSecret: config.webhookHmacSecret,
    timeoutMs: config.webhookTimeoutMs,
    logger,
  })
  const sessionManager = deps.sessionManager || new ZaloSessionManager({
    config,
    webhookClient,
    rateLimiter,
    logger,
  })

  const app = express()
  app.disable('x-powered-by')
  app.use(express.json({ limit: '5mb' }))

  app.get('/health', (_req, res) => {
    const summary = sessionManager.listSummary()
    res.json({
      ok: true,
      service: 'omni-inbox-zca-bridge',
      ...summary,
    })
  })

  /**
   * Middleware xác thực khóa bí mật nội bộ cho mọi route quản lý phiên Zalo.
   */
  app.use('/sessions', (req, res, next) => {
    if (!config.bridgeSecret) {
      res.status(503).json({
        ok: false,
        error: 'bridge_secret_not_configured',
        message: 'BRIDGE_SECRET chưa được cấu hình trên zca-bridge.',
      })
      return
    }

    const headerSecret = req.header('X-Bridge-Secret') || ''
    if (!safeSecretEquals(headerSecret, config.bridgeSecret)) {
      res.status(401).json({
        ok: false,
        error: 'unauthorized',
        message: 'X-Bridge-Secret không hợp lệ.',
      })
      return
    }

    next()
  })

  app.post('/sessions/:code/qr', async (req, res, next) => {
    try {
      const result = await sessionManager.startQrLogin(req.params.code, {
        userAgent: req.body?.user_agent,
        webhookUrl: req.body?.webhook_url,
        webhookSecret: req.body?.webhook_secret,
      })
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.get('/sessions/:code/status', (req, res, next) => {
    try {
      const consume = req.query.consume_credentials === '1' || req.query.consume_credentials === 'true'
      const status = sessionManager.getSessionStatus(req.params.code, { consumeCredentials: consume })
      res.json({ ok: true, ...status })
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/restore', async (req, res, next) => {
    try {
      const result = await sessionManager.restoreSession(
        req.params.code,
        req.body?.credentials || req.body,
        {
          webhookUrl: req.body?.webhook_url,
          webhookSecret: req.body?.webhook_secret,
        },
      )
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/disconnect', (req, res, next) => {
    try {
      const result = sessionManager.disconnectSession(req.params.code)
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/send', async (req, res, next) => {
    try {
      const result = await sessionManager.sendMessage(req.params.code, req.body || {})
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/typing', async (req, res, next) => {
    try {
      const result = await sessionManager.sendTyping(req.params.code, req.body || {})
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/find-user', async (req, res, next) => {
    try {
      const result = await sessionManager.findUser(req.params.code, req.body?.phone)
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/profile', async (req, res, next) => {
    try {
      const result = await sessionManager.getProfile(req.params.code, req.body || {})
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/group-members', async (req, res, next) => {
    try {
      const result = await sessionManager.getGroupMembers(req.params.code, req.body?.group_id)
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.post('/sessions/:code/sticker-detail', async (req, res, next) => {
    try {
      const result = await sessionManager.getStickerDetail(req.params.code, req.body?.sticker_id)
      res.json(result)
    } catch (err) {
      next(err)
    }
  })

  app.use((err, _req, res, _next) => {
    if (err instanceof BridgeError) {
      res.status(err.statusCode).json({
        ok: false,
        error: err.errorCode,
        message: err.message,
      })
      return
    }

    res.status(500).json({
      ok: false,
      error: 'internal_bridge_error',
      message: err?.message || 'Lỗi nội bộ tại zca-bridge.',
    })
  })

  return { app, sessionManager, config, logger }
}

/**
 * CHỨC NĂNG: Khởi động HTTP Server và gắn hook tắt phiên an toàn khi nhận tín hiệu dừng.
 * INPUT: không. OUTPUT: http.Server.
 */
export function startServer() {
  const { app, sessionManager, config, logger } = createBridgeApp()

  if (!config.bridgeSecret) {
    logger.warn('[zca-bridge] CẢNH BÁO: BRIDGE_SECRET đang trống. Mọi route /sessions/* sẽ trả 503 cho tới khi cấu hình .env.')
  }

  const server = app.listen(config.port, config.host, () => {
    logger.info(`[zca-bridge] Đang lắng nghe tại http://${config.host}:${config.port} (Laravel: ${config.laravelBaseUrl})`)
  })

  const shutdown = () => {
    logger.info('[zca-bridge] Đang dừng toàn bộ phiên Zalo và đóng server...')
    sessionManager.shutdownAll()
    server.close(() => process.exit(0))
  }

  process.on('SIGINT', shutdown)
  process.on('SIGTERM', shutdown)

  return server
}

const isDirectEntry = process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]
if (isDirectEntry)
  startServer()
