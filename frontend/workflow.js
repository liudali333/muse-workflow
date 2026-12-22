'use strict'
const mini=$('#miniMap'),feed=$('#jobFeed'),compactScreen=matchMedia('(max-width: 850px)')
let mapFrame=0,projection,jobTab='all'
function scheduleMap(){
  if(!mapFrame)mapFrame=requestAnimationFrame(drawMap)
}
function drawMap(){
  mapFrame=0
  const w=mini.clientWidth,h=mini.clientHeight,r=devicePixelRatio||1
  if(!w||!h)return
  mini.width=w*r;mini.height=h*r
  const c=mini.getContext('2d')
  c.scale(r,r)
  const blocks=nodes.map(n=>({n,x:n.x,y:n.y,w:cardOf(n).offsetWidth,h:cardOf(n).offsetHeight}))
  projection=null
  if(!blocks.length){
    c.fillStyle='#9299a7';c.textAlign='center';c.fillText('添加节点后可定位',w/2,h/2);return
  }
  const l=Math.min(...blocks.map(b=>b.x)),t=Math.min(...blocks.map(b=>b.y))
  const dx=Math.max(...blocks.map(b=>b.x+b.w))-l,dy=Math.max(...blocks.map(b=>b.y+b.h))-t
  const k=Math.min((w-24)/dx,(h-20)/dy,.35),ox=(w-dx*k)/2-l*k,oy=(h-dy*k)/2-t*k
  projection={blocks,k,ox,oy}
  c.translate(ox,oy);c.scale(k,k)
  c.strokeStyle='#445663';c.lineWidth=1/k
  for(const b of blocks)for(const key of inputs(b.n)){
    const a=blocks.find(v=>v.n.id===key)
    if(!a)continue
    c.strokeStyle=portColors[signalOf(a.n)]||'#445663'
    c.beginPath();c.moveTo(a.x+a.w,a.y+a.h/2);c.lineTo(b.x,b.y+b.h/2);c.stroke()
  }
  for(const b of blocks){
    c.fillStyle=selected.has(b.n.id)?'#fff':({image:'#6cb8dc',video:'#65c6a7',audio:'#cd96c9',subject:'#e2b271'})[b.n.kind]||'#888cad'
    c.fillRect(b.x,b.y,b.w,b.h)
  }
  c.strokeStyle='#95ddff';c.fillStyle='#6cb8dc1a';c.lineWidth=1.5/k
  const box=[-panX/z,-panY/z,board.clientWidth/z,board.clientHeight/z]
  c.fillRect(...box);c.strokeRect(...box)
}
function toggleRail(show){
  $('#rail').hidden=!show
  $('#queue').setAttribute('aria-expanded',String(show))
  scheduleMap()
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
$('#mapFit').onclick=()=>{if(compactScreen.matches)toggleRail(false);fitView()}
$('#hideRail').onclick=()=>toggleRail(false)
$('#queue').onclick=()=>toggleRail($('#rail').hidden)
toggleRail(!compactScreen.matches)
compactScreen.onchange=()=>toggleRail(!compactScreen.matches)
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
function taskRow(j,n){
  const row=el('div',{class:'task'})
  const top=el('div',{class:'jobTop'})
  row.append(top)
  const name=n?'#'+(nodes.indexOf(n)+1)+' '+nodeTitle(n):labels[j.kind]
  const target=btn(top,name+' · 任务 '+j.id,()=>locate(n))
  target.disabled=!n;target.title=n?'定位至节点':'该节点已移除'
  top.append(el('small',{class:j.state},jobStateText[j.state]||j.state))
  if(inProgress(j)){
    const progress=el('progress',{'aria-label':jobStateText[j.state]})
    row.append(progress)
    if(j.state==='queued'){
      const actions=el('div',{class:'jobActions'})
      btn(actions,'取消排队并退分',async()=>{
        if(!confirm('取消排队中的任务 #'+j.id+' 并退还 '+j.cost+' 积分？'))return
        await api('job_cancel',{id:j.id})
        toast('已取消排队，积分已退还')
        await refresh()
      },'sm danger')
      row.append(actions)
    }
  }
  if(j.prompt)row.append(el('div',{class:'excerpt',title:j.prompt},j.prompt))
  if(j.state==='queued'&&state.worker_alive===false){
    row.append(el('div',{class:'jobError'},'未检测到 Worker 进程运行，请先启动 php backend/worker.php'))
  }
  if(j.error)row.append(el('div',{class:'jobError'},j.error))
  if(j.state==='done'&&j.kind==='text'){textResult(row,j,n);return row}
  if(j.state==='done'){
    const url=apiUrl('api.php?media='+j.id)
    const media=el(j.kind==='image'?'img':'video')
    if(j.kind==='video'){media.controls=true;media.preload='none';media.playsInline=true}
    else {media.loading='lazy';media.alt=name;media.onclick=()=>previewJob(j)}
    media.onerror=()=>media.replaceWith(el('small',{},'资源暂不可用'))
    media.src=url
    const actions=el('div',{class:'jobActions'})
    btn(actions,'放大预览',()=>{media.pause?.();previewJob(j)},'sm')
    actions.append(el('a',{href:url,download:'muse_'+j.id+jobExt(j)},'下载'))
    row.append(media,actions)
  }
  return row
}
function renderJobs(){
  const jobs=state?.jobs||[]
  const active=jobs.filter(inProgress),done=jobs.filter(j=>j.state==='done')
  $('#mapCount').textContent=nodes.length+' 个节点'
  $('#counts').textContent=active.length+' 进行中 · '+done.length+' 已产出'
  const rows=jobTab==='active'?active:jobTab==='done'?done:[...active,...jobs.filter(j=>!inProgress(j))]
  const old=new Map(Array.from(feed.children,a=>[a.dataset.key,a]))
  const keep=new Set()
  rows.forEach((j,i)=>{
    const n=find(j.node),key=JSON.stringify([id,j.id,j.state,j.error,j.attempts,n?.id,n?.title,nodes.indexOf(n),j.state==='queued'?!!state.worker_alive:null])
    const row=old.get(key)||taskRow(j,n)
    row.dataset.key=key;keep.add(row)
    if(feed.children[i]!==row)feed.insertBefore(row,feed.children[i]||null)
  })
  for(const row of old.values())if(!keep.has(row))row.remove()
  if(!rows.length)feed.replaceChildren(el('div',{class:'empty'},jobTab==='active'?'没有进行中的任务':jobTab==='done'?'暂无生成结果':'运行节点后，在这里查看进度和结果'))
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
    if(Number.isSafeInteger(a.assetNo))n.assetNo=a.assetNo
    if(!a.title)delete n.title
    if(Number.isSafeInteger(a.modelId)&&a.modelId>0)n.modelId=a.modelId
    n.duration=a.duration===5?5:10
    if(!a.w)delete n.w
    if(!a.h)delete n.h
  })
  validateImportedGraph(list)
  beginTab()
  stamp++;nodes=list;id=version=0;dirty=true;selected.clear();state.jobs=[]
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
  const url=URL.createObjectURL(new Blob([JSON.stringify({title,nodes},(k,v)=>['assetId','filename','frameInput','frameSource'].includes(k)?undefined:v,2)],{type:'application/json'}))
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
