
function inputs(n){return Array.isArray(n.inputs)?n.inputs:n.from?[n.from]:[]}
function setInputs(n,ids,list=nodes){
  if(n.kind==='output'&&n.channel>=ids.length)n.channel=0
  if(n.followJob&&!ids.some(k=>list.find(a=>a.id===k&&(isWriter(a)||a.kind==='split'))))delete n.followJob
  if(n.followSplit&&!ids.some(k=>list.find(a=>a.id===k&&a.kind==='split')))delete n.followSplit
  n.inputs=[...new Set(ids)]
  if(n.kind==='tailFrame'&&n.frameInput!==n.inputs[0])clearFrame(n)
  const refs=n.inputs.map(k=>list.find(a=>a.id===k))
  const frame=refs.find(a=>a.kind==='image'&&!['scene','product'].includes(a.role))
  n.from=(n.kind==='video'&&frame?frame.id:['image','video'].includes(n.kind)?refs.find(a=>a.kind==='text')?.id:'')||''
}
function changeInput(n,port){
  if(link){
    const a=find(link)
    if(!a||a===n)throw Error('请选择其他节点')
    checkConnection(a,n,port)
    setInputs(n,[...inputs(n),link]);dirty=true;draw()
    return
  }
  highlightPorts()
  modal('管理输入 · 点击断开')
  if(!inputs(n).length)side.textContent='请从上游节点右侧圆点拖入'
  for(const k of inputs(n)){
    const a=find(k)
    const use=portNames[signalOf(a)]||'输入'
    btn(side,use+' · #'+(nodes.indexOf(a)+1)+' '+nodeTitle(a)+' ×',()=>{
      if(typeof markManualDisconnectAsset==='function')markManualDisconnectAsset(n,k)
      disconnect(n,k);dirty=true;draw();$('#modal').close()
    })
  }
}
function restoreView(){
  const v=nodes[0]?.view
  if(!v||![v.z,v.panX,v.panY].every(Number.isFinite)||v.z<.08||v.z>2.5)return fitView()
  z=v.z;panX=v.panX;panY=v.panY;paintView()
}
function makeStory(data){
  const d=data.doc||data
  if(!Array.isArray(d.nodes)||!d.nodes.length||d.nodes.length>40||!Array.isArray(d.edges))throw Error('请选择分镜工作流 JSON')
  const ids=new Map(d.nodes.map((a,i)=>[a.id,'ns'+i]))
  if(ids.size!==d.nodes.length||d.edges.some(e=>!ids.has(e.from)||!ids.has(e.to)||e.from===e.to))throw Error('节点或连线无效')
  const list=d.nodes.map(a=>{
    const text=String(a.prompt||a.text||'')
    if(!Object.hasOwn(labels,a.type)||![a.x,a.y].every(v=>Number.isFinite(v)&&v>=-10000&&v<=10000)||new TextEncoder().encode(text).length>16000)throw Error('节点类型、坐标或文本长度超出限制')
    return {id:ids.get(a.id),kind:a.type,title:String(a.title||labels[a.type]).slice(0,80),role:String(a.role||''),heading:a.type==='text'&&a.h===46,
      x:Math.round(a.x),y:Math.round(a.y),w:Math.max(260,Math.min(1110,Number(a.w)||272)),h:Math.min(520,Number(a.h)||220),text,ratio:'9:16',duration:10}
  })
  list.forEach((n,i)=>setInputs(n,d.edges.filter(e=>e.to===d.nodes[i].id).map(e=>ids.get(e.from)),list))
  return list
}
function openStory(data){
  const list=makeStory(data)
  beginTab()
  stamp++;nodes=list;id=version=0;dirty=true;state.jobs=[];selected.clear()
  $('#title').value='角色到成片';$('#shared').checked=false
  $('#modal').close();draw();fitView();syncTabs()
  toast('已打开分镜，点击保存写入个人工作流库')
}

function decorate(n,card,ta){
  if(n.heading){card.classList.add('chapter');ta.hidden=true;return}
  if(n.h)card.style.minHeight=n.h+'px'
  if(n.kind==='audio'){
    ta.placeholder='输入配音台词'
    btn(card,'试听台词',()=>{
      if(!window.speechSynthesis)throw Error('浏览器不支持朗读')
      if(!n.text.trim())throw Error('请先输入台词')
      speechSynthesis.cancel()
      const line=new SpeechSynthesisUtterance(n.text);line.lang='zh-CN';speechSynthesis.speak(line)
    })
    btn(card,'停止',()=>window.speechSynthesis?.cancel())
  }
  if(n.kind==='timeline'){
    const clips=inputs(n).map(find).filter(a=>a.kind==='video')
    for(const a of clips)btn(card,a.title||'视频',()=>focusNode(a),'clip')
    btn(card,'顺序预览已生成视频',()=>{
      const videos=clips.map(a=>cardOf(a).querySelector('video')?.src).filter(Boolean)
      if(!videos.length)throw Error('还没有已生成的视频')
      modal('分镜预览 · '+videos.length+' 段')
      const player=document.createElement('video')
      player.controls=true;side.append(player)
      const next=()=>{if(videos.length){player.src=videos.shift();player.play().catch(()=>{})}}
      player.onended=next;$('#modal').addEventListener('close',()=>player.pause(),{once:true});next()
    },'go')
  }
  if(n.role==='shotPrompt')ta.rows=5
  if(n.kind==='subject')ta.placeholder='描述固定角色的外观与服装'
  if(inputs(n).length)btn(card,'管理 '+inputs(n).length+' 个输入',()=>{link='';changeInput(n)},'sm refs')
}
function focusNode(n){
  selectNodes([n.id]);z=1;panX=board.clientWidth/2-n.x-cardOf(n).offsetWidth/2;panY=board.clientHeight/2-mid(n);paintView()
}
