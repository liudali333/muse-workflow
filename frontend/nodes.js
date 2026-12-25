'use strict'
const fileKinds={tailFrame:'image',loadImage:'image',loadAudio:'audio',loadVideo:'video'}
const choices=[
  ['loadImage','加载图片','JPG · PNG · WebP'],
  ['loadAudio','加载音频','MP3 · WAV · M4A · OGG'],
  ['loadVideo','加载视频','MP4 · WebM'],
  ['text','文本节点','编辑提示词 · @ 引用素材'],
  ['plan','分镜设计','配置每段分镜开关与时长'],
  ['writer','加载文本模型','生成文本'],
  ['split','分镜分配','自动拆分人物/场景/分镜'],
  ['image','加载生图模型','提示词或参考图'],
  ['video','加载生视频模型','提示词或首帧'],
  ['output','输出素材','预览、下载和转接'],
  ['tailFrame','提取尾帧','视频 → 图片']
]
const isWriter=n=>n.kind==='text'&&!!(n.generator||n.modelId)
const nodeTitle=n=>(n.title==='提示词节点'?'文本节点':n.title)||choices.find(([k])=>k===(isWriter(n)?'writer':n.kind))?.[1]||labels[n.kind]
const menu=el('div',{id:'nodePopup',role:'menu'})
menu.hidden=true;document.body.append(menu)
function hidePopup(){menu.hidden=true;delete menu.dataset.kind;menu.replaceChildren()}
function popup(x,y,title,kind='context'){
  hidePopup();menu.hidden=false;menu.dataset.kind=kind
  menu.append(el('small',{},title))
  requestAnimationFrame(()=>{
    menu.style.left=Math.max(6,Math.min(x,innerWidth-menu.offsetWidth-8))+'px'
    menu.style.top=Math.max(6,Math.min(y,innerHeight-menu.offsetHeight-8))+'px'
  })
}
function addAt(kind,x,y){
  if(nodes.length>=40)throw Error('每个工作流最多 40 个节点')
  const clamp=v=>Math.max(-10000,Math.min(10000,Math.round(v)))
  const writer=kind==='writer'
  const n=find(add(writer?'text':kind,clamp(x),clamp(y)))
  if(writer)n.generator=true
  if(writer||kind==='image'||kind==='video')n.modelId=defaultModel(n.kind)
  dirty=true;draw();selectNodes([n.id])
  const r=cardOf(n).getBoundingClientRect(),area=board.getBoundingClientRect()
  if(r.left<area.left||r.right>area.right||r.top<area.top||r.bottom>area.bottom||Math.abs(n.x-x)>1||Math.abs(n.y-y)>1){
    panX=board.clientWidth/2-(n.x+cardOf(n).offsetWidth/2)*z
    panY=board.clientHeight/2-mid(n)*z;paintView()
  }
}
function chooseNode(x,y){
  const area=board.getBoundingClientRect()
  const wx=(x-area.left-panX)/z,wy=(y-area.top-panY)/z
  popup(x,y,'添加节点','picker')
  for(const [kind,title,help] of choices){
    const item=btn(menu,title,()=>{hidePopup();addAt(kind,wx,wy)})
    item.append(el('small',{},help))
  }
  if(typeof createGroupAt==='function'){
    const gItem=btn(menu,'新建分组框',()=>{hidePopup();createGroupAt(wx,wy)})
    gItem.append(el('small',{},'批量移动与分镜开关'))
  }
  menu.querySelector('button').focus({preventScroll:true})
}
board.ondblclick=e=>{
  if(!e.target.closest('article')){e.preventDefault();chooseNode(e.clientX,e.clientY)}
}
if($('#chooseNode'))$('#chooseNode').onclick=()=>{
  const r=board.getBoundingClientRect()
  chooseNode(r.left+r.width/2,r.top+r.height/2)
}
function removeNodes(ids){
  const removed=new Set(ids)
  if(!nodes.some(n=>removed.has(n.id)))return
  for(const n of nodes)for(const k of inputs(n))if(removed.has(k))disconnect(n,k)
  nodes=nodes.filter(n=>!removed.has(n.id))
  selected.clear();dirty=true;hidePopup();draw()
}
function nodeContext(e,n){
  if(e.target.closest('input,textarea,video,audio,select'))return
  e.preventDefault()
  if(!selected.has(n.id))selectNodes([n.id])
  const count=selected.size
  popup(e.clientX,e.clientY,count>1?`已选中 ${count} 个节点`:'#'+(nodes.indexOf(n)+1)+' '+nodeTitle(n))
  if(typeof toggleSelectedBypass==='function'){
    const targets=nodes.filter(a=>selected.has(a.id))
    const allOff=targets.every(a=>!!a.bypassed)
    btn(menu,(allOff?'启用节点':'跳过节点')+' (Ctrl+B)',()=>{hidePopup();toggleSelectedBypass()})
  }
  if(typeof createGroupFromSelection==='function'){
    btn(menu,count>1?`将 ${count} 个选中节点创建分组`:'为此节点创建分组',()=>{hidePopup();createGroupFromSelection()})
  }
  btn(menu,count>1?`删除 ${count} 个选中节点`:'删除节点',()=>{hidePopup();removeNodes([...selected])},'danger')
}
document.addEventListener('pointerdown',e=>{if(!menu.hidden&&!menu.contains(e.target))hidePopup()},true)
document.addEventListener('keydown',e=>{
  if(e.key==='Escape'){hidePopup();link='';highlightPorts();return}
  if(e.key!=='Delete'||e.repeat||!selected.size||document.querySelector('dialog[open]')||e.target.closest('input,textarea,select,[contenteditable=true]'))return
  e.preventDefault();removeNodes([...selected])
})
function modelKey(kind){return 'muse.default.'+encodeURIComponent(state.user.name)+'.'+kind}
function defaultModel(kind){
  const value=Number(localStorage.getItem(modelKey(kind)))
  return state.models?.some(m=>m.kind===kind&&m.id===value&&m.status==='active')?value:0
}
function setDefault(kind,value){
  localStorage.setItem(modelKey(kind),String(value));renderPanel()
}
function chooseProvider(kind){
  modal(labels[kind]+'模型 · 默认配置')
  const current=defaultModel(kind)
  const pick=(id,name,enabled)=>{
    const b=btn(side,(current===id?'✓  ':'')+name,()=>{
      setDefault(kind,id);$('#modal').close();toast('已设置默认模型，新节点生效')
    },current===id?'go':'')
    b.disabled=!enabled
  }
  pick(0,'Muse 本地模型',true)
  if(kind==='text')side.append(el('small',{},'本地文字需要号池中的 HTTP API 支持 /v1/chat/completions。'))
  for(const m of state.models.filter(m=>m.kind===kind)){
    pick(m.id,m.name+(m.status==='active'?'':' · '+statusText[m.status]),m.status==='active')
    if(state.user.admin)btn(side,'配置 '+m.name,()=>modelForm(m),'sm')
  }
  if(state.user.admin)btn(side,'＋ 配置第三方 API、密钥和模型',()=>modelForm(null,kind))
  else side.append(el('p',{},'第三方接口及密钥由管理员管理。'))
}
function mediaBlock(parent,kind,id,filename){
  const url=apiUrl('api.php?media='+Number(id))
  const media=el(kind==='image'?'img':kind)
  if(kind!=='image'){media.controls=true;media.preload='metadata'}
  media.onerror=()=>media.replaceWith(el('small',{},'素材不可用，请重新加载'))
  if(kind==='video')media.playsInline=true
  if(kind==='image'){media.alt=filename||'素材预览';media.onclick=()=>previewJob({kind,id})}
  media.src=url+(kind==='video'?'#t=0.001':'')
  parent.append(media)
  btn(parent,'预览',()=>{media.pause?.();previewJob({kind,id})},'sm previewBtn')
  parent.append(el('a',{href:url,download:filename||'muse-'+id},'下载素材'))
}
async function uploadFile(kind,f,opts={}){
  if(f.size>(kind==='image'?16:100)*1048576)throw Error('图片最多 16 MB，音视频最多 100 MB')
  const body=new FormData();body.append('asset',f)
  const qs='api.php?upload='+encodeURIComponent(kind)+(opts.skipDup?'&skip_dup=1':'')
  const r=await fetch(apiUrl(qs),{method:'POST',headers:{'X-Muse':'1'},credentials:API_BASE?'include':'same-origin',body})
  if(!r.headers.get('content-type')?.includes('application/json'))throw Error('上传失败，请检查服务器上传大小限制')
  const v=await r.json()
  if(!r.ok)throw Error(v.error||'上传失败')
  return v
}
function setupMaterial(n,card,ta){
  if(n.kind==='tailFrame'){ta.hidden=true;frameCard(card,n);return}
  if(n.kind==='plan'){ta.hidden=true;planCard(card,n);return}
  if(n.kind==='split'){ta.hidden=true;splitCard(card,n);return}
  if(n.kind==='output'){
    ta.hidden=true
    relaySelector(card,n)
    card.append(el('div',{class:'materialOut'}));return
  }
  const kind=fileKinds[n.kind]
  if(!kind)return
  ta.hidden=true
  const types={image:'.jpg,.jpeg,.png,.webp',audio:'.mp3,.wav,.ogg,.m4a',video:'.mp4,.webm'}
  const file=el('input',{type:'file',accept:types[kind]})
  file.hidden=true;card.append(file)
  const preview=el('div',{class:'assetPreview'})
  card.append(preview)
  if(n.assetId)mediaBlock(preview,kind,n.assetId,n.filename)
  else preview.append(el('small',{},'选择文件后在此预览'+assetWords[n.kind]))
  const trigger=btn(card,n.assetId?'更换素材':'选择本地文件',()=>file.click(),'loadFile')

  file.onchange=safe(async()=>{
    const f=file.files[0];if(!f)return
    trigger.disabled=true;trigger.textContent='上传中…'
    try{
      const v=await uploadFile(kind,f)
      if(!nodes.includes(n))return
      n.assetId=v.id;n.filename=f.name;dirty=true;draw()
    }finally{trigger.disabled=false;trigger.textContent='选择本地文件';file.value=''}
  })
}
function renderOutputs(){
  for(const n of nodes.filter(a=>a.kind==='output')){
    const out=cardOf(n).querySelector('.materialOut')
    const entries=inputs(n).map(find).map(a=>relaySource(a)).filter(Boolean).map(a=>[a,state.jobs.find(j=>j.node===a.id&&j.state==='done')])
    const key=JSON.stringify(entries.map(([a,j])=>[a.id,a.assetId,j?.id,a.text]))
    if(out.dataset.key===key)continue
    out.dataset.key=key;out.replaceChildren()
    if(!entries.length)out.textContent='连接上游节点以预览和下载素材'
    for(const [a,j] of entries){
      out.append(el('small',{},'#'+(nodes.indexOf(a)+1)+' '+nodeTitle(a)))
      if(fileKinds[a.kind]&&a.assetId)mediaBlock(out,fileKinds[a.kind],a.assetId,a.filename)
      else if(j&&j.kind!=='text')mediaBlock(out,j.kind,j.id,'muse-'+j.id+(j.kind==='video'?'.mp4':'.png'))
      else if(a.kind==='text'&&(j?.output||a.text)){
        const value=j?.output||a.text
        out.append(el('pre',{class:'textOutput'},value),el('a',{href:'data:text/plain;charset=utf-8,'+encodeURIComponent(value),download:'muse.txt'},'下载文本'))
      }else out.append(el('p',{},'等待加载或生成'))
    }
  }
}
