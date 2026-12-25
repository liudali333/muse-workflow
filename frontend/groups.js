'use strict'
// ComfyUI-style Node Groups, Bypass (Ctrl+B), and Storyboard Segment Switches.
const GROUP_COLORS = ['#244A73', '#235347', '#5a4526', '#4b3563', '#6b3340', '#394652']
let groups = []

function sanitizeGroups(raw) {
  if (!Array.isArray(raw)) return []
  const seen = new Set()
  const out = []
  for (const g of raw) {
    if (!g || typeof g !== 'object') continue
    const id = typeof g.id === 'string' && /^g[a-z0-9_-]{1,36}$/i.test(g.id) ? g.id : 'g' + crypto.randomUUID().replaceAll('-', '').slice(0, 12)
    if (seen.has(id)) continue
    seen.add(id)
    const x = Number(g.x), y = Number(g.y), w = Number(g.w), h = Number(g.h)
    if (![x, y, w, h].every(Number.isFinite)) continue
    out.push({
      id,
      title: String(g.title || '分组').trim().slice(0, 48) || '分组',
      x: Math.max(-10000, Math.min(10000, Math.round(x))),
      y: Math.max(-10000, Math.min(10000, Math.round(y))),
      w: Math.max(220, Math.min(8000, Math.round(w))),
      h: Math.max(160, Math.min(6000, Math.round(h))),
      color: typeof g.color === 'string' && /^#[0-9a-fA-F]{6}$/.test(g.color) ? g.color : GROUP_COLORS[out.length % GROUP_COLORS.length],
    })
    if (out.length >= 24) break
  }
  return out
}

function loadGroupsFromData(nodeList, explicitGroups = null) {
  const src = Array.isArray(explicitGroups) ? explicitGroups : (Array.isArray(nodeList?.[0]?.groups) ? nodeList[0].groups : [])
  groups = sanitizeGroups(src)
}

function syncGroupsIntoNodes(nodeList = nodes) {
  if (!Array.isArray(nodeList) || !nodeList.length) return
  for (let i = 1; i < nodeList.length; i++) {
    if (nodeList[i] && Object.hasOwn(nodeList[i], 'groups')) delete nodeList[i].groups
  }
  if (groups.length) nodeList[0].groups = sanitizeGroups(groups)
  else delete nodeList[0].groups
}

function nodesInGroup(g) {
  return nodes.filter(n => {
    const card = cardOf(n)
    const nw = card?.offsetWidth || n.w || 278
    const nh = card?.offsetHeight || n.h || 180
    const cx = n.x + nw / 2
    const cy = n.y + nh / 2
    return cx >= g.x && cx <= g.x + g.w && cy >= g.y && cy <= g.y + g.h
  })
}

function isGroupBypassed(g) {
  const members = nodesInGroup(g)
  return members.length > 0 && members.every(n => !!n.bypassed)
}

function applyBypassVisuals() {
  for (const n of nodes) {
    const card = cardOf(n)
    if (!card) continue
    const off = !!n.bypassed
    card.classList.toggle('bypassed', off)
    const titleEl = card.querySelector('section b')
    if (titleEl) {
      let tag = titleEl.querySelector('.bypassBadge')
      if (off && !tag) {
        tag = el('span', { class: 'bypassBadge' }, '已跳过')
        titleEl.append(tag)
      } else if (!off && tag) {
        tag.remove()
      }
    }
    const goBtn = card.querySelector('.row .go')
    if (goBtn) {
      if (off) {
        if (!goBtn.dataset.origLabel) goBtn.dataset.origLabel = goBtn.textContent
        goBtn.textContent = '已跳过'
        goBtn.disabled = true
      } else if (goBtn.dataset.origLabel) {
        goBtn.textContent = goBtn.dataset.origLabel
        delete goBtn.dataset.origLabel
        goBtn.disabled = false
      }
    }
  }
  renderGroupSwitches()
}

function setNodesBypass(targetNodes, bypassed, silent = false) {
  if (!targetNodes.length) return
  for (const n of targetNodes) {
    if (bypassed) n.bypassed = true
    else delete n.bypassed
  }
  const was = dirty
  dirty = true
  applyBypassVisuals()
  renderGroups()
  lines()
  if (!was && typeof syncTabs === 'function') syncTabs()
  else if (typeof syncTabs === 'function') syncTabs()
  if (!silent) {
    toast(bypassed ? `已跳过 ${targetNodes.length} 个节点（Ctrl+B 可重新启用）` : `已启用 ${targetNodes.length} 个节点`)
  }
}

function toggleSelectedBypass() {
  const targets = nodes.filter(n => selected.has(n.id))
  if (!targets.length) return toast('请先选中节点后再按 Ctrl+B 跳过/启用')
  const shouldBypass = targets.some(n => !n.bypassed)
  setNodesBypass(targets, shouldBypass)
}

function toggleGroupBypass(g) {
  const members = nodesInGroup(g)
  if (!members.length) return toast(`分组「${g.title}」内暂无节点`)
  const shouldBypass = !members.every(n => !!n.bypassed)
  setNodesBypass(members, shouldBypass, true)
  toast(`分组「${g.title}」已${shouldBypass ? '跳过' : '启用'}（${members.length} 个节点）`)
}

function focusGroup(g) {
  const padX = 96, padY = 120
  z = Math.max(.12, Math.min(1, (board.clientWidth - padX) / g.w, (board.clientHeight - padY) / g.h))
  panX = (board.clientWidth - g.w * z) / 2 - g.x * z
  panY = (board.clientHeight - g.h * z) / 2 - g.y * z
  paintView()
  if (typeof compactScreen !== 'undefined' && compactScreen.matches) toggleRail(false)
}

function createGroupFromSelection(defaultName = '') {
  const targets = nodes.filter(n => selected.has(n.id))
  let x, y, w, h
  if (targets.length) {
    const minX = Math.min(...targets.map(n => n.x))
    const minY = Math.min(...targets.map(n => n.y))
    const maxX = Math.max(...targets.map(n => n.x + (cardOf(n)?.offsetWidth || n.w || 278)))
    const maxY = Math.max(...targets.map(n => n.y + (cardOf(n)?.offsetHeight || n.h || 200)))
    x = Math.round(minX - 32)
    y = Math.round(minY - 64)
    w = Math.max(320, Math.round(maxX - minX + 64))
    h = Math.max(220, Math.round(maxY - minY + 96))
  } else {
    const area = board.getBoundingClientRect()
    w = 520; h = 360
    x = Math.round((area.width / 2 - panX) / z - w / 2)
    y = Math.round((area.height / 2 - panY) / z - h / 2)
  }
  const suggested = defaultName || `分镜 ${groups.length + 1}`
  const title = prompt('输入分组名称（如：分镜 1、人物设定）', suggested)
  if (title === null) return
  const cleanTitle = title.trim() || suggested
  const g = {
    id: 'g' + crypto.randomUUID().replaceAll('-', '').slice(0, 10),
    title: cleanTitle.slice(0, 48),
    x: Math.max(-10000, Math.min(10000, x)),
    y: Math.max(-10000, Math.min(10000, y)),
    w,
    h,
    color: GROUP_COLORS[groups.length % GROUP_COLORS.length],
  }
  groups.push(g)
  dirty = true
  renderGroups()
  scheduleMap()
  syncTabs()
  toast(`已创建分组「${g.title}」`)
}

function createGroupAt(wx, wy) {
  const suggested = `分镜 ${groups.length + 1}`
  const title = prompt('输入分组名称', suggested)
  if (title === null) return
  const g = {
    id: 'g' + crypto.randomUUID().replaceAll('-', '').slice(0, 10),
    title: (title.trim() || suggested).slice(0, 48),
    x: Math.max(-10000, Math.min(10000, Math.round(wx - 40))),
    y: Math.max(-10000, Math.min(10000, Math.round(wy - 40))),
    w: 520,
    h: 360,
    color: GROUP_COLORS[groups.length % GROUP_COLORS.length],
  }
  groups.push(g)
  dirty = true
  renderGroups()
  scheduleMap()
  syncTabs()
  toast(`已新建分组「${g.title}」`)
}

function removeGroup(g) {
  groups = groups.filter(item => item.id !== g.id)
  dirty = true
  renderGroups()
  scheduleMap()
  syncTabs()
  toast(`已解散分组「${g.title}」（节点已保留）`)
}

function placeGroup(elBox, g) {
  Object.assign(elBox.style, {
    left: g.x + 'px',
    top: g.y + 'px',
    width: g.w + 'px',
    height: g.h + 'px',
  })
}

function renderGroups() {
  for (const old of stage.querySelectorAll('.nodeGroup')) old.remove()
  const svg = stage.querySelector('svg')
  for (const g of groups) {
    const members = nodesInGroup(g)
    const off = members.length > 0 && members.every(n => !!n.bypassed)
    const box = el('div', { class: 'nodeGroup' + (off ? ' bypassed' : ''), 'data-group-id': g.id })
    box.style.setProperty('--group-color', g.color)
    placeGroup(box, g)

    const head = el('div', { class: 'groupHead' })
    const titleSpan = el('span', { class: 'groupTitle', title: '拖动移动整组 · 双击重命名' }, g.title)
    titleSpan.ondblclick = e => {
      e.stopPropagation()
      const next = prompt('修改分组名称', g.title)
      if (next !== null && next.trim()) {
        g.title = next.trim().slice(0, 48)
        dirty = true; renderGroups(); syncTabs()
      }
    }
    const countSpan = el('small', { class: 'groupCount' }, `${members.length} 节点`)
    const sw = el('button', {
      type: 'button',
      class: 'groupSwitch' + (off ? ' is-off' : ' is-on'),
      'aria-pressed': String(!off),
      title: off ? '点击启用整组节点' : '点击一键跳过整组节点（Ctrl+B）',
    }, off ? '已跳过' : '启用中')
    sw.onclick = e => { e.stopPropagation(); toggleGroupBypass(g) }

    const colBtn = el('button', { type: 'button', class: 'groupColorBtn', title: '切换分组配色', 'aria-label': '切换分组配色' })
    colBtn.style.background = g.color
    colBtn.onclick = e => {
      e.stopPropagation()
      const idx = GROUP_COLORS.indexOf(g.color)
      g.color = GROUP_COLORS[(idx + 1) % GROUP_COLORS.length]
      dirty = true; renderGroups(); syncTabs()
    }

    const delBtn = el('button', { type: 'button', class: 'groupDel', title: '解散分组（保留节点）', 'aria-label': '解散分组' }, '×')
    delBtn.onclick = e => { e.stopPropagation(); removeGroup(g) }

    head.append(titleSpan, countSpan, sw, colBtn, delBtn)
    head.onpointerdown = e => {
      if (e.target.closest('button') || e.button) return
      e.preventDefault(); e.stopPropagation()
      const moving = nodesInGroup(g).map(a => ({ a, x: a.x, y: a.y }))
      const gx = g.x, gy = g.y
      drag(e, (dx, dy) => {
        const u = Math.round(dx / z), v = Math.round(dy / z)
        if (!u && !v) return
        g.x = Math.max(-10000, Math.min(10000, gx + u))
        g.y = Math.max(-10000, Math.min(10000, gy + v))
        placeGroup(box, g)
        for (const item of moving) {
          item.a.x = Math.max(-10000, Math.min(10000, item.x + u))
          item.a.y = Math.max(-10000, Math.min(10000, item.y + v))
          place(item.a)
        }
        const was = dirty; dirty = true; if (!was) syncTabs(); scheduleLines()
      }, () => { scheduleMap(); renderGroupSwitches() })
    }

    const handle = el('div', { class: 'groupResize', title: '拖动调整分组大小' })
    handle.onpointerdown = e => {
      if (e.button) return
      e.preventDefault(); e.stopPropagation()
      const sw0 = g.w, sh0 = g.h
      drag(e, (dx, dy) => {
        g.w = Math.max(220, Math.min(8000, Math.round(sw0 + dx / z)))
        g.h = Math.max(160, Math.min(6000, Math.round(sh0 + dy / z)))
        placeGroup(box, g)
        dirty = true
      }, () => { renderGroups(); scheduleMap(); syncTabs() })
    }

    box.append(head, handle)
    if (svg) stage.insertBefore(box, svg)
    else stage.prepend(box)
  }
  renderGroupSwitches()
}

function renderGroupSwitches() {
  // Right-rail group switch panel removed; shot switches live inside the Plan node and canvas group headers.
}

// Ctrl+B / Cmd+B shortcut to toggle bypass on selected nodes (ComfyUI convention)
document.addEventListener('keydown', e => {
  if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'b'
      && !document.querySelector('dialog[open]')
      && !e.target.closest('input,textarea,select,[contenteditable=true]')) {
    e.preventDefault()
    toggleSelectedBypass()
  }
})

$('#groupBtn')?.addEventListener('click', () => createGroupFromSelection())
$('#bypassBtn')?.addEventListener('click', () => toggleSelectedBypass())

// --- Automatic Sequential Workflow Pipeline Runner & Auto-Merge ---
let autoRunning = false
let autoAbort = false
let mergingWorkflow = false
let mergeStatusText = ''
let autoRunProgress = { step: 0, total: 0, label: '' }

function isRunnableStep(n) {
  if (!n || n.bypassed || n.heading) return false
  return isWriter(n) || n.kind === 'split' || n.kind === 'image' || n.kind === 'video' || n.kind === 'tailFrame'
}

function buildAutoPipeline() {
  const byId = new Map(nodes.map(n => [n.id, n]))
  const indeg = new Map()
  const adj = new Map()
  for (const n of nodes) {
    indeg.set(n.id, 0)
    adj.set(n.id, [])
  }
  for (const n of nodes) {
    for (const k of inputs(n)) {
      const src = relaySource(byId.get(k))
      if (!src || src.id === n.id || !byId.has(src.id)) continue
      adj.get(src.id).push(n.id)
      indeg.set(n.id, (indeg.get(n.id) || 0) + 1)
    }
  }
  const ready = nodes.filter(n => indeg.get(n.id) === 0)
  const sortReady = () => ready.sort((a, b) => (a.x - b.x) || (a.y - b.y))
  sortReady()
  const ordered = []
  while (ready.length) {
    const cur = ready.shift()
    ordered.push(cur)
    for (const nextId of adj.get(cur.id) || []) {
      const d = indeg.get(nextId) - 1
      indeg.set(nextId, d)
      if (d === 0) {
        ready.push(byId.get(nextId))
        sortReady()
      }
    }
  }
  // Drop bypassed nodes and nodes whose direct required upstream media/video/split step is bypassed
  const skipped = new Set(nodes.filter(n => n.bypassed).map(n => n.id))
  const steps = []
  for (const n of ordered) {
    if (skipped.has(n.id)) continue
    const upstreamSkipped = inputs(n).some(k => {
      const src = relaySource(byId.get(k))
      if (!src) return false
      if (!skipped.has(src.id)) return false
      // If a required upstream video/image/tailFrame/writer/split is skipped, skip dependent step too
      return src.kind === 'video' || src.kind === 'image' || src.kind === 'tailFrame' || isWriter(src) || src.kind === 'split'
    })
    if (upstreamSkipped) {
      skipped.add(n.id)
      continue
    }
    if (isRunnableStep(n)) steps.push(n)
  }
  return steps
}

function collectCompletedShotVideos() {
  const orderedVideos = buildAutoPipeline().filter(n => n.kind === 'video')
  const seen = new Set(orderedVideos.map(n => n.id))
  for (const n of nodes.filter(v => v.kind === 'video' && !v.bypassed && !seen.has(v.id)).sort((a, b) => (a.x - b.x) || (a.y - b.y))) {
    orderedVideos.push(n)
  }
  const jobs = state?.jobs || []
  const clips = []
  for (const v of orderedVideos) {
    const j = jobs.find(item => item.node === v.id && item.kind === 'video' && item.state === 'done')
    if (j) clips.push({ node: v, job: j })
  }
  return clips
}

async function mergeClipsInBrowser(jobIds, ratio, totalDuration, title) {
  if (typeof MediaRecorder === 'undefined') {
    throw Error('服务器未安装 ffmpeg，且当前浏览器不支持前端视频合成')
  }
  const dims = ratio === '9:16' ? [720, 1280] : ratio === '1:1' ? [720, 720] : [1280, 720]
  const canvas = document.createElement('canvas')
  canvas.width = dims[0]; canvas.height = dims[1]
  const ctx = canvas.getContext('2d')
  const mimeCandidates = ['video/mp4;codecs=avc1', 'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm']
  const mimeType = mimeCandidates.find(m => MediaRecorder.isTypeSupported(m)) || ''
  const stream = canvas.captureStream(24)
  const chunks = []
  const rec = new MediaRecorder(stream, mimeType ? { mimeType, videoBitsPerSecond: 4500000 } : undefined)
  rec.ondataavailable = e => { if (e.data && e.data.size > 0) chunks.push(e.data) }
  const stopped = new Promise(resolve => { rec.onstop = resolve })
  rec.start(500)

  for (let i = 0; i < jobIds.length; i++) {
    mergeStatusText = `浏览器端正在合成第 ${i + 1}/${jobIds.length} 段分镜…`
    if (typeof renderJobs === 'function') renderJobs()
    const vid = document.createElement('video')
    vid.muted = true; vid.playsInline = true; vid.preload = 'auto'
    vid.src = apiUrl('api.php?media=' + jobIds[i])
    await new Promise((resolve, reject) => {
      vid.onloadedmetadata = resolve
      vid.onerror = () => reject(Error('读取分镜视频 #' + jobIds[i] + ' 失败'))
    })
    await vid.play()
    await new Promise((resolve, reject) => {
      let raf = 0
      const paint = () => {
        if (vid.ended) { cancelAnimationFrame(raf); resolve(); return }
        ctx.fillStyle = '#000'
        ctx.fillRect(0, 0, canvas.width, canvas.height)
        const sw = vid.videoWidth || canvas.width, sh = vid.videoHeight || canvas.height
        const scale = Math.min(canvas.width / sw, canvas.height / sh)
        const dw = sw * scale, dh = sh * scale
        ctx.drawImage(vid, (canvas.width - dw) / 2, (canvas.height - dh) / 2, dw, dh)
        raf = requestAnimationFrame(paint)
      }
      vid.onended = () => { cancelAnimationFrame(raf); resolve() }
      vid.onerror = () => { cancelAnimationFrame(raf); reject(Error('合成播放分镜 #' + jobIds[i] + ' 失败')) }
      paint()
    })
  }
  rec.stop()
  await stopped
  const ext = mimeType.includes('mp4') ? 'mp4' : 'webm'
  const blob = new Blob(chunks, { type: mimeType || 'video/webm' })
  mergeStatusText = '正在上传完整成片…'
  if (typeof renderJobs === 'function') renderJobs()
  const body = new FormData()
  body.append('asset', new File([blob], `merged.${ext}`, { type: blob.type }))
  const qs = `api.php?upload_merged=1&board=${encodeURIComponent(String(id))}&duration=${encodeURIComponent(String(totalDuration))}&title=${encodeURIComponent(title || '')}`
  const r = await fetch(apiUrl(qs), { method: 'POST', headers: { 'X-Muse': '1' }, credentials: API_BASE ? 'include' : 'same-origin', body })
  const v = await r.json()
  if (!r.ok) throw Error(v.error || '上传合并成片失败')
  return v
}

async function mergeWorkflowClips(manual = false) {
  if (mergingWorkflow) return toast('正在合并成片，请稍候…')
  if (!id) {
    if (manual) toast('请先保存并运行工作流后再合并成片')
    return false
  }
  const clips = collectCompletedShotVideos()
  if (!clips.length) {
    if (manual) toast('当前工作流暂无已完成的分镜视频可合并')
    return false
  }
  mergingWorkflow = true
  mergeStatusText = `正在自动合并 ${clips.length} 段分镜视频…`
  if (typeof renderJobs === 'function') renderJobs()
  try {
    const jobIds = clips.map(c => Number(c.job.id))
    const title = $('#title')?.value || '完整成片'
    const res = await api('merge_workflow_videos', { id, job_ids: jobIds, title })
    if (res?.needs_client_merge) {
      toast(res.reason || '切换浏览器端自动合成完整成片…')
      await mergeClipsInBrowser(res.job_ids || jobIds, res.ratio || '16:9', res.duration || clips.reduce((s, c) => s + Number(c.job.duration || 10), 0), res.title || title)
    }
    await refresh(true)
    if (typeof assetsLoaded !== 'undefined') {
      assetsLoaded = false
      if (typeof currentPanel !== 'undefined' && currentPanel === 'assets' && typeof loadAssets === 'function') loadAssets(true)
    }
    toast(`🎬 已自动合并 ${clips.length} 段分镜为完整成片，请在右侧任务列表查看`)
    return true
  } catch (err) {
    toast('合并成片失败：' + (err.message || String(err)))
    return false
  } finally {
    mergingWorkflow = false
    mergeStatusText = ''
    if (typeof renderJobs === 'function') renderJobs()
  }
}

function setRunAllButton(running, text = '▶ 运行工作流') {
  const b = $('#runAll')
  if (!b) return
  b.textContent = text
  b.classList.toggle('danger', running)
  b.classList.toggle('go', !running)
}

async function waitForNodeCompletion(nodeId, prevMaxId, stepLabel) {
  const deadline = Date.now() + 18 * 60 * 1000
  while (Date.now() < deadline) {
    if (autoAbort) throw Error('已手动停止自动运行')
    await new Promise(r => setTimeout(r, 2500))
    if (autoAbort) throw Error('已手动停止自动运行')
    await refresh(true)
    const job = (state?.jobs || []).find(j => j.node === nodeId && Number(j.id) > prevMaxId)
    if (!job) continue
    if (job.state === 'done') return job
    if (job.state === 'failed' || job.state === 'review') {
      throw Error(`${stepLabel} 未完成（${jobStateText[job.state] || job.state}）：${job.error || '请查看画布节点状态'}`)
    }
  }
  throw Error(`${stepLabel} 等待超时`)
}

async function runWorkflowAuto() {
  if (autoRunning) {
    autoAbort = true
    setRunAllButton(true, '正在停止…')
    toast('已请求停止，当前步骤结束后将不再进入下一步')
    return
  }
  if (busy || savingFlow) return toast('当前有任务正在提交，请稍候')
  if (typeof syncPlanDownstream === 'function') {
    for (const pn of nodes.filter(v => v.kind === 'plan' && !v.bypassed)) syncPlanDownstream(pn, true)
  }
  const steps = buildAutoPipeline()
  if (!steps.length) return toast('没有可运行的节点（可能全部已跳过或暂无生成节点）')

  const counts = { text: 0, split: 0, image: 0, video: 0, tailFrame: 0 }
  let estCost = 0
  const ownFree = Number(state?.own_pool?.usable || 0) > 0
  for (const s of steps) {
    if (isWriter(s)) { counts.text++; if (!(ownFree && !s.modelId)) estCost += Number(state?.prices?.text || 1) }
    else if (s.kind === 'split') counts.split++
    else if (s.kind === 'image') { counts.image++; if (!(ownFree && !s.modelId)) estCost += Number(state?.prices?.image || 1) }
    else if (s.kind === 'video') { counts.video++; if (!(ownFree && !s.modelId)) estCost += Number(s.duration || 10) }
    else if (s.kind === 'tailFrame') counts.tailFrame++
  }
  const summary = [
    counts.text ? `${counts.text} 个文字模型` : '',
    counts.split ? `${counts.split} 次自动分配` : '',
    counts.image ? `${counts.image} 个生图` : '',
    counts.video ? `${counts.video} 个生视频` : '',
    counts.tailFrame ? `${counts.tailFrame} 次提取尾帧` : '',
  ].filter(Boolean).join('、')
  const costNote = ownFree && estCost === 0 ? '使用您的专属号池免费（0 积分）' : `预计最多消耗 ${estCost} 积分（已跳过节点不执行）`
  const mergeNote = counts.video > 0 ? '\n全部完成后将自动合并各分镜视频并在任务列表展示完整成片。' : ''
  if (!await uiConfirm(`将按顺序自动执行 ${steps.length} 个步骤（${summary}），每步完成后自动进入下一步。${mergeNote}\n${costNote}。\n\n继续？`, { title: '确认执行工作流', okText: '开始执行' })) return

  autoRunning = true
  autoAbort = false
  autoRunProgress = { step: 0, total: steps.length, label: '准备中' }
  busy = true
  if (typeof renderJobs === 'function') renderJobs()
  try {
    for (let i = 0; i < steps.length; i++) {
      if (autoAbort) throw Error('已手动停止自动运行')
      const n = find(steps[i].id)
      if (!n || n.bypassed) continue
      const label = `#${nodes.indexOf(n) + 1} ${nodeTitle(n)}`
      autoRunProgress = { step: i + 1, total: steps.length, label }
      setRunAllButton(true, `⏹ 运行中 ${i + 1}/${steps.length} · 停止`)
      if (typeof renderJobs === 'function') renderJobs()
      toast(`正在执行 (${i + 1}/${steps.length})：${label}`)

      if (n.kind === 'split') {
        syncTextResults()
        applySplitDispatch(n, true)
        renderOutputs()
        await save()
        continue
      }

      if (n.kind === 'tailFrame') {
        const ok = await extractTailFrame(n)
        if (!ok) throw Error(`${label} 提取尾帧失败`)
        await save()
        continue
      }

      // Server generation step: text writer / image / video
      await save()
      const prevMaxId = Math.max(0, ...(state?.jobs || []).map(j => Number(j.id) || 0))
      const q = await api('quote', { node: n.id })
      await api('run', { node: n.id, token: crypto.randomUUID(), cost: q.cost })
      await refresh(true)
      await waitForNodeCompletion(n.id, prevMaxId, label)
      syncTextResults()
      if (typeof assetsLoaded !== 'undefined') assetsLoaded = false
      if (dirty) await save()
    }
    if (counts.video > 0 && !autoAbort) {
      setRunAllButton(true, '🎬 正在自动合并成片…')
      await mergeWorkflowClips(false)
    } else {
      toast(`✅ 工作流全部 ${steps.length} 个步骤已自动运行完成！`)
    }
  } catch (err) {
    toast(err.message || String(err))
  } finally {
    autoRunning = false
    autoAbort = false
    autoRunProgress = { step: 0, total: 0, label: '' }
    busy = false
    setRunAllButton(false, '▶ 运行工作流')
    await refresh(true).catch(() => {})
    if (typeof renderJobs === 'function') renderJobs()
  }
}

$('#runAll')?.addEventListener('click', () => runWorkflowAuto())
$('#mergeNow')?.addEventListener('click', () => mergeWorkflowClips(true))

