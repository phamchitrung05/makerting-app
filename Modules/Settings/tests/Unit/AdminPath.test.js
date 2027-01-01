/*
 * CHỨC NĂNG FILE: Kiểm tra lớp đổi địa chỉ quản trị bọc ngoài history của Vue Router.
 * Chạy: gói bằng esbuild rồi `node --test`, không cần trình duyệt.
 */
import assert from 'node:assert/strict'
import test from 'node:test'
import { replaceAdminPrefix, withAdminPath } from '../../../../resources/js/plugins/1.router/adminPath'

/* CHỨC NĂNG: Giả lập history gốc, ghi lại lời gọi. INPUT: địa chỉ trên trình duyệt. OUTPUT: history giả. */
function fakeHistory(location) {
  const calls = []
  let listener

  return {
    base: '', location, state: { a: 1 }, calls,
    push: (to, data) => calls.push(['push', to, data]),
    replace: (to, data) => calls.push(['replace', to, data]),
    go: (...args) => calls.push(['go', ...args]),
    listen: cb => {
      listener = cb
      
      return () => calls.push(['unlisten'])
    },
    createHref: to => `#${to}`,
    destroy: () => calls.push(['destroy']),
    fire: (...args) => listener(...args),
  }
}

test('chỉ thay khi khớp trọn đoạn đầu', () => {
  assert.equal(replaceAdminPrefix('/admin', 'admin', 'quan-ly'), '/quan-ly')
  assert.equal(replaceAdminPrefix('/admin/a?to=/admin/b#c', 'admin', 'quan-ly'), '/quan-ly/a?to=/admin/b#c')
  assert.equal(replaceAdminPrefix('/admin?x=1', 'admin', 'quan-ly'), '/quan-ly?x=1')
  assert.equal(replaceAdminPrefix('/administrator', 'admin', 'quan-ly'), '/administrator')
  assert.equal(replaceAdminPrefix('/khac/admin', 'admin', 'quan-ly'), '/khac/admin')
})

test('đường dẫn mặc định dùng thẳng history gốc', () => {
  const history = fakeHistory('/admin/login')

  assert.equal(withAdminPath(history, 'admin'), history)
})

test('router thấy /admin, trình duyệt thấy đường dẫn mới', () => {
  const history = fakeHistory('/quan-ly/order/list?page=2')
  const wrapped = withAdminPath(history, 'quan-ly')

  assert.equal(wrapped.location, '/admin/order/list?page=2')
  history.location = '/quan-ly/login'
  assert.equal(wrapped.location, '/admin/login')
  assert.deepEqual(wrapped.state, { a: 1 })
  assert.equal(wrapped.createHref('/admin/media'), '#/quan-ly/media')

  wrapped.push('/admin/a', { s: 1 })
  wrapped.replace('/admin/b')
  wrapped.go(-1, false)
  assert.deepEqual(history.calls, [['push', '/quan-ly/a', { s: 1 }], ['replace', '/quan-ly/b', undefined], ['go', -1, false]])
})

test('nút quay lại của trình duyệt báo đúng địa chỉ nội bộ', () => {
  const history = fakeHistory('/quan-ly')
  const seen = []
  const stop = withAdminPath(history, 'quan-ly').listen((...args) => seen.push(args))

  history.fire('/quan-ly/a', '/quan-ly/b', { delta: -1 })
  assert.deepEqual(seen, [['/admin/a', '/admin/b', { delta: -1 }]])
  stop()
  assert.deepEqual(history.calls, [['unlisten']])
})
