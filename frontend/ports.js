'use strict'
const portColors={prompt:'#ffcb65',written:'#8cdd95',image:'#5bc8ff',frame:'#40e1cc',audio:'#ff86b2',video:'#b69aff'}
const portNames={prompt:'文本',written:'模型文本',image:'图片',frame:'生成图',video:'视频',audio:'音频'}
const isModel=n=>isWriter(n)||n.kind==='image'||n.kind==='video'
function relaySource(n){
  if(n?.kind!=='output')return n
  const a=find(inputs(n)[n.channel||0])
  return a?.kind==='output'?null:a
}
function signalOf(n){
  const a=relaySource(n)
  if(!a||a.heading)return ''
  if(fileKinds[a.kind])return fileKinds[a.kind]
  if(isWriter(a)||a.kind==='split')return 'written'
  return ({text:'prompt',plan:'prompt',subject:'prompt',image:'frame',audio:'audio',video:'video'})[a.kind]||''
}
function inlets(n){
  if(n.heading)return []
  if(isWriter(n))return ['prompt']
  if(n.role==='firstFrame')return ['prompt','image','frame','video']
  if(n.role==='shotVideo')return ['prompt','image','frame','audio']
  if(plainText(n))return ['image','audio','video','written']
  return ({plan:[],split:['written','prompt'],image:['prompt','image'],video:['prompt','image','frame'],tailFrame:['video'],
    audio:['prompt'],timeline:['video'],output:Object.keys(portColors)})[n.kind]||[]
}
function portOffset(n,type){
  const list=inlets(n),i=list.indexOf(type)
  return i<0?0:(i-(list.length-1)/2)*24
}
const portY=(n,type)=>mid(n)+portOffset(n,type)
function highlightPorts(type){
  if(!type){delete stage.dataset.link;return}
  stage.dataset.link=type
  for(const b of document.querySelectorAll('#stage .inlet'))b.classList.toggle('compatible',b.dataset.port===type)
}
function renderPorts(h,n){
  const types=inlets(n)
  if(types.length>1)h.parentElement.style.minHeight=(types.length*24+22)+'px'
  for(const type of types){
    const b=btn(h,portNames[type],()=>changeInput(n,type),'port inlet')
    b.style.top='calc(50% + '+portOffset(n,type)+'px)'
    b.style.backgroundColor=portColors[type]
    b.title=portNames[type]+'输入 · 连接同色端口'
    b.dataset.port=type
  }
  const type=signalOf(n)
  if(!type&&n.kind!=='output')return
  const b=btn(h,'输出',()=>{link=n.id;highlightPorts(type);toast('请连接同色的'+portNames[type]+'输入端')},'port outlet')
  b.style.backgroundColor=portColors[type]||'#737b89'
  b.dataset.port=type
  b.disabled=!type
  b.title=type?portNames[type]+'输出':'先连接上游素材'
  b.onpointerdown=e=>wire(e,n)
}
function checkConnection(a,n,port){
  const type=signalOf(a),source=relaySource(a)
  if(!type||!inlets(n).includes(type)||(port&&type!==port))throw Error('请连接相同颜色的端口')
  if(n.kind==='output'&&a.kind==='output')throw Error('请直接连接素材来源')
  const visited=new Set()
  function reaches(v){
    if(!v||visited.has(v.id))return false
    visited.add(v.id)
    return v===n||inputs(v).some(k=>reaches(find(k)))
  }
  if(reaches(a))throw Error('不能循环连接')
  if(n.kind==='text')validateTextLink(n,source)
  if(n.kind==='image'&&['video','frame'].includes(type)&&!['shotVideo','scene','product'].includes(source.role))throw Error('请先用提取尾帧节点转换为图片')
  if(n.kind==='video'&&type==='audio'&&source.role!=='voiceover')throw Error('该端口仅用于旧分镜的配音标记')
  const others=inputs(n).filter(k=>k!==a.id)
  if(n.kind==='tailFrame'&&others.length)throw Error('请先断开原视频')
  if(n.kind==='split'&&others.length)throw Error('请先断开已有分镜来源')
  if(isModel(n)&&['image','frame'].includes(type)&&others.some(k=>['image','frame'].includes(signalOf(find(k)))))throw Error('请先断开已有参考图片')
}
function disconnect(n,key){
  const old=inputs(n),keep=old.filter(k=>k!==key)
  if(n.kind==='output'){
    const active=old[n.channel||0]
    if(active===key)for(const child of nodes.filter(v=>inputs(v).includes(n.id)))disconnect(child,n.id)
    n.channel=Math.max(0,keep.indexOf(active))
  }
  setInputs(n,keep)
}
function relaySelector(card,n){
  if(inputs(n).length<2)return
  const s=el('select',{class:'modelPick','aria-label':'选择右侧输出素材'})
  inputs(n).forEach((k,i)=>{
    const a=find(k)
    s.add(new Option('输出 #'+(nodes.indexOf(a)+1)+' · '+nodeTitle(a),String(i)))
  })
  s.value=String(n.channel||0)
  s.onchange=async()=>{
    const children=nodes.filter(v=>inputs(v).includes(n.id))
    if(children.length&&!await uiConfirm('切换输出会断开右侧连线，继续？',{title:'切换输出',okText:'确认切换',danger:true})){s.value=String(n.channel||0);return}
    for(const child of children)disconnect(child,n.id)
    n.channel=Number(s.value);dirty=true;draw()
  }
  card.append(s)
}
function frameVideo(n){
  const source=relaySource(find(inputs(n)[0]))
  if(!source)return null
  if(source.kind==='loadVideo')return source.assetId
  return state.jobs.find(j=>j.node===source.id&&j.kind==='video'&&j.state==='done')?.id
}
function clearFrame(n){
  delete n.assetId;delete n.frameSource;delete n.frameInput;delete n.filename
}
function syncFrames(){
  for(const n of nodes.filter(v=>v.kind==='tailFrame')){
    const video=frameVideo(n),card=cardOf(n)
    if(n.assetId&&video&&String(n.frameSource)!==String(video)){
      clearFrame(n);dirty=true;card.querySelector('.framePreview').replaceChildren()
    }
    const b=card.querySelector('.extract')
    b.disabled=!video||extracting.has(n)
    b.textContent=extracting.has(n)?'提取中…':!video?'等待视频素材':n.assetId?'重新提取尾帧':'提取尾帧'
  }
}
const extracting=new WeakSet()
function waitMedia(video,event){
  return new Promise((resolve,reject)=>{
    const end=err=>{
      clearTimeout(timer)
      video.removeEventListener(event,ready);video.removeEventListener('error',fail)
      if(err)reject(err);else resolve()
    }
    const ready=()=>end(),fail=()=>end(Error('视频无法解码，请检查素材或浏览器格式支持'))
    const timer=setTimeout(fail,30000)
    video.addEventListener(event,ready);video.addEventListener('error',fail)
  })
}
async function lastFrame(id){
  const video=document.createElement('video')
  video.muted=true;video.playsInline=true;video.preload='auto'
  if(API_BASE)video.crossOrigin='use-credentials'
  try{
    const loaded=waitMedia(video,'loadedmetadata')
    video.src=apiUrl('api.php?media='+Number(id))
    await loaded
    if(!Number.isFinite(video.duration)||video.duration<=0)throw Error('无法读取视频时长')
    const canvas=document.createElement('canvas')
    canvas.width=video.videoWidth;canvas.height=video.videoHeight
    const ctx=canvas.getContext('2d',{willReadFrequently:true})
    // Some decoders report seeked before presenting the final frame.
    let painted=false
    for(const margin of [0,.001,.012,.032,.065]){
      const seek=waitMedia(video,'seeked')
      let handle
      const presented=new Promise(resolve=>{
        handle=video.requestVideoFrameCallback?.(()=>resolve())
        setTimeout(resolve,350)
      })
      video.currentTime=Math.max(0,video.duration-margin)
      await seek;await presented
      if(handle!=null)video.cancelVideoFrameCallback(handle)
      ctx.clearRect(0,0,canvas.width,canvas.height)
      ctx.drawImage(video,0,0)
      if(ctx.getImageData(canvas.width>>1,canvas.height>>1,1,1).data[3]){
        painted=true;break
      }
    }
    if(!painted)throw Error('视频尾部未能解码，请换用其他视频格式')
    const encode=(type,quality)=>new Promise(resolve=>canvas.toBlob(resolve,type,quality))
    let blob=await encode('image/png')
    if(!blob||blob.size>16*1048576)blob=await encode('image/jpeg',.96)
    if(!blob||!blob.size)throw Error('无法编码尾帧')
    return blob
  }finally{video.removeAttribute('src');video.load()}
}
async function extractTailFrame(n){
  const video=frameVideo(n),input=inputs(n)[0]
  if(!video)throw Error('请先生成或加载上游视频再提取尾帧')
  if(extracting.has(n))return false
  extracting.add(n);syncFrames()
  try{
    const blob=await lastFrame(video)
    const name='tail-'+video+(blob.type==='image/png'?'.png':'.jpg')
    if(!nodes.includes(n)||frameVideo(n)!==video||input!==inputs(n)[0])return false
    const v=await uploadFile('image',new File([blob],name,{type:blob.type}))
    if(!nodes.includes(n)||frameVideo(n)!==video||input!==inputs(n)[0])return false
    Object.assign(n,{assetId:v.id,filename:name,frameInput:input,frameSource:video})
    dirty=true;draw();toast('尾帧已提取，可连接到图片输入端')
    return true
  }finally{extracting.delete(n);syncFrames()}
}
function frameCard(card,n){
  card.append(el('small',{class:'frameHint'},'视频输入 → 尾帧图片'))
  const preview=el('div',{class:'framePreview'})
  card.append(preview)
  if(n.assetId)mediaBlock(preview,'image',n.assetId,n.filename)
  btn(card,'提取尾帧',()=>extractTailFrame(n),'go extract')
}

