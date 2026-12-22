// Built-in zero-dependency Muse web automation driver via Chrome/Edge CDP (Node 22+)
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'

function readStdin() {
  return new Promise((resolve, reject) => {
    let data = ''
    process.stdin.setEncoding('utf8')
    process.stdin.on('data', chunk => { data += chunk })
    process.stdin.on('end', () => resolve(data))
    process.stdin.on('error', reject)
  })
}

function findBrowser() {
  const candidates = [
    process.env.MUSE_BROWSER,
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
    '/usr/bin/chromium-browser',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  ].filter(Boolean)
  for (const p of candidates) {
    if (fs.existsSync(p)) return p
  }
  return null
}

function parseCookies(cookieStr, domain) {
  const list = []
  for (const part of String(cookieStr || '').split(';')) {
    const idx = part.indexOf('=')
    if (idx <= 0) continue
    const name = part.slice(0, idx).trim()
    const value = part.slice(idx + 1).trim()
    if (!name) continue
    const item = { name, value, path: '/', secure: true }
    if (!name.startsWith('__Host-')) item.domain = domain
    else item.url = 'https://' + domain + '/'
    list.push(item)
  }
  return list
}

class CDP {
  constructor(wsUrl) {
    this.ws = new WebSocket(wsUrl)
    this.id = 0
    this.closed = false
    this.pending = new Map()
    this.listeners = new Map()
    const rejectAll = err => {
      this.closed = true
      for (const { reject } of this.pending.values()) reject(err)
      this.pending.clear()
    }
    this.ready = new Promise((resolve, reject) => {
      this.ws.addEventListener('open', resolve)
      this.ws.addEventListener('error', () => reject(new Error('CDP 连接失败')))
      this.ws.addEventListener('close', () => reject(new Error('CDP 连接提前关闭')))
    })
    this.ws.addEventListener('close', () => rejectAll(new Error('浏览器调试连接已断开')))
    this.ws.addEventListener('error', () => rejectAll(new Error('浏览器调试连接异常')))
    this.ws.addEventListener('message', ev => {
      const msg = JSON.parse(String(ev.data))
      if (msg.id && this.pending.has(msg.id)) {
        const { resolve, reject } = this.pending.get(msg.id)
        this.pending.delete(msg.id)
        if (msg.error) reject(new Error(msg.error.message || 'CDP error'))
        else resolve(msg.result)
      } else if (msg.method && this.listeners.has(msg.method)) {
        for (const fn of this.listeners.get(msg.method)) fn(msg.params)
      }
    })
  }
  on(method, fn) {
    if (!this.listeners.has(method)) this.listeners.set(method, [])
    this.listeners.get(method).push(fn)
  }
  send(method, params = {}) {
    return new Promise((resolve, reject) => {
      if (this.closed || this.ws.readyState !== WebSocket.OPEN) {
        reject(new Error('浏览器调试连接不可用'))
        return
      }
      const id = ++this.id
      this.pending.set(id, { resolve, reject })
      this.ws.send(JSON.stringify({ id, method, params }))
    })
  }
  async eval(expression) {
    const r = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })
    if (r.exceptionDetails) throw new Error(r.exceptionDetails.text || 'JS eval failed')
    return r.result?.value
  }
  close() {
    try { this.ws.close() } catch {}
  }
}

const sleep = ms => new Promise(r => setTimeout(r, ms))

async function launchBrowser(proxy) {
  const bin = findBrowser()
  if (!bin) throw Object.assign(new Error('未找到 Chrome/Edge 浏览器，请设置环境变量 MUSE_BROWSER'), { kind: 'transient' })
  const userDir = fs.mkdtempSync(path.join(os.tmpdir(), 'muse-cdp-'))
  const args = [
    '--headless=new',
    '--disable-gpu',
    '--no-sandbox',
    '--disable-dev-shm-usage',
    '--remote-debugging-port=0',
    `--user-data-dir=${userDir}`,
    '--window-size=1440,900',
    'about:blank',
  ]
  if (proxy) args.push(`--proxy-server=${proxy}`)
  const proc = spawn(bin, args, { stdio: ['ignore', 'ignore', 'pipe'] })
  let cdp = null
  const cleanup = () => {
    try { cdp?.close() } catch {}
    try { proc.kill() } catch {}
    try { fs.rmSync(userDir, { recursive: true, force: true, maxRetries: 5, retryDelay: 150 }) } catch {}
  }
  try {
    const port = await new Promise((resolve, reject) => {
      let errBuf = ''
      const timer = setTimeout(() => reject(new Error('浏览器启动超时')), 15000)
      proc.stderr.on('data', chunk => {
        errBuf += chunk.toString()
        const m = errBuf.match(/DevTools listening on ws:\/\/127\.0\.0\.1:(\d+)\//)
        if (m) { clearTimeout(timer); resolve(Number(m[1])) }
      })
      proc.on('exit', code => { clearTimeout(timer); reject(new Error('浏览器提前退出: ' + code)) })
    })
    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()
    const page = targets.find(t => t.type === 'page') || targets[0]
    if (!page?.webSocketDebuggerUrl) throw new Error('无法获取浏览器页面调试地址')
    cdp = new CDP(page.webSocketDebuggerUrl)
    return { proc, cdp, cleanup }
  } catch (err) {
    cleanup()
    throw err
  }
}

async function run(req) {
  const baseUrl = (req.base_url || 'https://muse.ai').replace(/\/+$/, '')
  const domain = new URL(baseUrl).hostname
  const timeoutMs = Number(req.timeout_ms || 300000)
  const deadline = Date.now() + timeoutMs
  const browser = await launchBrowser(req.proxy || '')

  try {
    const { cdp } = browser
    await cdp.ready
    await cdp.send('Page.enable')
    await cdp.send('Network.enable')
    await cdp.send('Runtime.enable')
    await cdp.send('DOM.enable')

    const cookies = parseCookies(req.cookie, domain)
    if (cookies.length) {
      await cdp.send('Network.setCookies', { cookies })
    }

    const capturedMedia = []
    cdp.on('Network.responseReceived', params => {
      const url = params.response?.url || ''
      const mime = (params.response?.mimeType || '').toLowerCase()
      if (req.kind === 'video' && (mime.includes('video/mp4') || /\.mp4(\?|$)/i.test(url))) {
        capturedMedia.push(url)
      } else if (req.kind === 'image' && /^image\/(png|jpeg|webp)/.test(mime) && !url.includes('avatar') && !url.includes('icon')) {
        capturedMedia.push(url)
      }
    })

    await cdp.send('Page.navigate', { url: baseUrl })
    for (let i = 0; i < 20; i++) {
      await sleep(500)
      const ready = await cdp.eval(`(() => {
        if (/login|signin|auth/i.test(location.href)) return true;
        return document.readyState === 'complete' && !!document.querySelector('textarea, [contenteditable="true"], input[type="text"]');
      })()`).catch(() => false)
      if (ready) break
    }

    const authCheck = await cdp.eval(`(async () => {
      const href = location.href;
      if (/login|signin|auth/i.test(href)) return { ok: false, reason: 'redirected_login' };
      try {
        const r = await fetch('/api/session', { credentials: 'include' });
        if (r.status === 401 || r.status === 403) return { ok: false, reason: 'http_' + r.status };
      } catch {}
      return { ok: true };
    })()`)

    if (!authCheck?.ok) {
      throw Object.assign(new Error('Muse Cookie 登录态已失效，请更新该账号 Cookie'), { kind: 'auth' })
    }

    // Upload reference image if image-to-video
    if (req.source_image_path && fs.existsSync(req.source_image_path)) {
      const doc = await cdp.send('DOM.getDocument', { depth: -1 })
      const q = await cdp.send('DOM.querySelector', { nodeId: doc.root.nodeId, selector: 'input[type="file"]' }).catch(() => null)
      if (q?.nodeId) {
        await cdp.send('DOM.setFileInputFiles', { nodeId: q.nodeId, files: [req.source_image_path] })
        await sleep(2000)
      }
    }

    // Snapshot existing page media before submitting so we never capture old gallery or reference images
    const existingList = await cdp.eval(`(() => {
      const urls = new Set();
      for (const v of document.querySelectorAll('video, video source')) {
        if (v.currentSrc) urls.add(v.currentSrc);
        if (v.src) urls.add(v.src);
      }
      for (const i of document.querySelectorAll('img')) {
        if (i.src) urls.add(i.src);
      }
      return [...urls];
    })()`).catch(() => [])
    const existingUrls = new Set(Array.isArray(existingList) ? existingList : [])
    capturedMedia.length = 0

    // Fill prompt & submit
    const fullPrompt = req.kind === 'video'
      ? `Generate a ${req.duration || 10}s ${req.ratio || '16:9'} video: ${req.prompt}`
      : `Generate a ${req.ratio || '16:9'} image: ${req.prompt}`

    const submitted = await cdp.eval(`(() => {
      const el = document.querySelector('textarea, [contenteditable="true"], input[type="text"]');
      if (!el) return false;
      el.focus();
      if ('value' in el) {
        const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el), 'value')?.set;
        if (setter) setter.call(el, ${JSON.stringify(fullPrompt)});
        else el.value = ${JSON.stringify(fullPrompt)};
        el.dispatchEvent(new Event('input', { bubbles: true }));
      } else {
        el.textContent = ${JSON.stringify(fullPrompt)};
        el.dispatchEvent(new InputEvent('input', { bubbles: true }));
      }
      const btn = document.querySelector('button[type="submit"], button[aria-label*="Send"], button[aria-label*="Generate"]');
      if (btn && !btn.disabled) { btn.click(); return true; }
      el.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', bubbles: true }));
      return true;
    })()`)

    if (!submitted) {
      throw Object.assign(new Error('未在 Muse 页面找到输入框，页面结构可能已更新'), { kind: 'transient' })
    }

    // Wait for newly generated media element or network capture
    let mediaUrl = ''
    const existingJson = JSON.stringify([...existingUrls])
    while (Date.now() < deadline) {
      await sleep(3000)
      const status = await cdp.eval(`(() => {
        const seen = new Set(${existingJson});
        const txt = (document.body?.innerText || '').toLowerCase();
        if (txt.includes('rate limit') || txt.includes('too many requests') || txt.includes('quota exceeded')) {
          return { err: 'rate_limit', msg: 'Muse 账号触发频率或额度限制' };
        }
        if (txt.includes('content policy') || txt.includes('safety filter') || txt.includes('violates')) {
          return { err: 'fatal', msg: '提示词触发 Muse 内容安全限制' };
        }
        if (${JSON.stringify(req.kind)} === 'video') {
          const v = [...document.querySelectorAll('video, video source')]
            .map(e => e.currentSrc || e.src)
            .filter(u => u && !seen.has(u))
            .pop();
          if (v) return { url: v };
          // Try clicking lazy video cover card if present
          const cover = document.querySelector('[data-media-type="video"], .video-card, [aria-label*="Play"]');
          if (cover) cover.click();
        } else {
          const imgs = [...document.querySelectorAll('img')]
            .filter(i => i.naturalWidth >= 512 && i.src && !i.src.startsWith('data:image/svg') && !seen.has(i.src));
          if (imgs.length) return { url: imgs[imgs.length - 1].src };
        }
        return {};
      })()`)

      if (status?.err) {
        throw Object.assign(new Error(status.msg), { kind: status.err })
      }
      if (status?.url) { mediaUrl = status.url; break }
      const freshNet = [...capturedMedia].reverse().find(u => u && !existingUrls.has(u))
      if (freshNet) { mediaUrl = freshNet; break }
    }

    if (!mediaUrl) {
      throw Object.assign(new Error('等待 Muse 生成媒体超时'), { kind: 'transient' })
    }

    // Download media from inside authenticated browser context if blob:/data: or moderate-sized asset
    let savedPath = ''
    if (req.output_path) {
      const b64 = await cdp.eval(`(async () => {
        const r = await fetch(${JSON.stringify(mediaUrl)}, { credentials: 'include' });
        if (!r.ok) return null;
        const len = Number(r.headers.get('content-length') || 0);
        const isHttp = /^https?:/i.test(${JSON.stringify(mediaUrl)});
        if (isHttp && len > 25 * 1024 * 1024) return null;
        const buf = await r.arrayBuffer();
        if (isHttp && buf.byteLength > 25 * 1024 * 1024) return null;
        const bytes = new Uint8Array(buf);
        let bin = '';
        for (let i = 0; i < bytes.length; i += 8192) {
          bin += String.fromCharCode(...bytes.subarray(i, i + 8192));
        }
        return btoa(bin);
      })()`).catch(() => null)
      if (b64) {
        fs.mkdirSync(path.dirname(req.output_path), { recursive: true })
        fs.writeFileSync(req.output_path, Buffer.from(b64, 'base64'))
        savedPath = req.output_path
      }
    }

    const jar = await cdp.send('Network.getCookies', { urls: [baseUrl] }).catch(() => ({ cookies: [] }))
    const updatedCookies = (jar.cookies || []).map(c => `${c.name}=${c.value}`).join('; ')
    return { ok: true, media_url: mediaUrl, saved_path: savedPath, cookies: updatedCookies }
  } finally {
    browser.cleanup()
  }
}

try {
  const raw = await readStdin()
  const req = JSON.parse(raw)
  const out = await run(req)
  process.stdout.write(JSON.stringify(out))
} catch (err) {
  process.stdout.write(JSON.stringify({
    ok: false,
    error: err?.message || String(err),
    error_kind: err?.kind || 'transient',
  }))
  process.exit(1)
}
