'use strict'
const $ = id => document.getElementById(id)
const msg = (text, ok = false) => {
  const el = $('msg')
  el.textContent = text
  el.className = ok ? 'ok' : 'err'
}

chrome.storage.local.get(['server', 'token'], data => {
  if (data.server) $('server').value = data.server
  if (data.token) $('token').value = data.token
})

$('sync').onclick = async () => {
  const server = $('server').value.trim().replace(/\/+$/, '')
  const token = $('token').value.trim()
  const name = $('name').value.trim()
  if (!server || !token) return msg('请先填写站点地址和导号口令')
  chrome.storage.local.set({ server, token })
  $('sync').disabled = true
  msg('正在读取 muse.ai 登录态 Cookie…', true)
  try {
    const list = await chrome.cookies.getAll({ domain: 'muse.ai' })
    const names = new Set(list.map(c => c.name))
    if (!names.has('hatch_sess') || !names.has('hatch_vml')) {
      throw new Error('未检测到完整登录态（缺少 hatch_sess / hatch_vml），请先在当前窗口登录 muse.ai')
    }
    const cookie = list.map(c => `${c.name}=${c.value}`).join('; ')
    const r = await fetch(`${server}/api.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Muse': '1' },
      body: JSON.stringify({ op: 'pool_push_cookie', token, name, cookie }),
    })
    const res = await r.json().catch(() => ({}))
    if (!r.ok || !res.ok) throw new Error(res.error || `HTTP ${r.status}`)
    msg(`${res.updated ? '已更新' : '已保存为'} ${res.name}（ID #${res.id}）！现在直接关闭此无痕窗口即可，切勿点退出登录。`, true)
    $('name').value = ''
  } catch (e) {
    msg(e.message || String(e), false)
  } finally {
    $('sync').disabled = false
  }
}
