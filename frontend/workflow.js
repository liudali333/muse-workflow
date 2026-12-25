'use strict'
const mini=$('#miniMap'),feed=$('#jobFeed'),compactScreen=matchMedia('(max-width: 850px)')
let mapFrame=0,projection,jobTab='all'
function scheduleMap(){
  if(!mapFrame)mapFrame=requestAnimationFrame(drawMap)
}
function roundRectPath(c,x,y,w,h,r){
  r=Math.min(r,w/2,h/2)
  c.beginPath()
  c.moveTo(x+r,y)
  c.arcTo(x+w,y,x+w,y+h,r)
  c.arcTo(x+w,y+h,x,y+h,r)
  c.arcTo(x,y+h,x,y,r)
  c.arcTo(x,y,x+w,y,r)
  c.closePath()
}
function mapHeaderColor(n){
  if(n.heading)return '#2a5678'
  if(n.kind==='image')return '#234a6e'
  if(n.kind==='video')return '#1d4d45'
  if(n.kind==='text')return '#4a3d27'
  if(n.kind==='output')return '#214c33'
  if(n.kind==='tailFrame')return '#363366'
  if(n.kind==='split')return '#1f4956'
  if(n.kind==='plan')return '#3b4a2b'
  if(n.kind.startsWith('load'))return '#3d2d61'
  return '#313746'
}
function drawMap(){
  mapFrame=0
  if($('#miniMapBox')?.hidden)return
  const w=mini.clientWidth,h=mini.clientHeight,r=devicePixelRatio||1
  if(!w||!h)return
  mini.width=w*r;mini.height=h*r
  const c=mini.getContext('2d')
  c.scale(r,r)
  const blocks=nodes.map((n,idx)=>{
    const card=cardOf(n)
    return {n,idx,card,x:n.x,y:n.y,w:card.offsetWidth,h:card.offsetHeight}
  })
  const grpList=typeof groups!=='undefined'&&Array.isArray(groups)?groups:[]
  projection=null
  if(!blocks.length){
    c.fillStyle='#8b95a7';c.font='12px system-ui';c.textAlign='center';c.fillText('添加节点后可预览与定位',w/2,h/2);return
  }
  const jobByNode=new Map()
  for(const j of (state?.jobs||[]))if(!jobByNode.has(j.node))jobByNode.set(j.node,j)
  const xs=[...blocks.map(b=>b.x),...grpList.map(g=>g.x)]
  const ys=[...blocks.map(b=>b.y),...grpList.map(g=>g.y)]
  const x2s=[...blocks.map(b=>b.x+b.w),...grpList.map(g=>g.x+g.w)]
  const y2s=[...blocks.map(b=>b.y+b.h),...grpList.map(g=>g.y+g.h)]
  const l=Math.min(...xs)-40,t=Math.min(...ys)-40
  const dx=Math.max(...x2s)+40-l,dy=Math.max(...y2s)+40-t
  const k=Math.min((w-16)/dx,(h-16)/dy,.32),ox=(w-dx*k)/2-l*k,oy=(h-dy*k)/2-t*k
  projection={blocks,k,ox,oy}
  c.save()
  c.translate(ox,oy);c.scale(k,k)

  // 0. Draw subtle translucent group backdrops (ComfyUI style)
  for(const g of grpList){
    c.save()
    roundRectPath(c,g.x,g.y,g.w,g.h,16)
    c.fillStyle=g.color||'#244A73'
    c.globalAlpha=.24
    c.fill()
    c.globalAlpha=.55
    c.strokeStyle=g.color||'#244A73'
    c.lineWidth=1.5/k
    c.stroke()
    c.restore()
  }

  // 1. Draw smooth Bezier cables matching main canvas ports (skipped when links are hidden to save CPU/memory)
  const byId=new Map(blocks.map(b=>[b.n.id,b]))
  if(!(typeof linksHidden!=='undefined'&&linksHidden))for(const b of blocks){
    for(const key of inputs(b.n)){
      const a=byId.get(key)
      if(!a)continue
      const sig=signalOf(a.n)
      const col=portColors[sig]||'#6cb6ff'
      const sx=a.x+a.w,sy=a.y+a.h/2
      const ex=b.x,ey=b.y+b.h/2+portOffset(b.n,sig)
      const bend=Math.max(50,Math.abs(sx-ex)*.46)
      const hi=selected.has(b.n.id)||selected.has(a.n.id)
      c.save()
      c.globalAlpha=selected.size&&!hi?.22:.88
      c.strokeStyle='#090b10'
      c.lineWidth=Math.max(3/k,6)
      c.beginPath();c.moveTo(sx,sy);c.bezierCurveTo(sx+bend,sy,ex-bend,ey,ex,ey);c.stroke()
      c.strokeStyle=col
      c.lineWidth=Math.max(1.5/k,3)
      c.beginPath();c.moveTo(sx,sy);c.bezierCurveTo(sx+bend,sy,ex-bend,ey,ex,ey);c.stroke()
      c.restore()
    }
  }

  // 2. Draw realistic miniature ComfyUI node cards
  for(const b of blocks){
    const {n,card,x,y,w:bw,h:bh}=b
    const job=jobByNode.get(n.id)
    const isSel=selected.has(n.id)
    const isRun=job&&['queued','running','poll'].includes(job.state)
    const rad=12

    // Card body
    roundRectPath(c,x,y,bw,bh,rad)
    c.fillStyle=n.heading?'#1e364d':'#1f232c'
    c.fill()

    // Colored ComfyUI header strip
    const headH=Math.min(34,bh)
    c.save()
    roundRectPath(c,x,y,bw,bh,rad)
    c.clip()
    c.fillStyle=mapHeaderColor(n)
    c.fillRect(x,y,bw,headH)
    c.fillStyle='rgba(0,0,0,.35)'
    c.fillRect(x,y+headH-1,bw,1.5)

    // Header status LED + title skeleton bar
    const ledColor=isRun?'#38bdf8':job?.state==='done'?'#4ade80':(job?.state==='failed'||job?.state==='review')?'#f87171':'#788296'
    c.fillStyle=ledColor
    c.beginPath();c.arc(x+16,y+headH/2,5,0,Math.PI*2);c.fill()
    c.fillStyle='rgba(235,242,255,.72)'
    roundRectPath(c,x+29,y+headH/2-4,Math.min(bw-52,118),8,4)
    c.fill()

    // Miniature real content preview inside node body
    const bodyY=y+headH+10,bodyH=bh-headH-20,bodyX=x+12,bodyW=bw-24
    if(!n.heading&&bodyH>16){
      const img=card?.querySelector('img')
      const vid=card?.querySelector('video')
      if(img&&img.complete&&img.naturalWidth>0){
        const boxH=Math.min(bodyH,150)
        roundRectPath(c,bodyX,bodyY,bodyW,boxH,8)
        c.fillStyle='#0d1016';c.fill()
        c.save();c.clip()
        const ratio=Math.min(bodyW/img.naturalWidth,boxH/img.naturalHeight)
        const iw=img.naturalWidth*ratio,ih=img.naturalHeight*ratio
        c.drawImage(img,bodyX+(bodyW-iw)/2,bodyY+(boxH-ih)/2,iw,ih)
        c.restore()
      }else if(vid){
        const boxH=Math.min(bodyH,130)
        roundRectPath(c,bodyX,bodyY,bodyW,boxH,8)
        c.fillStyle='#101520';c.fill()
        c.fillStyle='rgba(108,182,255,.75)'
        const cx=bodyX+bodyW/2,cy=bodyY+boxH/2,s=Math.min(18,boxH*.26)
        c.beginPath();c.moveTo(cx-s*.6,cy-s);c.lineTo(cx+s,cy);c.lineTo(cx-s*.6,cy+s);c.closePath();c.fill()
      }else if(n.kind==='text'||n.text){
        // Textarea inset box + prompt skeleton lines
        const boxH=Math.min(bodyH,96)
        roundRectPath(c,bodyX,bodyY,bodyW,boxH,7)
        c.fillStyle='#14171f';c.fill()
        c.fillStyle='rgba(195,208,230,.32)'
        const lineCount=Math.min(4,Math.max(2,Math.floor((boxH-12)/18)))
        for(let i=0;i<lineCount;i++){
          const lw=i===lineCount-1?bodyW*.58:bodyW*.84
          roundRectPath(c,bodyX+10,bodyY+12+i*18,lw,7,3)
          c.fill()
        }
      }else{
        // Model node parameter widget pills + CTA bar
        c.fillStyle='#14171f'
        roundRectPath(c,bodyX,bodyY,bodyW,22,6);c.fill()
        if(bodyH>46){
          roundRectPath(c,bodyX,bodyY+30,bodyW*.44,22,6);c.fill()
          c.fillStyle='rgba(124,182,255,.65)'
          roundRectPath(c,bodyX+bodyW*.5,bodyY+30,bodyW*.5,22,6);c.fill()
        }
      }
    }
    c.restore()

    // Crisp node outline
    roundRectPath(c,x,y,bw,bh,rad)
    c.strokeStyle=isSel?'#7ec3ff':isRun?'#4ade80':'#3b4252'
    c.lineWidth=(isSel||isRun?2.4:1.2)/k
    c.stroke()

    // Miniature colored input/output port sockets
    const pr=Math.max(3/k,6)
    for(const type of inlets(n)){
      const py=y+bh/2+portOffset(n,type)
      c.fillStyle='#0c0f15';c.beginPath();c.arc(x,py,pr+1.2/k,0,Math.PI*2);c.fill()
      c.fillStyle=portColors[type]||'#6cb6ff';c.beginPath();c.arc(x,py,pr,0,Math.PI*2);c.fill()
    }
    const outType=signalOf(n)
    if(outType){
      const py=y+bh/2
      c.fillStyle='#0c0f15';c.beginPath();c.arc(x+bw,py,pr+1.2/k,0,Math.PI*2);c.fill()
      c.fillStyle=portColors[outType]||'#6cb6ff';c.beginPath();c.arc(x+bw,py,pr,0,Math.PI*2);c.fill()
    }
  }

  // 3. ComfyUI camera viewport frame with corner accents
  const vx=-panX/z,vy=-panY/z,vw=board.clientWidth/z,vh=board.clientHeight/z
  c.fillStyle='rgba(108,182,255,.09)'
  c.fillRect(vx,vy,vw,vh)
  c.strokeStyle='rgba(126,195,255,.85)'
  c.lineWidth=1.5/k
  c.strokeRect(vx,vy,vw,vh)
  const tick=Math.min(18/k,vw*.18,vh*.18)
  c.strokeStyle='#ffffff'
  c.lineWidth=2.2/k
  c.beginPath()
  c.moveTo(vx,vy+tick);c.lineTo(vx,vy);c.lineTo(vx+tick,vy)
  c.moveTo(vx+vw-tick,vy);c.lineTo(vx+vw,vy);c.lineTo(vx+vw,vy+tick)
  c.moveTo(vx,vy+vh-tick);c.lineTo(vx,vy+vh);c.lineTo(vx+tick,vy+vh)
  c.moveTo(vx+vw-tick,vy+vh);c.lineTo(vx+vw,vy+vh);c.lineTo(vx+vw,vy+vh-tick)
  c.stroke()
  c.restore()
}
function toggleRail(show){
  $('#rail').hidden=!show
  $('#queue').setAttribute('aria-expanded',String(show))
  $('#queue').setAttribute('aria-pressed',String(show))
  if(show&&compactScreen.matches)toggleMap(false)
  scheduleMap()
}
function toggleMap(show){
  const box=$('#miniMapBox')
  if(!box)return
  box.hidden=!show
  $('#toggleMap')?.setAttribute('aria-pressed',String(show))
  if(show&&compactScreen.matches)toggleRail(false)
  if(show)scheduleMap()
}
function locate(n){
  if(compactScreen.matches)toggleRail(false)
  focusNode(n)
}
mini.onpointerdown=e=>{
  if(!projection||e.button)return
  const {blocks,k,ox,oy}=projection,r=mini.getBoundingClientRect()
  const pos=v=>[(v.clientX-r.left-ox)/k,(v.clientY-r.top-oy)/k]
  const center=v=>{
    const [x,y]=pos(v)
    panX=board.clientWidth/2-x*z;panY=board.clientHeight/2-y*z;paintView()
  }
  mini.setPointerCapture(e.pointerId)
  let moved=false
  mini.onpointermove=v=>{
    if(Math.hypot(v.clientX-e.clientX,v.clientY-e.clientY)>3)moved=true
    if(moved)center(v)
  }
  mini.onpointerup=v=>{
    const [x,y]=pos(v)
    const hit=blocks.find(b=>x>=b.x&&x<=b.x+b.w&&y>=b.y&&y<=b.y+b.h)
    if(!moved&&hit)locate(hit.n)
    else {center(v);if(compactScreen.matches)toggleRail(false)}
  }
  mini.onlostpointercapture=()=>{mini.onpointermove=mini.onpointerup=null}
}
new ResizeObserver(scheduleMap).observe(board)
new ResizeObserver(scheduleMap).observe(mini)
$('#mapFit').onclick=()=>{fitView()}
$('#closeMap').onclick=()=>toggleMap(false)
$('#toggleMap').onclick=()=>toggleMap($('#miniMapBox').hidden)
$('#hideRail').onclick=()=>toggleRail(false)
$('#queue').onclick=()=>toggleRail($('#rail').hidden)
toggleRail(false)
toggleMap(!compactScreen.matches)
compactScreen.onchange=()=>{if(compactScreen.matches){toggleRail(false);toggleMap(false)}}
$('#syncJobs').onclick=safe(()=>refresh(true))
const inProgress=j=>['queued','running','poll'].includes(j.state)
function previewJob(j){
  const m=document.createElement(j.kind==='image'?'img':j.kind)
  m.controls=true;m.autoplay=j.kind!=='image';m.playsInline=true
  m.onerror=()=>$('#viewer').textContent='无法读取文件，资源可能已过期'
  m.src=apiUrl('api.php?media='+j.id)
  $('#previewTitle').textContent=(j.kind==='audio'?'音频':labels[j.kind])+' · #'+j.id
  $('#viewer').replaceChildren(m)
  $('#preview').showModal()
}
$('#closePreview').onclick=()=>$('#preview').close()
$('#preview').onclose=()=>{$('#viewer video, #viewer audio')?.pause();$('#viewer').replaceChildren()}
function mergedTaskRow(j){
  const row=el('div',{class:'task mergedTask'})
  const top=el('div',{class:'jobTop'})
  row.append(top)
  const label='🎬 完整成片 · #'+j.id
  top.append(el('strong',{class:'mergedTitle'},label))
  top.append(el('small',{class:j.state},jobStateText[j.state]||j.state))
  if(j.prompt)row.append(el('div',{class:'excerpt',title:j.prompt},j.prompt))
  if(j.error)row.append(el('div',{class:'jobError'},j.error))
  if(j.state==='done'){
    const url=apiUrl('api.php?media='+j.id)
    const media=el('video')
    media.controls=true;media.preload='metadata';media.playsInline=true
    media.onerror=()=>media.replaceWith(el('small',{},'成片暂不可用'))
    media.src=url+'#t=0.001'
    const actions=el('div',{class:'jobActions'})
    btn(actions,'放大预览',()=>{media.pause?.();previewJob(j)},'sm')
    const ext=j.local_media&&j.local_media.includes('.')?('.'+j.local_media.split('.').pop()):'.mp4'
    actions.append(el('a',{href:url,download:'muse_full_'+j.id+ext},'下载完整成片'))
    row.append(media,actions)
  }
  return row
}
function workflowStatusRow(){
  const running=typeof autoRunning!=='undefined'&&autoRunning
  const merging=typeof mergingWorkflow!=='undefined'&&mergingWorkflow
  if(!running&&!merging)return null
  const row=el('div',{class:'task mergedTask mergedLive'})
  const top=el('div',{class:'jobTop'})
  const titleWrap=el('strong',{class:'mergedTitle liveTitleWrap'})
  titleWrap.append(el('span',{class:'cf-orb liveOrb','aria-hidden':'true'}),el('span',{},merging?'正在合并分镜成片':'工作流运行中'))
  top.append(titleWrap)
  top.append(el('small',{class:'running'},merging?'合并中':'进行中'))
  row.append(top)
  const prog=el('progress',{'aria-label':merging?'正在合并':'运行中'})
  const note=merging
    ?(typeof mergeStatusText!=='undefined'&&mergeStatusText?mergeStatusText:'正在将所有已完成分镜合并为完整成片…')
    :(typeof autoRunProgress!=='undefined'&&autoRunProgress.total?`第 ${autoRunProgress.step}/${autoRunProgress.total} 步 · ${autoRunProgress.label}（完成后自动合并成片）`:'工作流自动执行中，完成后将自动合并成片…')
  row.append(prog,el('div',{class:'excerpt'},note))
  return row
}
function renderJobs(){
  const jobs=(state?.jobs||[]).filter(j=>j.node==='merged')
  const liveRow=workflowStatusRow()
  const activeCount=(liveRow?1:0)+jobs.filter(inProgress).length
  const done=jobs.filter(j=>j.state==='done')
  $('#mapCount').textContent=nodes.length+' 个节点'
  $('#counts').textContent=(activeCount?activeCount+' 进行中 · ':'')+done.length+' 部成片'
  const qDot=$('#queueDot')
  if(qDot){
    qDot.hidden=!activeCount&&!done.length
    qDot.className=activeCount?'is-active':'is-done'
  }
  const rows=jobTab==='active'?jobs.filter(inProgress):jobTab==='done'?done:[...jobs.filter(inProgress),...jobs.filter(j=>!inProgress(j))]
  const old=new Map(Array.from(feed.children,a=>[a.dataset.key,a]))
  const keep=new Set()
  let idx=0
  if(liveRow&&(jobTab==='all'||jobTab==='active')){
    const liveKey='live:'+(typeof mergingWorkflow!=='undefined'&&mergingWorkflow?'m':'r')+':'+(typeof autoRunProgress!=='undefined'?autoRunProgress.step:0)+':'+(typeof mergeStatusText!=='undefined'?mergeStatusText:'')
    const existingLive=old.get(liveKey)||liveRow
    existingLive.dataset.key=liveKey;keep.add(existingLive)
    if(feed.children[idx]!==existingLive)feed.insertBefore(existingLive,feed.children[idx]||null)
    idx++
  }
  rows.forEach(j=>{
    const key=JSON.stringify(['merged',id,j.id,j.state,j.error,j.local_media,j.prompt])
    const row=old.get(key)||mergedTaskRow(j)
    row.dataset.key=key;keep.add(row)
    if(feed.children[idx]!==row)feed.insertBefore(row,feed.children[idx]||null)
    idx++
  })
  for(const row of old.values())if(!keep.has(row))row.remove()
  if(!idx){
    const msg=jobTab==='active'?'当前没有运行中的工作流':jobTab==='done'?'工作流全部完成后，自动合并的完整成片将展示在这里':'工作流完成后，分镜自动合并的完整成片将展示在这里（单个分镜素材请在左侧「资产」预览）'
    feed.replaceChildren(el('div',{class:'empty'},msg))
  }
}
for(const tab of document.querySelectorAll('#jobTabs button'))tab.onclick=()=>{
  jobTab=tab.dataset.tab
  for(const b of tab.parentNode.children)b.setAttribute('aria-pressed',String(b===tab))
  renderJobs();feed.scrollTop=0
}

function validateImportedGraph(list){
  const byId=new Map(list.map(n=>[n.id,n]))
  const color=new Map()
  function dfs(nid){
    color.set(nid,1)
    for(const k of inputs(byId.get(nid))){
      const st=color.get(k)||0
      if(st===1)throw Error('不能循环连接')
      if(st===0&&byId.has(k))dfs(k)
    }
    color.set(nid,2)
  }
  for(const n of list)if(!color.get(n.id))dfs(n.id)
  const savedNodes=nodes
  nodes=list
  try{
    for(const n of list){
      if(n.kind==='output'){
        const count=Math.max(1,inputs(n).length)
        if(!Number.isInteger(n.channel)||n.channel<0||n.channel>=count)n.channel=0
      }
      for(const k of inputs(n)){
        const a=byId.get(k)
        if(!a)throw Error('连线引用的节点不存在')
        checkConnection(a,n)
      }
    }
  }finally{nodes=savedNodes}
}
function importWorkflow(data){
  if(Array.isArray(data))data={nodes:data}
  if(Array.isArray(data?.nodes)&&!data.nodes.length)throw Error('工作流中没有节点')
  if(!data?.nodes?.[0]?.kind)return openStory(data)
  const source=data.nodes
  if(!Array.isArray(source)||source.length>40)throw Error('工作流最多支持 40 个节点')
  const edges=[]
  for(const n of source){
    if(typeof n.id!=='string'||!Array.isArray(inputs(n))||inputs(n).length>40)throw Error('节点或连线格式无效')
    for(const from of inputs(n))edges.push({from,to:n.id})
  }
  const list=makeStory({nodes:source.map(n=>({...n,type:n.kind,prompt:'',h:n.heading?46:n.h})),edges})
  list.forEach((n,i)=>{
    const a=source[i]
    n.ratio=['16:9','9:16','1:1'].includes(a.ratio)?a.ratio:'16:9'
    if(a.kind==='output'&&Number.isInteger(a.channel)&&a.channel>=0&&a.channel<Math.max(1,inputs(n).length))n.channel=a.channel
    if(a.generator===true)n.generator=true
    if(a.bypassed===true)n.bypassed=true
    if(Array.isArray(a.shots))n.shots=a.shots
    if(typeof a.splitKey==='string'&&a.splitKey.trim())n.splitKey=a.splitKey.trim()
    if(Number.isSafeInteger(a.assetNo))n.assetNo=a.assetNo
    if(!a.title)delete n.title
    if(Number.isSafeInteger(a.modelId)&&a.modelId>0)n.modelId=a.modelId
    n.duration=(Number.isInteger(a.duration)&&a.duration>=1&&a.duration<=30)?a.duration:10
    if(!a.w)delete n.w
    if(!a.h)delete n.h
  })
  validateImportedGraph(list)
  beginTab()
  stamp++;nodes=list;if(typeof loadGroupsFromData==='function')loadGroupsFromData(source,data.groups);id=version=0;dirty=true;selected.clear();state.jobs=[]
  $('#title').value=typeof data.title==='string'&&new TextEncoder().encode(data.title).length<=80&&data.title.trim()?data.title:'导入的工作流'
  $('#shared').checked=false
  $('#modal').close();draw();fitView();syncTabs()
  toast('已导入工作流，点击保存写入个人工作流库')
}
$('#importFlow').onclick=()=>$('#flowFile').click()
$('#flowFile').onchange=safe(async e=>{
  const file=e.target.files[0];e.target.value=''
  if(!file)return
  try{
    if(file.size>2000000)throw Error('文件超过 2 MB')
    importWorkflow(JSON.parse((await file.text()).replace(/^\uFEFF/,'')))
  }catch(err){toast('导入失败：'+err.message)}
})
$('#exportFlow').onclick=()=>{
  if(!nodes.length)return toast('请先添加节点')
  const title=$('#title').value
  if(typeof syncGroupsIntoNodes==='function')syncGroupsIntoNodes(nodes)
  const payload={title,nodes,groups:typeof groups!=='undefined'?groups:[]}
  const url=URL.createObjectURL(new Blob([JSON.stringify(payload,(k,v)=>['assetId','filename','frameInput','frameSource'].includes(k)?undefined:v,2)],{type:'application/json'}))
  el('a',{href:url,download:(title||'工作流')+'.json'}).click()
  setTimeout(()=>URL.revokeObjectURL(url),1000)
}
$("#auth").showModal()
safe(async()=>{
  await refresh()
  if(state){
    $("#auth").close()
    if(!await restoreWorkspace()){beginTab();fresh(true);dirty=false;syncTabs()}
    document.addEventListener('visibilitychange',()=>{
      clearTimeout(pollTimer)
      if(!document.hidden)pollState()
    })
  }
})()
