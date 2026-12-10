/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ giới hạn tốc độ gửi tin theo từng tài khoản Zalo
 * (`ChannelSendRateLimiter`) nhằm giảm rủi ro bị Zalo đánh dấu spam.
 * =====================================================================
 *
 * Xếp hàng FIFO theo từng `channelCode` và đảm bảo khoảng nghỉ tối thiểu
 * (`minDelayMs + random(0..maxJitterMs)`) giữa 2 tin gửi đi liên tiếp trên
 * cùng một nick Zalo cá nhân.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - enqueue(channelCode, taskFn): xếp tác vụ gửi tin vào hàng đợi của kênh.
 * - clear(channelCode): dọn dẹp trạng thái kênh khi ngắt phiên.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `channelCode` (string), `taskFn` (async () => T).
 * - OUTPUT: Promise<T> trả về kết quả thực thi của `taskFn`.
 * =====================================================================
 */

/**
 * CHỨC NĂNG: Tạm dừng bất đồng bộ trong `ms` mili-giây.
 * INPUT: ms (number). OUTPUT: Promise<void>.
 */
function defaultSleep(ms) {
  return new Promise(resolve => setTimeout(resolve, ms))
}

export class ChannelSendRateLimiter {
  /**
   * CHỨC NĂNG: Khởi tạo bộ xếp hàng gửi tin với cấu hình delay và jitter.
   * INPUT: opts ({ minDelayMs, maxJitterMs, sleepFn, nowFn, randomFn }).
   * OUTPUT: instance ChannelSendRateLimiter.
   */
  constructor({
    minDelayMs = 1800,
    maxJitterMs = 1200,
    sleepFn = defaultSleep,
    nowFn = () => Date.now(),
    randomFn = () => Math.random(),
  } = {}) {
    this.minDelayMs = Math.max(0, Number(minDelayMs) || 0)
    this.maxJitterMs = Math.max(0, Number(maxJitterMs) || 0)
    this.sleepFn = sleepFn
    this.nowFn = nowFn
    this.randomFn = randomFn
    this.queues = new Map()
    this.lastSentAt = new Map()
  }

  /**
   * CHỨC NĂNG: Đưa 1 lượt gửi tin của `channelCode` vào hàng đợi FIFO có độ trễ tự nhiên.
   * INPUT: channelCode (string), taskFn (async () => T).
   * OUTPUT: Promise<T>.
   */
  enqueue(channelCode, taskFn) {
    const key = String(channelCode)
    const previous = this.queues.get(key) || Promise.resolve()

    const next = previous
      .catch(() => {})
      .then(async () => {
        const last = this.lastSentAt.get(key) || 0
        if (last > 0 && this.minDelayMs > 0) {
          const jitter = this.maxJitterMs > 0 ? Math.floor(this.randomFn() * this.maxJitterMs) : 0
          const requiredGap = this.minDelayMs + jitter
          const elapsed = this.nowFn() - last
          const waitMs = requiredGap - elapsed
          if (waitMs > 0)
            await this.sleepFn(waitMs)
        }

        try {
          return await taskFn()
        } finally {
          this.lastSentAt.set(key, this.nowFn())
        }
      })

    this.queues.set(key, next)

    return next
  }

  /**
   * CHỨC NĂNG: Xóa bộ nhớ hàng đợi & mốc thời gian khi kênh bị ngắt kết nối.
   * INPUT: channelCode (string). OUTPUT: void.
   */
  clear(channelCode) {
    const key = String(channelCode)
    this.queues.delete(key)
    this.lastSentAt.delete(key)
  }
}
