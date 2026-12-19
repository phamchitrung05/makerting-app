/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tự động cho toàn bộ M1 (`services/zca-bridge`).
 * =====================================================================
 *
 * Bao phủ:
 * - Ký HMAC Webhook & chuẩn hóa tin nhắn User / Group / Image / Sticker.
 * - Bộ giới hạn tốc độ gửi `ChannelSendRateLimiter` (FIFO + delay).
 * - Toàn bộ HTTP API của `createBridgeApp()`: auth `X-Bridge-Secret`,
 *   vòng đời `loginQR` + bàn giao `credentials` 1 lần, đẩy Webhook HMAC khi có
 *   tin nhắn nhóm, `send`, `typing`, `find-user`, `restore`, `disconnect`.
 * =====================================================================
 */
import assert from 'node:assert/strict'
import { EventEmitter } from 'node:events'
import test from 'node:test'
import { LoginQRCallbackEventType, ThreadType } from 'zca-js'
import { loadConfig } from '../src/config.js'
import { createBridgeLogger } from '../src/logger.js'
import { ChannelSendRateLimiter } from '../src/rateLimiter.js'
import { createBridgeApp } from '../src/server.js'
import { ZaloSessionManager } from '../src/sessionManager.js'
import {
  WebhookClient,
  normalizeMessageEvent,
  normalizeTypingEvent,
  sanitizePhoneNumber,
  signWebhookPayload,
} from '../src/webhookClient.js'

/**
 * Tạo đối tượng `api` giả lập đầy đủ giao diện `zca-js` để test không cần quét QR thật.
 */
function createFakeZaloApi({ ownId = '999000111', displayName = 'Trợ lý Malibu', groupName = 'Đơn In Chị Lan' } = {}) {
  const listener = new EventEmitter()
  listener.started = false
  listener.stopped = false
  listener.start = opts => {
    listener.started = true
    listener.startOpts = opts
  }
  listener.stop = () => {
    listener.stopped = true
  }

  const calls = {
    sendMessage: [],
    sendTypingEvent: [],
    findUser: [],
    getGroupInfo: [],
    getUserInfo: [],
  }

  const api = {
    listener,
    calls,
    getOwnId: () => ownId,
    fetchAccountInfo: async () => ({
      profile: {
        displayName,
        avatar: 'https://cdn.example.test/bot-avatar.png',
      },
    }),
    getGroupInfo: async groupId => {
      calls.getGroupInfo.push(groupId)
      return {
        gridInfoMap: {
          [groupId]: {
            name: groupName,
            fullAvt: 'https://cdn.example.test/group-avatar.png',
            creatorId: 'u_owner_1',
            memVerList: ['u_owner_1_0', 'u_cus_1_0', `${ownId}_0`],
            totalMember: 3,
          },
        },
      }
    },
    getGroupMembersInfo: async ids => {
      const list = Array.isArray(ids) ? ids : [ids]
      const profiles = {}
      for (const rawId of list) {
        const uid = String(rawId).replace(/_0$/, '')
        if (uid === 'u_owner_1') {
          profiles[uid] = { id: uid, displayName: 'Chủ Shop', avatar: 'https://cdn.example.test/owner-avatar.png' }
        } else if (uid === ownId) {
          profiles[uid] = { id: uid, displayName, avatar: 'https://cdn.example.test/bot-avatar.png' }
        } else {
          profiles[uid] = { id: uid, displayName: 'Chị Lan', avatar: 'https://cdn.example.test/lan-avatar.png' }
        }
      }

      return { profiles, unchangeds_profile: [] }
    },
    getUserInfo: async userId => {
      calls.getUserInfo.push(userId)
      return {
        changed_profiles: {
          [String(userId)]: {
            displayName: 'Chị Lan',
            avatar: 'https://cdn.example.test/lan-avatar.png',
          },
        },
      }
    },
    sendMessage: async (messageContent, threadId, threadType) => {
      calls.sendMessage.push({ messageContent, threadId, threadType })
      return {
        message: { msgId: 778899 },
        attachment: [],
      }
    },
    sendTypingEvent: async (threadId, threadType) => {
      calls.sendTypingEvent.push({ threadId, threadType })
      return { status: 0 }
    },
    findUser: async phoneNumber => {
      calls.findUser.push(phoneNumber)
      return {
        uid: '888777666',
        display_name: 'Chị Lan',
        avatar: 'https://cdn.example.test/lan.png',
      }
    },
    getStickersDetail: async ids => {
      const list = Array.isArray(ids) ? ids : [ids]
      return list.map(id => ({
        id: Number(id),
        cateId: 10,
        type: 7,
        text: 'Vỗ tay',
        stickerUrl: `https://zalo-api.test/sticker/${id}.png`,
        stickerWebpUrl: `https://zalo-api.test/sticker/${id}.webp`,
        stickerSpriteUrl: `https://zalo-api.test/sticker/${id}_sprite.png`,
        totalFrames: 12,
        duration: 1200,
      }))
    },
  }

  return api
}

test('normalizeMessageEvent chuẩn hóa chính xác tin nhắn Group, Image và Sticker', () => {
  const groupMsg = {
    type: ThreadType.Group,
    threadId: 'g_123456',
    isSelf: false,
    data: {
      msgId: 'm_1001',
      msgType: 'webchat',
      uidFrom: 'u_owner_1',
      idTo: 'g_123456',
      dName: 'Anh Trung',
      ts: '1733830000000',
      content: 'Đơn này giảm 5% cho chị Lan nhé em',
      mentions: [{ uid: '999000111', pos: 0, len: 7, type: 0 }],
    },
  }

  const normalized = normalizeMessageEvent(groupMsg, { threadName: 'Nhóm Đơn Túi Giấy' })
  assert.equal(normalized.event_type, 'message')
  assert.equal(normalized.thread_type, 'group')
  assert.equal(normalized.thread_id, 'g_123456')
  assert.equal(normalized.thread_name, 'Nhóm Đơn Túi Giấy')
  assert.equal(normalized.sender_uid, 'u_owner_1')
  assert.equal(normalized.sender_name, 'Anh Trung')
  assert.equal(normalized.message_type, 'text')
  assert.equal(normalized.content, 'Đơn này giảm 5% cho chị Lan nhé em')
  assert.equal(normalized.mentions.length, 1)

  const photoMsg = {
    type: ThreadType.User,
    threadId: 'u_cus_2',
    isSelf: false,
    data: {
      msgId: 'm_1002',
      msgType: 'chat.photo',
      uidFrom: 'u_cus_2',
      dName: 'Chị Hoa',
      ts: '1733830005000',
      content: {
        href: 'https://cdn.zalo.test/photo.jpg',
        thumb: 'https://cdn.zalo.test/thumb.jpg',
        description: 'Mẫu túi chị muốn in',
      },
    },
  }
  const normalizedPhoto = normalizeMessageEvent(photoMsg)
  assert.equal(normalizedPhoto.thread_type, 'user')
  assert.equal(normalizedPhoto.message_type, 'image')
  assert.equal(normalizedPhoto.content, 'Mẫu túi chị muốn in')
  assert.equal(normalizedPhoto.attachments.length, 1)
  assert.equal(normalizedPhoto.attachments[0].url, 'https://cdn.zalo.test/photo.jpg')
})

test('ChannelSendRateLimiter giữ đúng thứ tự FIFO và áp dụng khoảng nghỉ tối thiểu', async () => {
  const slept = []
  let now = 1000
  const limiter = new ChannelSendRateLimiter({
    minDelayMs: 1500,
    maxJitterMs: 500,
    nowFn: () => now,
    randomFn: () => 0.5, // jitter = 250ms -> requiredGap = 1750ms
    sleepFn: async ms => {
      slept.push(ms)
      now += ms
    },
  })

  const order = []
  await Promise.all([
    limiter.enqueue('chan-a', async () => {
      order.push(1)
      now += 100
    }),
    limiter.enqueue('chan-a', async () => {
      order.push(2)
    }),
  ])

  assert.deepEqual(order, [1, 2])
  assert.equal(slept.length, 1)
  assert.equal(slept[0], 1750)
})

test('HTTP Bridge API: auth, QR login, bàn giao credentials 1 lần, webhook HMAC, send/typing/findUser/restore/disconnect', async () => {
  const config = loadConfig({
    HOST: '127.0.0.1',
    PORT: '0',
    BRIDGE_SECRET: 'super-secret-bridge-key',
    WEBHOOK_HMAC_SECRET: 'super-secret-hmac-key',
    LARAVEL_BASE_URL: 'http://laravel.test',
    SEND_MIN_DELAY_MS: '0',
    SEND_MAX_JITTER_MS: '0',
  })

  const webhookDeliveries = []
  const webhookClient = new WebhookClient({
    laravelBaseUrl: config.laravelBaseUrl,
    hmacSecret: config.webhookHmacSecret,
    fetchFn: async (url, init) => {
      webhookDeliveries.push({ url, headers: init.headers, body: init.body })
      return new Response(JSON.stringify({ status: 'EVENT_RECEIVED' }), { status: 200 })
    },
  })

  let fakeApi = createFakeZaloApi()
  let triggerQrComplete = null
  let qrCallbackRef = null

  const sessionManager = new ZaloSessionManager({
    config,
    webhookClient,
    rateLimiter: new ChannelSendRateLimiter({ minDelayMs: 0, maxJitterMs: 0 }),
    createZaloClient: () => ({
      loginQR: (_opts, cb) => {
        qrCallbackRef = cb
        queueMicrotask(() => {
          cb({
            type: LoginQRCallbackEventType.QRCodeGenerated,
            data: { code: 'QR_CODE_1', image: 'iVBORw0KGgoAAAANSUhEUg==', token: 'tok_1' },
            actions: { abort: () => {}, retry: () => {}, saveToFile: async () => {} },
          })
        })

        return new Promise(resolve => {
          triggerQrComplete = () => resolve(fakeApi)
        })
      },
      login: async creds => {
        assert.equal(creds.imei, 'imei-xyz')
        fakeApi = createFakeZaloApi({ ownId: '999000222', displayName: 'Trợ lý Restored' })
        return fakeApi
      },
    }),
  })

  const { app } = createBridgeApp({ config, sessionManager })
  const server = await new Promise(resolve => {
    const s = app.listen(0, '127.0.0.1', () => resolve(s))
  })

  try {
    const { port } = server.address()
    const base = `http://127.0.0.1:${port}`
    const authHeaders = {
      'Content-Type': 'application/json',
      'X-Bridge-Secret': config.bridgeSecret,
    }

    // 1. Health check mở nội bộ
    const healthRes = await fetch(`${base}/health`)
    assert.equal(healthRes.status, 200)
    const healthJson = await healthRes.json()
    assert.equal(healthJson.ok, true)
    assert.equal(healthJson.active_sessions, 0)

    // 2. Sai X-Bridge-Secret bị chặn 401
    const unauthRes = await fetch(`${base}/sessions/zalo-bot-1/status`, {
      headers: { 'X-Bridge-Secret': 'wrong-key' },
    })
    assert.equal(unauthRes.status, 401)

    // 3. Khởi tạo QR login -> trả ngay qr_base64 Data URL
    const qrRes = await fetch(`${base}/sessions/zalo-bot-1/qr`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({}),
    })
    assert.equal(qrRes.status, 200)
    const qrJson = await qrRes.json()
    assert.equal(qrJson.ok, true)
    assert.equal(qrJson.state, 'qr_pending')
    assert.equal(qrJson.qr_base64, 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUg==')

    // 4. Giả lập người dùng quét QR và xác nhận trên điện thoại
    qrCallbackRef({
      type: LoginQRCallbackEventType.QRCodeScanned,
      data: { display_name: 'Trợ lý Malibu', avatar: 'https://cdn.example.test/av.png' },
      actions: { abort: () => {}, retry: () => {} },
    })
    qrCallbackRef({
      type: LoginQRCallbackEventType.GotLoginInfo,
      data: {
        cookie: [{ key: 'zpw_sek', value: 'secret_cookie' }],
        imei: 'imei-xyz',
        userAgent: 'TestAgent/1.0',
      },
      actions: null,
    })
    triggerQrComplete()
    await new Promise(resolve => setTimeout(resolve, 20))

    // 5. Poll status với consume_credentials=1 nhận credentials đúng 1 lần
    const st1 = await (await fetch(`${base}/sessions/zalo-bot-1/status?consume_credentials=1`, { headers: authHeaders })).json()
    assert.equal(st1.state, 'connected')
    assert.equal(st1.own_uid, '999000111')
    assert.equal(st1.credentials.imei, 'imei-xyz')
    assert.equal(fakeApi.listener.started, true)

    const st2 = await (await fetch(`${base}/sessions/zalo-bot-1/status?consume_credentials=1`, { headers: authHeaders })).json()
    assert.equal(st2.credentials, undefined)

    // 6. Listener nhận tin nhắn Group -> đẩy Webhook có chữ ký HMAC-SHA256 hợp lệ về Laravel
    fakeApi.listener.emit('message', {
      type: ThreadType.Group,
      threadId: 'g_888999',
      isSelf: false,
      data: {
        msgId: 'msg_grp_1',
        msgType: 'webchat',
        uidFrom: 'u_cus_1',
        idTo: 'g_888999',
        dName: 'Chị Lan',
        ts: '1733830010000',
        content: 'Shop báo giá giúp chị nhé',
      },
    })
    await new Promise(resolve => setTimeout(resolve, 20))

    assert.equal(webhookDeliveries.length, 1)
    assert.equal(webhookDeliveries[0].url, 'http://laravel.test/api/v1/webhooks/omni-inbox/zalo_personal/zalo-bot-1')
    assert.equal(
      webhookDeliveries[0].headers['X-Zca-Bridge-Signature'],
      signWebhookPayload(webhookDeliveries[0].body, config.webhookHmacSecret),
    )
    const sentPayload = JSON.parse(webhookDeliveries[0].body)
    assert.equal(sentPayload.thread_type, 'group')
    assert.equal(sentPayload.thread_name, 'Đơn In Chị Lan')
    assert.equal(sentPayload.thread_avatar, 'https://cdn.example.test/group-avatar.png')
    assert.equal(sentPayload.sender_name, 'Chị Lan')
    assert.equal(sentPayload.sender_avatar, 'https://cdn.example.test/lan-avatar.png')

    // 6b. Tin nhắn 1-1 từ khách hàng -> lấy avatar cá nhân và lưu cache
    fakeApi.listener.emit('message', {
      type: ThreadType.User,
      threadId: 'u_cus_1',
      isSelf: false,
      data: {
        msgId: 'msg_usr_1',
        msgType: 'webchat',
        uidFrom: 'u_cus_1',
        idTo: '999000111',
        dName: 'Chị Lan',
        ts: '1733830015000',
        content: 'Tư vấn in tem nhãn',
      },
    })
    await new Promise(resolve => setTimeout(resolve, 20))
    assert.equal(webhookDeliveries.length, 2)
    const userPayload = JSON.parse(webhookDeliveries[1].body)
    assert.equal(userPayload.thread_type, 'user')
    assert.equal(userPayload.sender_avatar, 'https://cdn.example.test/lan-avatar.png')
    assert.equal(userPayload.thread_avatar, 'https://cdn.example.test/lan-avatar.png')
    assert.equal(fakeApi.calls.getUserInfo.length, 1)

    // 7. Gửi tin nhắn Group, gửi typing, profile và find-user
    const profileRes = await (await fetch(`${base}/sessions/zalo-bot-1/profile`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({ thread_id: 'u_cus_1', thread_type: 'user' }),
    })).json()
    assert.equal(profileRes.ok, true)
    assert.equal(profileRes.profile.avatar_url, 'https://cdn.example.test/lan-avatar.png')

    const groupMembersRes = await (await fetch(`${base}/sessions/zalo-bot-1/group-members`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({ group_id: 'g_888999' }),
    })).json()
    assert.equal(groupMembersRes.ok, true)
    assert.equal(groupMembersRes.group.total_member, 3)
    assert.equal(groupMembersRes.members.length, 3)
    assert.equal(groupMembersRes.members.some(m => m.uid === 'u_cus_1' && m.display_name === 'Chị Lan'), true)
    assert.equal(groupMembersRes.members.some(m => m.uid === '999000111' && m.is_self === true), true)
    const sendRes = await (await fetch(`${base}/sessions/zalo-bot-1/send`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({
        thread_id: 'g_888999',
        thread_type: 'group',
        content: 'Dạ em gửi báo giá cho chị Lan ạ!',
      }),
    })).json()
    assert.equal(sendRes.ok, true)
    assert.equal(sendRes.external_message_id, '778899')
    assert.equal(fakeApi.calls.sendMessage[0].threadType, ThreadType.Group)

    const typingRes = await (await fetch(`${base}/sessions/zalo-bot-1/typing`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({ thread_id: 'g_888999', thread_type: 'group' }),
    })).json()
    assert.equal(typingRes.ok, true)
    assert.equal(fakeApi.calls.sendTypingEvent[0].threadType, ThreadType.Group)

    const findRes = await (await fetch(`${base}/sessions/zalo-bot-1/find-user`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({ phone: '0909111222' }),
    })).json()
    assert.equal(findRes.ok, true)
    assert.equal(findRes.user.uid, '888777666')
    assert.equal(fakeApi.calls.findUser[0], '0909111222')

    // 8. Restore phiên từ credentials đã lưu -> dừng listener cũ và kích hoạt listener mới
    const oldListener = fakeApi.listener
    const restoreRes = await (await fetch(`${base}/sessions/zalo-bot-1/restore`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({
        credentials: {
          cookie: [{ key: 'zpw_sek', value: 'secret_cookie' }],
          imei: 'imei-xyz',
          user_agent: 'TestAgent/1.0',
        },
      }),
    })).json()
    assert.equal(restoreRes.ok, true)
    assert.equal(restoreRes.own_uid, '999000222')
    assert.equal(oldListener.stopped, true)
    assert.equal(fakeApi.listener.started, true)

    // 9. Disconnect -> listener dừng và gọi /send trả 409 session_not_connected
    const discRes = await (await fetch(`${base}/sessions/zalo-bot-1/disconnect`, {
      method: 'POST',
      headers: authHeaders,
    })).json()
    assert.equal(discRes.ok, true)
    assert.equal(discRes.state, 'disconnected')
    assert.equal(fakeApi.listener.stopped, true)

    const sendAfterDisc = await fetch(`${base}/sessions/zalo-bot-1/send`, {
      method: 'POST',
      headers: authHeaders,
      body: JSON.stringify({ thread_id: 'g_888999', content: 'Test sau khi ngắt' }),
    })
    assert.equal(sendAfterDisc.status, 409)
  } finally {
    sessionManager.shutdownAll()
    await new Promise(resolve => server.close(resolve))
  }
})

test('normalizeMessageEvent nhận diện Danh thiếp Zalo (chat.recommended) là contact_card chứ không phải file', () => {
  const rawMessage = {
    type: ThreadType.Group,
    threadId: '6371216913582257503',
    isSelf: false,
    data: {
      msgId: 'card_msg_55',
      uidFrom: '7907651484552574851',
      dName: 'Huệ - Malibu',
      ts: '1796916080000',
      msgType: 'chat.recommended',
      content: {
        title: 'Huệ - Malibu',
        description: '',
        href: 'https://zaloapp.com',
        thumb: 'https://s160-26-ava-talk.zadn.vn/avatar.jpg',
        action: 'recommened.user',
        params: JSON.stringify({ phone: '0901234567', userId: '7907651484552574851' }),
      },
    },
  }

  const normalized = normalizeMessageEvent(rawMessage, {
    ownUid: '617393004545834671',
  })

  assert.equal(normalized.message_type, 'contact_card')
  assert.equal(normalized.raw_msg_type, 'chat.recommended')
  assert.equal(normalized.content, 'Huệ - Malibu')
  assert.equal(normalized.attachments.length, 1)
  assert.equal(normalized.attachments[0].type, 'contact_card')
  assert.equal(normalized.attachments[0].title, 'Huệ - Malibu')
  assert.equal(normalized.attachments[0].phone, '0901234567')
  assert.equal(normalized.attachments[0].contact_uid, '7907651484552574851')
})

test('sanitizePhoneNumber & extractMessageBody lọc số bị che *** và bắt SĐT từ description', () => {
  assert.equal(sanitizePhoneNumber('090****123'), null)
  assert.equal(sanitizePhoneNumber('*******'), null)
  assert.equal(sanitizePhoneNumber('+84 912 345 678'), '0912345678')

  const rawMessage = {
    type: ThreadType.Group,
    threadId: '6371216913582257503',
    isSelf: false,
    data: {
      msgId: 'card_desc_phone',
      uidFrom: '7907651484552574851',
      dName: 'Huệ - Malibu',
      ts: '1796916080000',
      msgType: 'chat.recommended',
      content: {
        title: 'Huệ - Malibu',
        description: 'Số điện thoại: +84 912.345.678',
        href: 'https://zaloapp.com',
        action: 'recommened.user',
        params: JSON.stringify({ phone: '090****123', userId: '7907651484552574851' }),
      },
    },
  }

  const normalized = normalizeMessageEvent(rawMessage, { ownUid: '617393004545834671' })
  assert.equal(normalized.message_type, 'contact_card')
  assert.equal(normalized.attachments[0].phone, '0912345678')
})

test('ZaloSessionManager tự động tra getStickersDetail làm giàu webp_url & sprite animation cho chat.sticker', async () => {
  const receivedPayloads = []
  const fakeApi = createFakeZaloApi()

  const config = loadConfig({
    HOST: '127.0.0.1',
    PORT: '0',
    BRIDGE_SECRET: 'secret-123',
    WEBHOOK_HMAC_SECRET: 'hook-sec',
    LARAVEL_BASE_URL: 'http://laravel.test',
    SEND_MIN_DELAY_MS: '0',
    SEND_MAX_JITTER_MS: '0',
  })

  const sessionManager = new ZaloSessionManager({
    config,
    createZaloClient: () => ({}),
    rateLimiter: new ChannelSendRateLimiter({ minDelayMs: 0, maxJitterMs: 0 }),
    webhookClient: {
      dispatch: async (_code, payload) => {
        receivedPayloads.push(payload)
      },
    },
    logger: { info: () => {}, warn: () => {}, error: () => {} },
  })

  const { app } = createBridgeApp({ config, sessionManager })
  const server = await new Promise(resolve => {
    const s = app.listen(0, '127.0.0.1', () => resolve(s))
  })
  const { port } = server.address()

  try {
    const record = sessionManager.getOrCreateRecord('zalo-sticker-1')
    record.state = 'connected'
    record.ownUid = '999000111'
    record.api = fakeApi
    record.webhookUrl = 'http://127.0.0.1/hook'
    record.webhookSecret = 'hook-sec'
    sessionManager.attachListeners(record, fakeApi)

    fakeApi.listener.emit('message', {
      type: ThreadType.Group,
      threadId: 'g_sticker',
      isSelf: false,
      data: {
        msgId: 'st_msg_1',
        uidFrom: 'u_cus_1',
        idTo: 'g_sticker',
        dName: 'Chị Lan',
        ts: '1796916080000',
        msgType: 'chat.sticker',
        content: { id: 46984, catId: 10, type: 7 },
      },
    })

    await new Promise(r => setTimeout(r, 30))
    assert.equal(receivedPayloads.length, 1)
    const stPayload = receivedPayloads[0]
    assert.equal(stPayload.message_type, 'sticker')
    assert.equal(stPayload.attachments[0].sticker_id, '46984')
    assert.equal(stPayload.attachments[0].webp_url, 'https://zalo-api.test/sticker/46984.webp')
    assert.equal(stPayload.attachments[0].sprite_url, 'https://zalo-api.test/sticker/46984_sprite.png')
    assert.equal(stPayload.attachments[0].total_frames, 12)
    assert.equal(stPayload.attachments[0].duration, 1200)

    const res = await fetch(`http://127.0.0.1:${port}/sessions/zalo-sticker-1/sticker-detail`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Bridge-Secret': 'secret-123',
      },
      body: JSON.stringify({ sticker_id: '46984' }),
    })
    const body = await res.json()
    assert.equal(body.ok, true)
    assert.equal(body.sticker.webp_url, 'https://zalo-api.test/sticker/46984.webp')
  } finally {
    sessionManager.shutdownAll()
    await new Promise(resolve => server.close(resolve))
  }
})

test('createBridgeLogger gắn timestamp và ZaloSessionManager không bị QR cũ ghi đè sau restoreSession', async () => {
  const logs = []
  const logger = createBridgeLogger({
    info: (prefix, msg) => logs.push({ level: 'info', line: `${prefix} ${msg}` }),
    warn: (prefix, msg) => logs.push({ level: 'warn', line: `${prefix} ${msg}` }),
    error: (prefix, msg) => logs.push({ level: 'error', line: `${prefix} ${msg}` }),
    log: (prefix, msg) => logs.push({ level: 'log', line: `${prefix} ${msg}` }),
  })

  const config = loadConfig({
    HOST: '127.0.0.1',
    PORT: '0',
    BRIDGE_SECRET: 'secret-123',
    WEBHOOK_HMAC_SECRET: 'hook-sec',
    LARAVEL_BASE_URL: 'http://laravel.test',
    SEND_MIN_DELAY_MS: '0',
    SEND_MAX_JITTER_MS: '0',
  })

  const fakeApi = createFakeZaloApi({ ownId: '777888999', displayName: 'Malibu Auto' })
  let rejectAbortedQr = null

  const sessionManager = new ZaloSessionManager({
    config,
    rateLimiter: new ChannelSendRateLimiter({ minDelayMs: 0, maxJitterMs: 0 }),
    webhookClient: { dispatch: async () => {} },
    logger,
    createZaloClient: () => ({
      loginQR: (_opts, cb) => {
        cb({
          type: LoginQRCallbackEventType.QRCodeGenerated,
          data: { image: 'QUJD', token: 'qr-tok' },
          actions: {
            abort: () => {
              queueMicrotask(() => rejectAbortedQr?.(new Error('Operation aborted')))
            },
          },
        })

        return new Promise((_resolve, reject) => {
          rejectAbortedQr = reject
        })
      },
      login: async () => fakeApi,
    }),
  })

  try {
    await sessionManager.startQrLogin('zalo-race-1')
    const restored = await sessionManager.restoreSession('zalo-race-1', {
      cookie: [{ key: 'zpw_sek', value: 'ok' }],
      imei: 'imei-race',
      user_agent: 'Chrome/131',
    })

    await new Promise(r => setTimeout(r, 20))

    assert.equal(restored.state, 'connected')
    const status = sessionManager.getSessionStatus('zalo-race-1')
    assert.equal(status.state, 'connected')
    assert.equal(status.last_error, null)
    assert.ok(logs.some(entry => /^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}\]/.test(entry.line)))
    assert.ok(!logs.some(entry => entry.line.includes('Operation aborted')))
  } finally {
    sessionManager.shutdownAll()
  }
})

test('ZaloSessionManager.sendMessage truyền mentions đúng chuẩn UTF-16 cho Group và bỏ qua cho User 1-1', async () => {
  const fakeApi = createFakeZaloApi()
  const config = loadConfig({
    HOST: '127.0.0.1',
    PORT: '0',
    BRIDGE_SECRET: 'secret-123',
    WEBHOOK_HMAC_SECRET: 'hook-sec',
    LARAVEL_BASE_URL: 'http://laravel.test',
    SEND_MIN_DELAY_MS: '0',
    SEND_MAX_JITTER_MS: '0',
  })

  const sessionManager = new ZaloSessionManager({
    config,
    rateLimiter: new ChannelSendRateLimiter({ minDelayMs: 0, maxJitterMs: 0 }),
    webhookClient: { dispatch: async () => {} },
    logger: { info: () => {}, warn: () => {}, error: () => {} },
    createZaloClient: () => ({}),
  })

  try {
    const record = sessionManager.getOrCreateRecord('zalo-mention-1')
    record.state = 'connected'
    record.ownUid = '999000111'
    record.api = fakeApi

    const content = '@Thanh Khiêm ✨ Dạ 500 cái bên em nhận làm ạ'
    await sessionManager.sendMessage('zalo-mention-1', {
      thread_id: 'g_group_1',
      thread_type: 'group',
      content,
      mentions: [{
        uid: '4295675035975401891',
        pos: 0,
        len: 12,
        mention_text: '@Thanh Khiêm ✨',
      }],
    })

    assert.equal(fakeApi.calls.sendMessage.length, 1)
    const sentGroup = fakeApi.calls.sendMessage[0]
    assert.equal(sentGroup.threadType, ThreadType.Group)
    assert.deepEqual(sentGroup.messageContent.mentions, [{
      uid: '4295675035975401891',
      pos: 0,
      len: '@Thanh Khiêm ✨'.length,
    }])

    await sessionManager.sendMessage('zalo-mention-1', {
      thread_id: '4295675035975401891',
      thread_type: 'user',
      content,
      mentions: [{ uid: '4295675035975401891', pos: 0, len: 14, mention_text: '@Thanh Khiêm ✨' }],
    })

    assert.equal(fakeApi.calls.sendMessage.length, 2)
    assert.equal(fakeApi.calls.sendMessage[1].messageContent.mentions, undefined)
  } finally {
    sessionManager.shutdownAll()
  }
})

test('ZaloSessionManager.sendTyping keepalive lặp sendTypingEvent và tự tắt khi sendMessage hoặc typing_off', async () => {
  const fakeApi = createFakeZaloApi()
  const config = loadConfig({
    HOST: '127.0.0.1',
    PORT: '0',
    BRIDGE_SECRET: 'secret-123',
    WEBHOOK_HMAC_SECRET: 'hook-sec',
    LARAVEL_BASE_URL: 'http://laravel.test',
    SEND_MIN_DELAY_MS: '0',
    SEND_MAX_JITTER_MS: '0',
  })

  const sessionManager = new ZaloSessionManager({
    config,
    rateLimiter: new ChannelSendRateLimiter({ minDelayMs: 0, maxJitterMs: 0 }),
    webhookClient: { dispatch: async () => {} },
    logger: { info: () => {}, warn: () => {}, error: () => {} },
    createZaloClient: () => ({}),
  })

  try {
    const record = sessionManager.getOrCreateRecord('zalo-typing-ka')
    record.state = 'connected'
    record.ownUid = '999000111'
    record.api = fakeApi

    // 1. Bật keepalive -> phải gửi ngay 1 lần + lặp thêm ít nhất 2 lần sau ~170ms
    const resOn = await sessionManager.sendTyping('zalo-typing-ka', {
      thread_id: 'u_ka_1',
      thread_type: 'user',
      action: 'typing_on',
      keepalive: true,
      interval_ms: 55,
      ttl_ms: 1000,
    })
    assert.equal(resOn.ok, true)
    assert.equal(resOn.keepalive, true)

    await new Promise(r => setTimeout(r, 175))
    const countBeforeSend = fakeApi.calls.sendTypingEvent.length
    assert.ok(countBeforeSend >= 3, `Expected >= 3 typing pings, got ${countBeforeSend}`)

    // 2. Gọi sendMessage cho đúng thread_id -> phải dừng keepalive ngay lập tức
    await sessionManager.sendMessage('zalo-typing-ka', {
      thread_id: 'u_ka_1',
      thread_type: 'user',
      content: 'Dạ em trả lời rồi ạ!',
    })
    const countAfterSend = fakeApi.calls.sendTypingEvent.length
    await new Promise(r => setTimeout(r, 140))
    assert.equal(fakeApi.calls.sendTypingEvent.length, countAfterSend)

    // 3. Bật lại keepalive và dừng chủ động bằng action = typing_off
    await sessionManager.sendTyping('zalo-typing-ka', {
      thread_id: 'u_ka_1',
      thread_type: 'user',
      keepalive: true,
      interval_ms: 55,
      ttl_ms: 1000,
    })
    const resOff = await sessionManager.sendTyping('zalo-typing-ka', {
      thread_id: 'u_ka_1',
      thread_type: 'user',
      action: 'typing_off',
    })
    assert.equal(resOff.action, 'typing_off')
    const countAfterOff = fakeApi.calls.sendTypingEvent.length
    await new Promise(r => setTimeout(r, 140))
    assert.equal(fakeApi.calls.sendTypingEvent.length, countAfterOff)
  } finally {
    sessionManager.shutdownAll()
  }
})

test('normalizeMessageEvent gắn quote_meta + inbound_quote và ZaloSessionManager.sendMessage gửi quote có fallback', async () => {
  const normalized = normalizeMessageEvent({
    type: 1,
    threadId: 'grp_quote_1',
    isSelf: false,
    data: {
      msgId: '99887766',
      cliMsgId: '1765600001000',
      uidFrom: '11223344',
      dName: 'Chị Duyên',
      msgType: 'webchat',
      ts: '1765600001000',
      content: 'Báo giá giúp em 500 cái nha',
      ttl: 0,
      quote: {
        globalMsgId: '55443322',
        cliMsgId: '1765599999000',
        ownerId: '999000111',
        msg: 'Chị gửi số lượng giúp em ạ',
      },
    },
  }, { threadName: 'Nhóm Duyên', ownUid: '999000111' })

  assert.deepEqual(normalized.quote_meta, {
    uidFrom: '11223344',
    msgId: '99887766',
    cliMsgId: '1765600001000',
    msgType: 'webchat',
    ts: '1765600001000',
    content: 'Báo giá giúp em 500 cái nha',
    ttl: 0,
  })
  assert.equal(normalized.inbound_quote.msg_id, '55443322')

  const calls = []
  let failQuoteOnce = false
  const api = {
    sendMessage: async (messageContent, threadId, threadType) => {
      calls.push({ messageContent, threadId, threadType })
      if (failQuoteOnce && messageContent.quote) {
        failQuoteOnce = false
        throw new Error('Zalo rejected quote')
      }
      return { message: { msgId: `out_${calls.length}` } }
    },
    sendTypingEvent: async () => {},
  }

  const config = loadConfig({
    HOST: '127.0.0.1',
    PORT: '0',
    BRIDGE_SECRET: 'secret-123',
    WEBHOOK_HMAC_SECRET: 'hook-sec',
    LARAVEL_BASE_URL: 'http://laravel.test',
    SEND_MIN_DELAY_MS: '0',
    SEND_MAX_JITTER_MS: '0',
  })

  const sessionManager = new ZaloSessionManager({
    config,
    rateLimiter: new ChannelSendRateLimiter({ minDelayMs: 0, maxJitterMs: 0 }),
    webhookClient: { dispatch: async () => {} },
    logger: { info: () => {}, warn: () => {}, error: () => {} },
    createZaloClient: () => ({}),
  })

  try {
    const record = sessionManager.getOrCreateRecord('zalo-quote-test')
    record.state = 'connected'
    record.ownUid = '999000111'
    record.api = api

    // 1. Gửi có quote hợp lệ -> chuyển thẳng `quote` vào api.sendMessage.
    const okRes = await sessionManager.sendMessage('zalo-quote-test', {
      thread_id: 'grp_quote_1',
      thread_type: 'group',
      content: 'Dạ 500 cái giá 25k/tờ nha chị',
      quote: normalized.quote_meta,
    })
    assert.equal(okRes.ok, true)
    assert.equal(calls.length, 1)
    assert.equal(calls[0].messageContent.quote.msgId, '99887766')
    assert.equal(calls[0].messageContent.quote.cliMsgId, '1765600001000')

    // 2. Khi api.sendMessage ném lỗi với quote -> tự fallback gửi tin thường không kèm quote.
    failQuoteOnce = true
    const fbRes = await sessionManager.sendMessage('zalo-quote-test', {
      thread_id: 'grp_quote_1',
      thread_type: 'group',
      content: 'Tin nhắn fallback khi quote lỗi',
      quote: normalized.quote_meta,
    })
    assert.equal(fbRes.ok, true)
    assert.equal(calls.length, 3)
    assert.ok(calls[1].messageContent.quote)
    assert.equal(calls[2].messageContent.quote, undefined)
  } finally {
    sessionManager.shutdownAll()
  }
})

test('listener typing chuẩn hóa UserTyping/GroupTyping, throttle chống spam và bỏ qua ownUid', async () => {
  const userPayload = normalizeTypingEvent({
    type: ThreadType.User,
    threadId: 'u_cus_88',
    isSelf: false,
    data: { uid: 'u_cus_88', ts: '1765600001000', isPC: 1 },
  }, { senderName: 'Anh Tiến', ownUid: '999000111' })

  assert.equal(userPayload.event_type, 'typing')
  assert.equal(userPayload.thread_id, 'u_cus_88')
  assert.equal(userPayload.thread_type, 'user')
  assert.equal(userPayload.sender_uid, 'u_cus_88')
  assert.equal(userPayload.sender_name, 'Anh Tiến')
  assert.equal(userPayload.is_self, false)
  assert.equal(userPayload.is_pc, true)

  const groupPayload = normalizeTypingEvent({
    type: ThreadType.Group,
    threadId: 'g_777',
    isSelf: false,
    data: { gid: 'g_777', uid: 'u_cus_88', ts: '1765600002000', isPC: 0 },
  }, { senderName: 'Anh Tiến', ownUid: '999000111' })

  assert.equal(groupPayload.thread_id, 'g_777')
  assert.equal(groupPayload.thread_type, 'group')
  assert.equal(groupPayload.sender_uid, 'u_cus_88')

  const api = createFakeZaloApi({ ownId: '999000111' })
  const dispatched = []
  const config = loadConfig({
    HOST: '127.0.0.1',
    PORT: '0',
    BRIDGE_SECRET: 'secret-123',
    WEBHOOK_HMAC_SECRET: 'hook-sec',
    LARAVEL_BASE_URL: 'http://laravel.test',
    SEND_MIN_DELAY_MS: '0',
    SEND_MAX_JITTER_MS: '0',
  })

  const sessionManager = new ZaloSessionManager({
    config,
    rateLimiter: new ChannelSendRateLimiter({ minDelayMs: 0, maxJitterMs: 0 }),
    webhookClient: { dispatch: async (code, payload) => { dispatched.push({ code, payload }) } },
    logger: { info: () => {}, warn: () => {}, error: () => {} },
    createZaloClient: () => ({}),
    inboundTypingThrottleMs: 1800,
  })

  try {
    const record = sessionManager.getOrCreateRecord('zalo-typing-in')
    await sessionManager.activateConnectedApi(record, api)

    // 1. Bỏ qua typing từ chính nick bot.
    api.listener.emit('typing', {
      type: ThreadType.User,
      threadId: '999000111',
      isSelf: false,
      data: { uid: '999000111', ts: String(Date.now()), isPC: 0 },
    })

    // 2. Khách gõ 2 xung liên tiếp trong < 1800ms -> chỉ bắn webhook 1 lần nhờ throttle.
    api.listener.emit('typing', {
      type: ThreadType.Group,
      threadId: 'g_typing_1',
      isSelf: false,
      data: { gid: 'g_typing_1', uid: 'u_cus_1', ts: String(Date.now()), isPC: 0 },
    })
    api.listener.emit('typing', {
      type: ThreadType.Group,
      threadId: 'g_typing_1',
      isSelf: false,
      data: { gid: 'g_typing_1', uid: 'u_cus_1', ts: String(Date.now() + 200), isPC: 0 },
    })

    await new Promise(resolve => setTimeout(resolve, 40))

    assert.equal(dispatched.length, 1)
    assert.equal(dispatched[0].code, 'zalo-typing-in')
    assert.equal(dispatched[0].payload.event_type, 'typing')
    assert.equal(dispatched[0].payload.thread_id, 'g_typing_1')
    assert.equal(dispatched[0].payload.thread_type, 'group')
    assert.equal(dispatched[0].payload.sender_uid, 'u_cus_1')
    assert.equal(dispatched[0].payload.sender_name, 'Chị Lan')
  } finally {
    sessionManager.shutdownAll()
  }
})
