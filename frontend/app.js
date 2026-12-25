'use strict'
const $=s=>document.querySelector(s), stage=$('#stage'), side=$('aside'), poolBody=$('#poolBody')
const API_BASE=(window.MUSE_API_BASE||'').replace(/\/+$/,'')
const apiUrl=path=>API_BASE?`${API_BASE}/${path.replace(/^\/+/,'')}`:path
const labels={text:'文本',plan:'分镜设计',split:'分镜分配',image:'图片',video:'视频',audio:'配音',timeline:'时间线',loadImage:'加载图片',loadAudio:'加载音频',loadVideo:'加载视频',output:'输出素材',tailFrame:'提取尾帧',subject:'角色'}
const statusText={active:'活跃',cooldown:'冷却中',invalid:'已失效',disabled:'已停用'}
const jobStateText={queued:'排队中',running:'生成中',poll:'渲染中',failed:'失败，积分已退',review:'待人工核对',done:'已完成'}
let nodes=[],id=0,version=0,state,link='',timer,busy=false,dirty=false,stamp=0
let poolTab='list', editingAcc=null
let linksHidden=localStorage.getItem('muse.linksHidden')==='1'

function toast(msg,tone=''){
  const host=$('#toast')
  if(!host)return
  const text=String(msg||'').trim()
  if(!text){host.replaceChildren();return}
  const kind=tone||(/失败|错误|无效|不足|超过|不可用|请先|未找到|不能|超时|过期/.test(text)?'err':/已|完成|成功|✅|🎬/.test(text)?'ok':'info')
  // Deduplicate identical consecutive toast text
  const prev=host.lastElementChild
  if(prev&&prev.dataset.text===text){prev.remove()}
  while(host.childElementCount>=3)host.firstElementChild.remove()
  const item=el('div',{class:'toastItem toast-'+kind,'data-text':text})
  item.append(el('span',{class:'toastDot','aria-hidden':'true'}),el('span',{class:'toastText'},text))
  const close=el('button',{type:'button',class:'toastClose','aria-label':'关闭提示'},'×')
  let t=0
  const dismiss=()=>{clearTimeout(t);item.remove()}
  const arm=()=>{clearTimeout(t);t=setTimeout(dismiss,kind==='err'?5600:4000)}
  close.onclick=dismiss
  item.onpointerenter=()=>clearTimeout(t)
  item.onpointerleave=arm
  item.append(close)
  host.append(item)
  arm()
}
function modalNote(msg,ok=false){
  const box=$('#modalNote')
  if(!box)return
  if(!msg){box.hidden=true;box.textContent='';return}
  box.textContent=msg
  box.style.background=ok?'#1d3d30':'#442330'
  box.style.borderColor=ok?'#357a5c':'#8a3a52'
  box.style.color=ok?'#b8f5d6':'#ffd2dc'
  box.hidden=false
}
const activeHandlers=new WeakSet(),safeFns=new WeakSet()
function safe(fn){
  if(safeFns.has(fn))return fn
  const wrapped=async e=>{
    const target=e?.currentTarget
    if(target instanceof HTMLButtonElement){
      if(activeHandlers.has(target))return
      activeHandlers.add(target)
      target.setAttribute('aria-busy','true')
    }
    try{await fn(e)}catch(err){
      if($('#auth').open) $('#error').textContent=err.message
      else if($('#modal')?.open) modalNote(err.message)
      else toast(err.message)
    }finally{
      if(target instanceof HTMLButtonElement){
        activeHandlers.delete(target)
        target.removeAttribute('aria-busy')
      }
    }
  }
  safeFns.add(wrapped)
  return wrapped
}
async function api(op,data={}){
  if(location.protocol==='file:')throw Error('请通过本地 HTTP 服务访问（如 php -S 127.0.0.1:8080 -t frontend backend/router.php）')
  const r=await fetch(apiUrl('api.php'),{method:'POST',headers:{'X-Muse':'1','Content-Type':'application/json'},credentials:API_BASE?'include':'same-origin',body:JSON.stringify({op,id,version,...data})})
  if(!r.headers.get('content-type')?.includes('application/json')) throw Error('PHP 服务不可用，请检查启动方式')
  const v=await r.json()
  if(!r.ok){
    if(v.error==='请登录'){
      if(state)rememberWorkspace()
      state=null;clearTimeout(pollTimer)
      if(!$('#auth').open)$('#auth').showModal()
    }
    throw Error(v.error||'请求失败')
  }
  return v
}
function jobExt(j){
  const m=String(j.local_media||'').match(/\.([a-z0-9]+)$/i)
  return m?'.'+m[1].toLowerCase():(j.kind==='video'?'.mp4':'.png')
}
function el(tag,attrs={},text=''){
  const node=document.createElement(tag)
  for(const [k,v] of Object.entries(attrs)){
    if(k==='class') node.className=v
    else if(k.startsWith('on') && typeof v==='function') node[k]=v
    else node.setAttribute(k,v)
  }
  if(text) node.textContent=text
  return node
}
function btn(parent,text,fn,cls=''){
  const b=document.createElement('button')
  b.textContent=text
  if(cls) b.className=cls
  b.onclick=safe(fn)
  parent.append(b)
  return b
}
function modal(title){
  side.replaceChildren()
  modalNote('')
  $('#heading').textContent=title
  $('#modal').showModal()
}
function uiConfirm(message,opts={}){
  const dlg=$('#confirmModal')
  if(!dlg)return Promise.resolve(window.confirm(message))
  $('#confirmTitle').textContent=opts.title||'确认操作'
  $('#confirmMsg').textContent=String(message||'')
  const okBtn=$('#confirmOk'),cancelBtn=$('#confirmCancel')
  okBtn.textContent=opts.okText||'确认'
  cancelBtn.textContent=opts.cancelText||'取消'
  okBtn.className=opts.danger?'danger':'go'
  return new Promise(resolve=>{
    const done=val=>{
      okBtn.onclick=null;cancelBtn.onclick=null;dlg.oncancel=null
      if(dlg.open)dlg.close()
      resolve(val)
    }
    okBtn.onclick=()=>done(true)
    cancelBtn.onclick=()=>done(false)
    dlg.oncancel=e=>{e.preventDefault();done(false)}
    if(!dlg.open)dlg.showModal()
    okBtn.focus({preventScroll:true})
  })
}
function uiPrompt(message,defaultValue='',opts={}){
  const dlg=$('#promptModal')
  if(!dlg)return Promise.resolve(window.prompt(message,defaultValue))
  $('#promptTitle').textContent=opts.title||'输入内容'
  $('#promptMsg').textContent=String(message||'')
  const input=$('#promptInput'),okBtn=$('#promptOk'),cancelBtn=$('#promptCancel'),form=$('#promptForm')
  input.value=String(defaultValue||'')
  input.placeholder=opts.placeholder||''
  input.maxLength=opts.maxLength||120
  okBtn.textContent=opts.okText||'保存'
  cancelBtn.textContent=opts.cancelText||'取消'
  return new Promise(resolve=>{
    const done=val=>{
      form.onsubmit=null;cancelBtn.onclick=null;dlg.oncancel=null
      if(dlg.open)dlg.close()
      resolve(val)
    }
    form.onsubmit=e=>{e.preventDefault();done(input.value)}
    cancelBtn.onclick=()=>done(null)
    dlg.oncancel=e=>{e.preventDefault();done(null)}
    if(!dlg.open)dlg.showModal()
    input.focus({preventScroll:true});input.select()
  })
}
function add(kind,x,y,text='',from=''){
  const n={id:'n'+crypto.randomUUID().replaceAll('-',''),kind,x,y,text,from,ratio:'16:9',duration:10}
  nodes.push(n)
  return n.id
}
function fresh(demo=false){
  stamp++;state.jobs=[];nodes=[];if(typeof groups!=='undefined')groups=[];id=version=0;dirty=false
  $('#shared').checked=false
  $('#title').value=demo?'海岸日记':'未命名工作流'
  if(demo){
    const t=add('text',44,92,'蓝调时刻，海边灯塔亮起，远处的海浪泛着银光，胶片摄影，柔和颗粒')
    const i=add('image',380,92,'',t)
    const t2=add('text',380,360,'镜头缓慢推近，海浪轻拍礁石')
    const v=add('video',716,92,'',i)
    setInputs(find(v),[t2,i])
  }
  draw();fitView()
}
const find=nid=>nodes.find(n=>n.id===nid)
let lineFrame=0
function scheduleLines(){
  if(linksHidden){scheduleMap();return}
  if(!lineFrame)lineFrame=requestAnimationFrame(()=>{lineFrame=0;lines()})
}
function lines(){
  if(lineFrame){cancelAnimationFrame(lineFrame);lineFrame=0}
  scheduleMap()
  const svg=$('#stage svg')
  if(!svg)return
  if(linksHidden){
    if(svg.childElementCount)svg.replaceChildren()
    svg.style.display='none'
    return
  }
  svg.style.display=''
  const ns=svg.namespaceURI
  const nodeMap=new Map(nodes.map(n=>[n.id,n]))
  const dims=new Map()
  for(const n of nodes){
    const c=cardOf(n)
    if(c)dims.set(n.id,{w:c.offsetWidth,h:c.offsetHeight})
  }
  const runningNodes=new Set((state?.jobs||[]).filter(j=>['queued','running','poll'].includes(j.state)).map(j=>j.node))
  const frag=document.createDocumentFragment()
  for(const n of nodes){
    const nd=dims.get(n.id)
    if(!nd)continue
    for(const source of inputs(n)){
      const a=nodeMap.get(source),ad=dims.get(source)
      if(!a||!ad)continue
      const signal=signalOf(a)
      const color=portColors[signal]||'#7c8aa5'
      const start=a.x+ad.w,dy=a.y+ad.h/2,y=n.y+nd.h/2+portOffset(n,signal)
      const d=Math.max(54,Math.abs(start-n.x)*.48)
      const pathD=`M${start} ${dy} C${start+d} ${dy} ${n.x-d} ${y} ${n.x} ${y}`
      const active=selected.has(n.id)||selected.has(a.id)
      const running=runningNodes.has(n.id)||runningNodes.has(a.id)
      const bypassed=!!n.bypassed||!!a.bypassed
      const dim=selected.size>0&&!active&&!running
      const g=document.createElementNS(ns,'g')
      g.setAttribute('class','wire'+(running?' wire-running':'')+(active?' wire-active':'')+(bypassed?' wire-bypassed':'')+(dim?' wire-dim':''))
      g.style.color=color
      const casing=document.createElementNS(ns,'path')
      casing.setAttribute('class','wire-casing')
      casing.setAttribute('d',pathD)
      const core=document.createElementNS(ns,'path')
      core.setAttribute('class','wire-core')
      core.setAttribute('stroke',color)
      core.setAttribute('d',pathD)
      const flow=document.createElementNS(ns,'path')
      flow.setAttribute('class','wire-flow')
      flow.setAttribute('stroke','#ffffff')
      flow.setAttribute('d',pathD)
      g.append(casing,core,flow)
      frag.append(g)
    }
  }
  svg.replaceChildren(frag)
}
function draw(){
  numberAssets()
  if(typeof syncAllAutoMatchedAssets==='function')syncAllAutoMatchedAssets({fromDraw:true,silentDirty:true})
  link='';highlightPorts()
  cards.disconnect()
  stage.innerHTML='<svg width="3400" height="3500" fill="none" stroke="#6cb8dc" stroke-width="2"></svg>'
  nodes.forEach((n,index)=>{
    const durVal=Number(n.duration)
    n.duration=(Number.isInteger(durVal)&&durVal>=1&&durVal<=30)?durVal:10
    const card=document.createElement('article')
    stage.append(card)
    card.id=n.id
    card.dataset.type=n.kind
    card.ondblclick=e=>{if(e.target.closest('section')&&!e.target.closest('button'))focusNode(n)}
    if(n.w)card.style.width=n.w+'px'
    cards.observe(card)
    card.onpointerdown=e=>{if(!selected.has(n.id)&&!e.shiftKey)selectNodes([n.id])}
    card.innerHTML='<section><b></b></section><textarea rows="4" placeholder="输入提示词"></textarea><div class="row"></div><footer></footer>'
    const h=card.querySelector('section'),ta=card.querySelector('textarea')
    place(n)
    const title=h.querySelector('b')
    title.textContent=nodeTitle(n)
    title.prepend(el('span',{class:'serial'},'#'+(index+1)))
    card.oncontextmenu=e=>nodeContext(e,n)
    h.onpointerdown=e=>moveNodes(e,n)
    renderPorts(h,n)
    if(n.kind==='image'||n.kind==='video'){
      const row=card.querySelector('div')
      const ratio=document.createElement('select')
      for(const v of ['16:9','9:16','1:1'])ratio.add(new Option(v,v))
      ratio.value=n.ratio
      ratio.onchange=()=>{const was=dirty;dirty=true;n.ratio=ratio.value;if(!was)syncTabs()}
      row.append(ratio)
      let runBtn
      if(n.kind==='video'){
        const wrap=el('label',{class:'durWrap',title:'视频时长 1–30 秒，每秒 1 积分'})
        const dur=el('input',{type:'number',min:'1',max:'30',step:'1',inputmode:'numeric',class:'durInput',value:String(n.duration||10),'aria-label':'视频时长（秒）'})
        const applyDur=(commit=false)=>{
          const raw=dur.value.trim()
          if(raw===''&&!commit)return
          const parsed=Math.round(Number(raw))
          const clamped=Number.isFinite(parsed)&&parsed>=1?Math.min(30,parsed):(commit?10:n.duration)
          n.duration=clamped
          if(commit)dur.value=String(clamped)
          if(runBtn)runBtn.textContent='运行 · '+n.duration+' 分'
          const was=dirty;dirty=true;if(!was)syncTabs()
        }
        dur.oninput=()=>applyDur(false)
        dur.onchange=dur.onblur=()=>applyDur(true)
        wrap.append(dur,el('span',{},'秒'))
        row.append(wrap)
      }
      const btnCost=n.kind==='video'?n.duration:state.prices[n.kind]
      runBtn=btn(row,'运行 · '+btnCost+' 分',()=>run(n),'go')
    }
    btn(h,'×',()=>removeNodes([n.id]))
    if(isModel(n)){
      ta.hidden=true
    }
    setupMaterial(n,card,ta)
    modelControl(n,card,ta)
    decorate(n,card,ta)
    ta.value=n.text
    ta.oninput=()=>{const was=dirty;dirty=true;n.text=ta.value;if(!was)syncTabs();if(n.kind==='text'){n.followJob=0;n.followSplit='';renderOutputs();syncTextResults()}}
    setupText(n,card,ta)
  })
  selectNodes([...selected].filter(find));if(typeof renderGroups==='function')renderGroups();if(typeof applyBypassVisuals==='function')applyBypassVisuals();lines();results()
  if(typeof activeFlow!=='undefined'&&activeFlow&&activeFlow.dirty!==dirty)syncTabs()
}
function results(){
  syncFrames();syncTextResults();renderJobs();scheduleMap();renderOutputs()
  let stateChanged=false
  for(const n of nodes){
    const card=cardOf(n)
    const f=$('#'+n.id+' footer')
    const j=state?.jobs.find(j=>j.node===n.id)
    if(card){
      const nextSt=j?j.state:''
      if((card.dataset.jobState||'')!==nextSt){
        if(nextSt)card.dataset.jobState=nextSt
        else delete card.dataset.jobState
        stateChanged=true
      }
    }
    if(!f)continue
    if(!j){if(f.dataset.key){f.dataset.key='';f.replaceChildren()}continue}
    const key=[j.id,j.state,j.attempts||0,j.error||'',j.account_name||'',j.local_media||'',j.state==='queued'?(state.worker_alive?'1':'0'):''].join('|')
    if(f.dataset.key===key)continue
    f.dataset.key=key
    f.replaceChildren()
    let summary='任务 '+j.id+' '+(jobStateText[j.state]||j.state)
    if(j.account_name) summary+=' · '+j.account_name
    if(j.attempts>1) summary+=' (第'+j.attempts+'次)'
    const head=el('div',{class:'row'})
    head.append(el('span',{},summary))
    if(j.state==='queued'){
      btn(head,'取消排队',async()=>{
        if(!await uiConfirm('取消排队中的任务 #'+j.id+' 并退还 '+j.cost+' 积分？',{title:'取消排队',okText:'确认取消',danger:true}))return
        await api('job_cancel',{id:j.id})
        toast('已取消排队，积分已退还')
        await refresh()
      },'sm danger')
    }else if(j.state==='failed'&&!n.bypassed&&(isWriter(n)||n.kind==='image'||n.kind==='video')){
      btn(head,'重试',()=>run(n),'sm')
    }
    f.append(head)
    if(j.state==='queued'&&state.worker_alive===false){
      f.append(el('div',{class:'err'},'未检测到 Worker 进程运行，请先启动 php backend/worker.php'))
    }
    if(j.error){
      f.append(el('div',{class:'err'},j.error))
    }
    if(j.state==='done'&&j.kind==='text'){textResult(f,j,n);continue}
    if(j.state==='done'){
      const mediaUrl=apiUrl('api.php?media='+j.id)
      const m=document.createElement(j.kind==='image'?'img':'video')
      if(j.kind==='video'){m.controls=true;m.preload='metadata'}
      else m.onload=()=>scheduleMap()
      m.src=mediaUrl
      m.onerror=()=>toast('媒体读取失败，资源可能已过期')
      f.append(m)
      const dl=el('a',{href:mediaUrl,download:'muse_'+j.id+jobExt(j)},'下载源文件')
      f.append(dl)
    }
  }
  if(stateChanged)scheduleLines()
}
let pollTimer, failures=0, polling=false, fullRefreshes=0
function schedulePoll(){
  clearTimeout(pollTimer)
  if(document.hidden || !state || polling)return
  const active=state.jobs.some(j=>['queued','running','poll'].includes(j.state))
  const delay=failures ? Math.min(60000,3000*2**failures) : active ? 3000 : 30000
  pollTimer=setTimeout(pollState,delay)
}
async function pollState(){
  if(fullRefreshes)return schedulePoll()
  if(document.hidden || polling || !state)return
  polling=true
  try{await refresh(true);failures=0}
  catch(err){if(!failures)toast(err.message);failures=Math.min(5,failures+1)}
  finally{polling=false;schedulePoll()}
}
async function refresh(compact=false){
  const s=++stamp,requestBoard=id
  if(!compact)fullRefreshes++
  let v
  try{v=await api('state',{compact})}
  finally{if(!compact)fullRefreshes--}
  if(s!==stamp||requestBoard!==id)return
  if(workspaceOwner&&v&&v.user.name!==workspaceOwner){
    rememberWorkspace();exitingFlow=true;location.reload();return
  }
  if(!v&&state)rememberWorkspace()
  if(compact && v && state){v.models=state.models;v.boards=state.boards;v.review=state.review;v.pay_tiers=state.pay_tiers}
  state=v
  if(!v){if(!$('#auth').open)$('#auth').showModal();return}
  $('#library').hidden=!v.user.admin||!v.review?.length
  $('#admin').hidden=!v.user.admin
  if(!compact)renderPanel()
  $('#adminLink').hidden=!v.user.admin
  $('#poolBtn').hidden=false
  const ownTotal=Number(v.own_pool?.total||0),ownActive=Number(v.own_pool?.active||0),ownUsable=Number(v.own_pool?.usable||0)
  if(v.user.admin && v.pool_stats){
    $('#poolBtn').textContent=`号池管理 (${v.pool_stats.active}/${v.pool_stats.total})`+(ownUsable>0?' · 自有免费':'')
  }else{
    $('#poolBtn').textContent=ownTotal>0?`我的号池 (${ownActive}/${ownTotal}${ownUsable>0?' · 免费':''})`:'＋ 我的号池'
  }
  $('#account').textContent=v.user.name+' · '+v.user.balance+' 积分'
  results()
  schedulePoll()
}
let savingFlow=false
async function save(copy=false){
  if(savingFlow)throw Error("正在保存")
  savingFlow=true
  try{
  if(typeof syncAllAutoMatchedAssets==='function')syncAllAutoMatchedAssets({live:true})
  if(nodes.length)nodes[0].view={z,panX,panY}
  if(typeof syncGroupsIntoNodes==='function')syncGroupsIntoNodes(nodes)
  const editTemplate=!copy&&$('#shared').checked&&!!state?.user?.admin&&id>0
  const payload={title:$('#title').value,nodes,shared:editTemplate,id:copy?0:id}
  const saved=await api('save',payload)
  if(id!==saved.id)state.jobs=[]
  id=saved.id;version=saved.version;dirty=false
  $('#shared').checked=editTemplate
  syncTabs();await refresh()
  }finally{savingFlow=false}
}
async function run(n){
  if(n.bypassed)return toast('该节点已设为跳过，按 Ctrl+B 或打开分组开关后再运行')
  if(typeof autoRunning!=='undefined'&&autoRunning)return toast('工作流正在自动顺序运行中，请先停止或等待完成')
  if(busy)return
  busy=true
  try{
    await save()
    if(dirty)throw Error('文本结果刚刚更新，请核对后重新运行')
    const q=await api('quote',{node:n.id})
    const tip=(q.reused_image?'（已复用上游历史图片）':'')+(q.with_image?'\n本次会把引用的图片发送给所选模型。':'')
    const refs=q.mentions?.length?'\n'+q.mentions.join('、')+' 仅作为文字标记，不发送音视频文件。':''
    const head=q.cost===0&&q.own_pool
      ?'使用您的专属 Muse 账号执行，本次免费（0 积分）。'
      :'执行已保存的工作流，共扣 '+q.cost+' 积分。'+(q.own_pool?'（其中默认 Muse 步骤走专属账号免费）':'')
    if(!await uiConfirm(head+tip+refs+'\n继续？',{title:q.cost===0?'确认执行（免费）':'确认扣除积分并执行',okText:q.cost===0?'免费执行':'确认扣 '+q.cost+' 积分'}))return
    await api('run',{node:n.id,token:crypto.randomUUID(),cost:q.cost})
    toast('任务已入队，号池正在调度执行')
    await refresh()
  }finally{busy=false}
}

$('#poolBtn').onclick=safe(async()=>{
  poolTab='list';editingAcc=null
  const titleEl=$('#poolModal h3')
  if(titleEl)titleEl.textContent=state?.user?.admin?'Muse 号池管理':'我的 Muse 号池（自有免费）'
  $('#poolModal').showModal()
  await renderPool()
})
$('#poolClose').onclick=()=>$('#poolModal').close()
$('#poolRefresh').onclick=safe(()=>renderPool())
$('#poolCheckAll').onclick=safe(async()=>{
  toast('正在批量测活/保活，请稍候…')
  const r=await api('pool_check_all')
  toast(`测活完成：共 ${r.checked} 个，有效 ${r.ok}，异常 ${r.failed}`)
  await renderPool();await refresh()
})

$('#library').onclick=safe(async()=>{
  await refresh()
  modal('待核对任务')
  if(state.review?.length){
    side.append(el('h4',{style:'margin:14px 0 6px'},'待人工核对任务'))
    for(const j of state.review){
      const box=el('div',{class:'rev-item'})
      const meta=`#${j.id} (${j.kind}) · ${j.cost} 积分`+(j.attempts>1?` · 第${j.attempts}次`:'')+(j.remote?` · 上游 ${j.remote}`:'')
      box.append(el('div',{},meta))
      if(j.error) box.append(el('small',{style:'color:#ff9dad'},j.error))
      const row=el('div',{class:'row'})
      btn(row,'重新入队',async()=>{
        await api('job_retry',{id:j.id})
        toast('任务 #'+j.id+' 已重新入队')
        $('#modal').close();await refresh()
      },'sm go')
      btn(row,'确认退款',async()=>{
        if(await uiConfirm('确认退还 '+j.cost+' 积分？',{title:'确认退款',okText:'确认退还',danger:true})){await api('refund',{id:j.id});$('#modal').close();await refresh()}
      },'sm danger')
      box.append(row)
      side.append(box)
    }
  }
})
let payPollTimer=0
function stopPayPoll(){clearInterval(payPollTimer);payPollTimer=0}
$('#pay').onclick=()=>{
  stopPayPoll()
  modal('微信扫码充值')
  const tiers=(state?.pay_tiers&&state.pay_tiers.length)?state.pay_tiers:[
    {yuan:10,points:100,label:''},
    {yuan:50,points:500,label:''},
    {yuan:100,points:1000,label:''},
  ]
  for(const t of tiers){
    const title=t.yuan+' 元 · '+t.points+' 积分'+(t.label?' · '+t.label:'')
    btn(side,title,async()=>{
      modalNote('')
      const res=await api('pay',{yuan:t.yuan})
      const url=typeof res==='string'?res:res.code_url
      const order=typeof res==='string'?'':(res.order||'')
      side.replaceChildren()
      side.append(el('div',{},'微信扫一扫支付 '+t.yuan+' 元（到账 '+t.points+' 积分），支付后余额自动更新'))
      if(order)side.append(el('small',{},'订单号：'+order))
      const q=document.createElement('div');q.id='qr';side.append(q)
      new QRCode(q,{text:url,width:190,height:190})
      if(order){
        const checkOrder=async(manual=false)=>{
          try{
            const st=await api('pay_status',{order})
            if(st.paid){
              stopPayPoll()
              $('#modal').close()
              toast('充值成功，已到账 '+st.points+' 积分')
              await refresh()
            }else if(manual){
              modalNote('订单暂未支付（'+st.trade_state+'），请稍候再试')
            }
          }catch(err){if(manual)modalNote(err.message)}
        }
        btn(side,'我已支付，立即查询',()=>checkOrder(true),'go')
        stopPayPoll()
        payPollTimer=setInterval(()=>{
          if(!$('#modal').open){stopPayPoll();return}
          checkOrder(false)
        },3500)
      }
    })
  }
}
$('#modal').onclose=stopPayPoll
$('#close').onclick=()=>$('#modal').close()
$('#save').onclick=safe(async()=>{await save();toast($('#shared').checked?'模板已保存':'已保存')})
document.addEventListener('keydown',e=>{
  if((e.ctrlKey||e.metaKey)&&!e.altKey&&e.key.toLowerCase()==='s'&&!document.querySelector('dialog[open]')){
    e.preventDefault()
    safe(async()=>{await save();toast($('#shared').checked?'模板已保存':'已保存')})()
  }
})
function syncLinksToggleBtn(){
  const b=$('#toggleLinks')
  if(!b)return
  b.setAttribute('aria-pressed',String(linksHidden))
  b.title=linksHidden?'显示连接线':'隐藏连接线（节省内存与渲染占用）'
}
function toggleLinksHidden(next=!linksHidden,notify=true){
  linksHidden=!!next
  try{localStorage.setItem('muse.linksHidden',linksHidden?'1':'0')}catch{}
  syncLinksToggleBtn()
  lines()
  if(notify)toast(linksHidden?'已隐藏连接线（关闭连线渲染以节省内存）':'已显示连接线')
}
syncLinksToggleBtn()
$('#toggleLinks')?.addEventListener('click',()=>toggleLinksHidden(!linksHidden,true))
$('#autoMatchBtn')?.addEventListener('click',safe(async()=>{
  if(typeof ensureAssetsLoaded==='function')await ensureAssetsLoaded(true)
  if(typeof autoMatchAssetsToLoadNodes==='function')autoMatchAssetsToLoadNodes({notify:true})
}))

// OTP signup code input cleanup (digits only, paste-friendly)
const otpInput=$('#signupFields input[name="code"]')
if(otpInput){
  otpInput.addEventListener('input',()=>{
    const clean=otpInput.value.replace(/\D+/g,'').slice(0,6)
    if(otpInput.value!==clean)otpInput.value=clean
  })
}

// Ctrl+K / Cmd+K Command Palette (cmdk + Kobra pattern)
function buildCommandItems(){
  const items=[]
  const centerWorld=()=>{
    const area=board.getBoundingClientRect()
    return [(area.width/2-panX)/z-130,(area.height/2-panY)/z-90]
  }
  items.push(
    {group:'快捷操作',label:'▶ 运行工作流',hint:'按拓扑顺序自动执行',kw:'run workflow 执行 运行',act:()=>typeof runWorkflowAuto==='function'&&runWorkflowAuto()},
    {group:'快捷操作',label:'自动匹配资产',hint:'按编号匹配资产库到加载节点',kw:'match asset 自动匹配 资产',act:async()=>{if(typeof ensureAssetsLoaded==='function')await ensureAssetsLoaded(true);if(typeof autoMatchAssetsToLoadNodes==='function')autoMatchAssetsToLoadNodes({notify:true})}},
    {group:'快捷操作',label:linksHidden?'显示连接线':'隐藏连接线（省内存）',hint:'切换 SVG 连线渲染',kw:'links wire hide show 连线 隐藏 显示',act:()=>toggleLinksHidden(!linksHidden,true)},
    {group:'快捷操作',label:'保存当前工作流',hint:'Ctrl+S',kw:'save 保存',act:async()=>{await save();toast($('#shared').checked?'模板已保存':'已保存')}},
    {group:'快捷操作',label:'适配画布全览',hint:'Fit',kw:'fit zoom 全览 适配',act:()=>typeof fitView==='function'&&fitView()},
    {group:'快捷操作',label:'＋ 新建分组框',hint:'批量移动与分镜开关',kw:'group 分组',act:()=>{const [wx,wy]=centerWorld();if(typeof createGroupAt==='function')createGroupAt(wx,wy)}},
  )
  if(typeof museTheme!=='undefined'){
    items.push({
      group:'外观与性能',
      label:museTheme.isStill()?'恢复胶片动态背景':'开启静态省电模式',
      hint:'遵循减少动态效果并暂停背景动效',
      kw:'motion still pause 动效 静态 省电',
      act:()=>{const s=museTheme.toggleStill();toast(s?'已开启静态省电模式（动效已暂停）':'已恢复胶片动态背景')},
    })
    const themePresets=[[6,'深海蓝 · Ocean Solitude'],[7,'银盐灰 · Silver Gelatin'],[1,'北欧冬 · Nordic Winter'],[2,'东京夜 · Tokyo Midnight']]
    for(const [idx,name] of themePresets){
      items.push({
        group:'外观与性能',
        label:(museTheme.getTheme()===idx?'✓ ':'')+'切换色板：'+name,
        hint:'Daly-ui 主题',
        kw:'theme palette color 色板 主题 '+name,
        act:()=>{museTheme.setTheme(idx);toast('已切换主题：'+name)},
      })
    }
  }
  if(typeof choices!=='undefined'){
    for(const [kind,title,help] of choices){
      items.push({
        group:'添加节点',
        label:'＋ '+title,
        hint:help,
        kw:'add node 添加 节点 '+title+' '+help+' '+kind,
        act:()=>{const [wx,wy]=centerWorld();if(typeof addAt==='function')addAt(kind,wx,wy)},
      })
    }
  }
  for(const b of (state?.boards||[]).filter(v=>Number(v.mine)&&!Number(v.shared)).slice(0,20)){
    items.push({
      group:'我的工作流',
      label:b.title,
      hint:'切换工作流',
      kw:'board workflow 工作流 '+b.title,
      act:()=>typeof openBoard==='function'&&openBoard(b,false),
    })
  }
  return items
}
function openCommandPalette(){
  const dlg=$('#cmdModal'),input=$('#cmdInput'),listEl=$('#cmdList')
  if(!dlg||!input||!listEl||!state)return
  let all=buildCommandItems(),shown=[],active=0
  const render=()=>{
    const q=input.value.trim().toLowerCase()
    shown=q?all.filter(it=>(it.label+' '+it.hint+' '+it.kw+' '+it.group).toLowerCase().includes(q)):all
    active=0
    listEl.replaceChildren()
    if(!shown.length){
      listEl.append(el('div',{class:'cmdEmpty'},'没有匹配的命令或节点'))
      return
    }
    let lastGroup=''
    shown.forEach((it,idx)=>{
      if(it.group!==lastGroup){
        lastGroup=it.group
        listEl.append(el('div',{class:'cmdGroup'},it.group))
      }
      const row=el('button',{type:'button',class:'cmdItem'+(idx===0?' active':''),role:'option','aria-selected':String(idx===0)})
      row.append(el('span',{class:'cmdLabel'},it.label),el('small',{class:'cmdHint'},it.hint||''))
      row.onclick=safe(async()=>{dlg.close();await it.act()})
      row.onpointermove=()=>{
        if(active===idx)return
        const opts=listEl.querySelectorAll('.cmdItem')
        opts[active]?.classList.remove('active')
        opts[active]?.setAttribute('aria-selected','false')
        active=idx
        opts[active]?.classList.add('active')
        opts[active]?.setAttribute('aria-selected','true')
      }
      listEl.append(row)
    })
  }
  input.value=''
  input.oninput=render
  input.onkeydown=e=>{
    const opts=listEl.querySelectorAll('.cmdItem')
    if(e.key==='Escape'){e.preventDefault();dlg.close();return}
    if(!opts.length)return
    if(e.key==='ArrowDown'||e.key==='ArrowUp'){
      e.preventDefault()
      opts[active]?.classList.remove('active')
      opts[active]?.setAttribute('aria-selected','false')
      active=(active+(e.key==='ArrowDown'?1:-1)+opts.length)%opts.length
      opts[active]?.classList.add('active')
      opts[active]?.setAttribute('aria-selected','true')
      opts[active]?.scrollIntoView({block:'nearest'})
    }else if(e.key==='Enter'){
      e.preventDefault()
      opts[active]?.click()
    }
  }
  dlg.onclick=e=>{if(e.target===dlg)dlg.close()}
  render()
  if(!dlg.open)dlg.showModal()
  input.focus({preventScroll:true})
}
document.addEventListener('keydown',e=>{
  if((e.ctrlKey||e.metaKey)&&!e.altKey&&e.key.toLowerCase()==='k'){
    if($('#auth')?.open)return
    e.preventDefault()
    const dlg=$('#cmdModal')
    if(dlg?.open)dlg.close()
    else openCommandPalette()
  }
})
$('#exit').onclick=safe(async()=>{guardFlow();if(unsavedFlows()&&!await uiConfirm('退出将丢失所有标签中未保存的修改，确定退出？',{title:'确认退出',okText:'确认退出',danger:true}))return;await api('logout');clearWorkspace();location.reload()})
$('#auth').oncancel=e=>e.preventDefault()
$('#title').oninput=$('#shared').onchange=()=>{dirty=true;syncTabs()}
