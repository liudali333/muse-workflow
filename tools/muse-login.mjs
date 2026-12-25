#!/usr/bin/env node
// 独立隔离浏览器登录 Muse 并自动提取保存 Cookie（零依赖，需 Node.js 22+ 与 Chrome/Edge）
// 用法：node tools/muse-login.mjs --server https://muse.433345.xyz --token <导号口令> [--name 可选名] [--proxy http://127.0.0.1:7890] [--loop]
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import readline from 'node:readline/promises'

function parseArgs(argv) {
  const out = { server: '', token: '', name: '', proxy: '', loop: false, url: 'https://muse.ai' }
  for (let i = 0; i < argv.length; i++) {
    const k = argv[i]
    if (k === '--loop') { out.loop = true; continue }
    const v = argv[i + 1] || ''
    if (k === '--server') { out.server = v.replace(/\/+$/, ''); i++ }
    else if (k === '--token') { out.token = v.trim(); i++ }
    else if (k === '--name') { out.name = v.trim(); i++ }
    else if (k === '--proxy') { out.proxy = v.trim(); i++ }
    else if (k === '--url') { out.url = v.replace(/\/+$/, ''); i++ }
  }
  return out
}

function findBrowser() {
  const candidates = [
    process.env.MUSE_BROWSER,
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
    '/usr/bin/chromium-browser',
  ].filter(Boolean)
  for (const p of candidates) {
    if (fs.existsSync(p)) return p
  }
  return null
}

class CDP {
  constructor(wsUrl) {
    this.ws = new WebSocket(wsUrl)
    this.id = 0
    this.pending = new Map()
    this.ready = new Promise((resolve, reject) => {
      this.ws.addEventListener('open', resolve)
      this.ws.addEventListener('error', reject)
    })
    this.ws.addEventListener('message', ev => {
      const msg = JSON.parse(String(ev.data))
      if (msg.id && this.pending.has(msg.id)) {
        const { resolve, reject } = this.pending.get(msg.id)
        this.pending.delete(msg.id)
        if (msg.error) reject(new Error(msg.error.message || 'CDP error'))
        else resolve(msg.result)
      }
    })
  }
  send(method, params = {}) {
    return new Promise((resolve, reject) => {
      const id = ++this.id
      this.pending.set(id, { resolve, reject })
      this.ws.send(JSON.stringify({ id, method, params }))
    })
  }
  close() { try { this.ws.close() } catch {} }
}

const sleep = ms => new Promise(r => setTimeout(r, ms))

async function captureOne(opts) {
  const bin = findBrowser()
  if (!bin) throw new Error('未找到 Chrome 或 Edge，请安装浏览器或设置环境变量 MUSE_BROWSER')
  const userDir = fs.mkdtempSync(path.join(os.tmpdir(), 'muse-isolated-'))
  const args = [
    '--remote-debugging-port=0',
    `--user-data-dir=${userDir}`,
    '--no-first-run',
    '--no-default-browser-check',
    '--window-size=1180,820',
    opts.url,
  ]
  if (opts.proxy) args.push(`--proxy-server=${opts.proxy}`)

  console.log('\n已启动独立隔离浏览器窗口，请在弹出窗口中登录 Muse 账号（登录完成后会自动保存并关闭窗口，切勿点退出登录）…')
  const proc = spawn(bin, args, { stdio: ['ignore', 'ignore', 'pipe'] })
  let exited = false
  proc.on('exit', () => { exited = true })

  let cdp = null
  try {
    const port = await new Promise((resolve, reject) => {
      let buf = ''
      const timer = setTimeout(() => reject(new Error('等待浏览器调试端口超时')), 15000)
      proc.stderr.on('data', chunk => {
        buf += chunk.toString()
        const m = buf.match(/DevTools listening on ws:\/\/127\.0\.0\.1:(\d+)\//)
        if (m) { clearTimeout(timer); resolve(Number(m[1])) }
      })
      proc.on('exit', code => { clearTimeout(timer); reject(new Error('浏览器在登录完成前已关闭 (exit ' + code + ')')) })
    })

    let wsUrl = ''
    for (let i = 0; i < 20; i++) {
      const list = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json().catch(() => [])
      const page = list.find(t => t.type === 'page' && t.webSocketDebuggerUrl)
      if (page) { wsUrl = page.webSocketDebuggerUrl; break }
      await sleep(300)
    }
    if (!wsUrl) throw new Error('无法连接隔离浏览器页面')

    cdp = new CDP(wsUrl)
    await cdp.ready

    const targetHost = new URL(opts.url).hostname.replace(/^www\./, '')
    let cookieStr = ''
    const deadline = Date.now() + 10 * 60 * 1000
    while (Date.now() < deadline) {
      if (exited) throw new Error('浏览器已手动关闭，未检测到登录态')
      const res = await cdp.send('Network.getAllCookies').catch(() => ({ cookies: [] }))
      const museCookies = (res.cookies || []).filter(c => {
        const d = String(c.domain || '').replace(/^\./, '').toLowerCase()
        return d === targetHost || d.endsWith('.' + targetHost)
      })
      const names = new Set(museCookies.map(c => c.name))
      if (names.has('hatch_sess') && names.has('hatch_vml')) {
        cookieStr = museCookies.map(c => `${c.name}=${c.value}`).join('; ')
        break
      }
      await sleep(1500)
    }
    if (!cookieStr) throw new Error('等待登录超时（10 分钟）')

    // 关闭隔离浏览器而不触发 Muse 退出登录，保留服务端会话有效
    cdp.close()
    try { proc.kill() } catch {}
    await sleep(600)

    if (opts.server && opts.token) {
      const r = await fetch(`${opts.server}/api.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Muse': '1' },
        body: JSON.stringify({
          op: 'pool_push_cookie',
          token: opts.token,
          name: opts.name,
          cookie: cookieStr,
          proxy: opts.proxy,
        }),
      })
      const data = await r.json().catch(() => ({}))
      if (!r.ok || !data.ok) {
        throw new Error('上传到号池失败：' + (data.error || ('HTTP ' + r.status)))
      }
      console.log(`✅ 登录成功并${data.updated ? '已自动更新' : '已自动保存'}到号池：${data.name}（ID #${data.id}）`)
    } else {
      console.log('\n✅ 已提取完整 Cookie（未提供 --server/--token，仅输出到终端）：\n')
      console.log(cookieStr)
    }
  } finally {
    cdp?.close()
    try { proc.kill() } catch {}
    await sleep(400)
    try { fs.rmSync(userDir, { recursive: true, force: true }) } catch {}
  }
}

const opts = parseArgs(process.argv.slice(2))
try {
  if (!opts.loop) {
    await captureOne(opts)
  } else {
    const rl = readline.createInterface({ input: process.stdin, output: process.stdout })
    try {
      while (true) {
        await captureOne({ ...opts, name: '' })
        const ans = (await rl.question('\n按回车继续打开下一个隔离浏览器登录新账号，输入 q 退出：')).trim().toLowerCase()
        if (ans === 'q') break
      }
    } finally {
      rl.close()
    }
  }
} catch (err) {
  console.error('❌ ' + (err?.message || String(err)))
  process.exit(1)
}
