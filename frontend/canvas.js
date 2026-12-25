'use strict'
const board=$('main'), selected=new Set(), cards=new ResizeObserver(scheduleLines)
let z=1, panX=0, panY=0
const cardOf=n=>document.getElementById(n.id)
const mid=n=>n.y+cardOf(n).offsetHeight/2
function curve(p,n,x,y){
  const start=n.x+cardOf(n).offsetWidth,dy=mid(n),d=Math.max(45,Math.abs(start-x)*.45)
  p.setAttribute('d',`M${start} ${dy} C${start+d} ${dy} ${x-d} ${y} ${x} ${y}`)
}
function place(n){
  Object.assign(cardOf(n).style,{left:n.x+'px',top:n.y+'px'})
}
function paintView(){
  scheduleMap()
  stage.style.transform=`translate(${panX}px,${panY}px) scale(${z})`
  const g=24*z,G=120*z
  board.style.backgroundSize=`${g}px ${g}px, ${g}px ${g}px, ${G}px ${G}px, ${G}px ${G}px`
  board.style.backgroundPosition=`${panX}px ${panY}px`
  $('#scale').textContent=Math.round(z*100)+'%'
}
function fitView(){
  const x=Math.min(...nodes.map(n=>n.x)),y=Math.min(...nodes.map(n=>n.y))
  const w=Math.max(...nodes.map(n=>n.x+cardOf(n).offsetWidth))-x,h=Math.max(...nodes.map(n=>n.y+cardOf(n).offsetHeight))-y
  z=nodes.length?Math.max(.08,Math.min(1,(board.clientWidth-104)/w,(board.clientHeight-120)/h)):1
  panX=nodes.length?(board.clientWidth+60-w*z)/2-x*z:88
  panY=nodes.length?(board.clientHeight-42-h*z)/2-y*z:60
  paintView()
}
function zoom(to,x=board.clientWidth/2,y=board.clientHeight/2){
  to=Math.min(2.5,Math.max(.08,to))
  panX=x-(x-panX)*to/z;panY=y-(y-panY)*to/z;z=to;paintView()
}
$('#fit').onclick=fitView
$('#plus').onclick=()=>{closeToolPopovers();zoom(z*1.2)}
$('#minus').onclick=()=>{closeToolPopovers();zoom(z/1.2)}
const modePop=$('#modePopover'),zoomPop=$('#zoomPopover')
function closeToolPopovers(){
  if(modePop)modePop.hidden=true
  if(zoomPop)zoomPop.hidden=true
  $('#modeDrop')?.setAttribute('aria-expanded','false')
  $('#scaleBtn')?.setAttribute('aria-expanded','false')
}
function openToolPopover(pop,anchor,toggleBtn){
  const willOpen=pop.hidden
  closeToolPopovers()
  if(!willOpen)return
  pop.hidden=false
  toggleBtn?.setAttribute('aria-expanded','true')
  const placePop=()=>{
    const ar=anchor.getBoundingClientRect()
    const pw=pop.offsetWidth||168
    const left=Math.max(8,Math.min(ar.left+ar.width/2-pw/2,innerWidth-pw-8))
    const bottom=Math.max(8,innerHeight-ar.top+10)
    pop.style.left=left+'px'
    pop.style.top='auto'
    pop.style.bottom=bottom+'px'
  }
  placePop()
  requestAnimationFrame(placePop)
}
function setCanvasMode(kind){
  const isSelect=kind==='select'
  mode.setAttribute('aria-pressed',String(isSelect))
  board.classList.toggle('hand-mode',!isSelect)
  for(const b of document.querySelectorAll('#modePopover [data-mode]')){
    b.setAttribute('aria-pressed',String(b.dataset.mode===kind))
  }
}
$('#modeDrop')?.addEventListener('click',e=>{e.stopPropagation();openToolPopover(modePop,$('.toolCombo'),$('#modeDrop'))})
$('#scaleBtn')?.addEventListener('click',e=>{e.stopPropagation();openToolPopover(zoomPop,$('#scaleBtn'),$('#scaleBtn'))})
for(const b of document.querySelectorAll('#modePopover [data-mode]'))b.onclick=()=>{setCanvasMode(b.dataset.mode);closeToolPopovers()}
for(const b of document.querySelectorAll('#zoomPopover [data-zoom]'))b.onclick=()=>{
  const v=b.dataset.zoom
  closeToolPopovers()
  if(v==='fit')fitView()
  else zoom(Number(v))
}
document.addEventListener('pointerdown',e=>{
  if((modePop&&!modePop.hidden&&!modePop.contains(e.target)&&!e.target.closest('#modeDrop,.toolCombo'))
     ||(zoomPop&&!zoomPop.hidden&&!zoomPop.contains(e.target)&&!e.target.closest('#scaleBtn'))){
    closeToolPopovers()
  }
},true)
document.addEventListener('keydown',e=>{
  if(e.key==='Escape')closeToolPopovers()
  if(e.ctrlKey||e.metaKey||e.altKey||e.repeat||document.querySelector('dialog[open]')||e.target?.closest?.('input,textarea,select,[contenteditable=true]'))return
  if(e.key.toLowerCase()==='v'){setCanvasMode('select');closeToolPopovers()}
  else if(e.key.toLowerCase()==='h'){setCanvasMode('pan');closeToolPopovers()}
})
board.onwheel=e=>{
  if(e.target.closest('textarea')&&!e.ctrlKey)return
  e.preventDefault()
  zoom(z*Math.exp(-.0015*e.deltaY),e.clientX-board.getBoundingClientRect().left,e.clientY-board.getBoundingClientRect().top)
}
function selectNodes(ids){
  selected.clear()
  ids.forEach(v=>selected.add(v))
  for(const n of nodes)cardOf(n).classList.toggle('chosen',selected.has(n.id))
  lines()
}
function drag(e,move,end=()=>{}){
  const target=e.currentTarget
  target.setPointerCapture(e.pointerId)
  target.onpointermove=v=>move(v.clientX-e.clientX,v.clientY-e.clientY,v)
  let release
  target.onpointerup=v=>{release=v}
  target.onlostpointercapture=v=>{
    target.onpointermove=target.onpointerup=target.onlostpointercapture=null
    end(release||v)
  }
}
function moveNodes(e,n){
  if(e.target.closest('button')||e.button)return
  e.preventDefault()
  document.activeElement?.blur()
  if(e.shiftKey)selectNodes(selected.has(n.id)?[...selected].filter(k=>k!==n.id):[...selected,n.id])
  else if(!selected.has(n.id))selectNodes([n.id])
  const group=nodes.filter(a=>selected.has(a.id)).map(a=>({a,x:a.x,y:a.y}))
  if(!group.length)return
  const bound=(v,k)=>Math.max(...group.map(g=>-10000-g[k]),Math.min(Math.round(v/z),...group.map(g=>10000-g[k])))
  drag(e,(dx,dy)=>{
    const u=bound(dx,'x'),v=bound(dy,'y')
    if(!u&&!v)return
    for(const {a,x,y} of group){a.x=x+u;a.y=y+v;place(a)}
    const was=dirty;dirty=true;if(!was)syncTabs();scheduleLines()
  },()=>{if(typeof renderGroups==='function')renderGroups()})
}
const box=$('#marquee'),mode=$('#selectBox')
mode.onclick=()=>{
  const next=mode.ariaPressed==='true'?'pan':'select'
  setCanvasMode(next)
  closeToolPopovers()
}
const pinchPointers=new Map()
let pinchStart=null
function beginPinch(){
  const pts=[...pinchPointers.values()]
  if(pts.length<2)return
  const [a,b]=pts,r=board.getBoundingClientRect()
  const mx=(a.x+b.x)/2-r.left,my=(a.y+b.y)/2-r.top
  pinchStart={dist:Math.max(1,Math.hypot(a.x-b.x,a.y-b.y)),wx:(mx-panX)/z,wy:(my-panY)/z,z}
}
board.addEventListener('pointerdown',e=>{
  if(e.pointerType!=='touch')return
  pinchPointers.set(e.pointerId,{x:e.clientX,y:e.clientY})
  if(pinchPointers.size===2){
    board.onpointermove=board.onpointerup=board.onlostpointercapture=null
    beginPinch()
  }
},true)
board.addEventListener('pointermove',e=>{
  if(!pinchPointers.has(e.pointerId))return
  pinchPointers.set(e.pointerId,{x:e.clientX,y:e.clientY})
  if(pinchPointers.size===2&&pinchStart){
    e.preventDefault()
    const [a,b]=[...pinchPointers.values()],r=board.getBoundingClientRect()
    const dist=Math.max(1,Math.hypot(a.x-b.x,a.y-b.y))
    const mx=(a.x+b.x)/2-r.left,my=(a.y+b.y)/2-r.top
    z=Math.min(2.5,Math.max(.08,pinchStart.z*(dist/pinchStart.dist)))
    panX=mx-pinchStart.wx*z;panY=my-pinchStart.wy*z;paintView()
  }
},true)
for(const ev of ['pointerup','pointercancel'])board.addEventListener(ev,e=>{
  pinchPointers.delete(e.pointerId)
  if(pinchPointers.size<2)pinchStart=null
},true)
let spacePan=false
document.addEventListener('keydown',e=>{
  if(e.code==='Space'&&!e.repeat&&!document.querySelector('dialog[open]')&&!e.target.closest('input,textarea,select,[contenteditable=true]')){
    e.preventDefault();spacePan=true;board.classList.add('space-pan')
  }
})
document.addEventListener('keyup',e=>{
  if(e.code==='Space'){spacePan=false;board.classList.remove('space-pan')}
})
window.addEventListener('blur',()=>{spacePan=false;board.classList.remove('space-pan','panning')})
board.ondragstart=e=>{if(!e.target.closest('input,textarea'))e.preventDefault()}
board.addEventListener('auxclick',e=>{if(e.button===1)e.preventDefault()})

function startPan(e){
  e.preventDefault()
  window.getSelection()?.removeAllRanges()
  if(document.activeElement&&document.activeElement!==document.body)document.activeElement.blur()
  const x=panX,y=panY
  board.classList.add('panning')
  board.setPointerCapture(e.pointerId)
  board.onpointermove=v=>{
    if(pinchPointers.size>=2)return
    panX=x+(v.clientX-e.clientX);panY=y+(v.clientY-e.clientY);paintView()
  }
  const stop=()=>{board.onpointermove=board.onpointerup=board.onlostpointercapture=null;board.classList.remove('panning')}
  board.onpointerup=stop
  board.onlostpointercapture=stop
}

board.addEventListener('pointerdown',e=>{
  if(pinchPointers.size>=2)return
  if(e.button===1||(spacePan&&e.button===0)){
    e.stopPropagation()
    startPan(e)
  }
},true)

board.onpointerdown=e=>{
  if(pinchPointers.size>=2||e.target.closest('article,.groupHead,.groupResize')||e.button)return
  e.preventDefault()
  window.getSelection()?.removeAllRanges()
  if(document.activeElement&&document.activeElement!==document.body)document.activeElement.blur()
  if(typeof narrow!=='undefined'&&narrow.matches&&!drawer.hidden)foldPanel(true)
  if(typeof compactScreen!=='undefined'&&compactScreen.matches&&!$('#rail').hidden)toggleRail(false)
  link='';highlightPorts();selectNodes([])
  if(e.pointerType==='touch'||(mode.ariaPressed!=='true'&&!e.shiftKey))return startPan(e)
  drag(e,(dx,dy,v)=>{
    box.hidden=false
    Object.assign(box.style,{left:Math.min(e.clientX,v.clientX)+'px',top:Math.min(e.clientY,v.clientY)+'px',width:Math.abs(dx)+'px',height:Math.abs(dy)+'px'})
    const b=box.getBoundingClientRect()
    selectNodes(nodes.filter(n=>{
      const a=cardOf(n).getBoundingClientRect()
      return a.left<b.right&&a.right>b.left&&a.top<b.bottom&&a.bottom>b.top
    }).map(n=>n.id))
  },()=>box.hidden=true)
}
function wire(e,n){
  const out=e.currentTarget,svg=$('#stage svg'),p=document.createElementNS(svg.namespaceURI,'path')
  p.setAttribute('class','wire-draft')
  p.setAttribute('stroke',portColors[signalOf(n)])
  highlightPorts(signalOf(n))
  if(typeof linksHidden!=='undefined'&&linksHidden)svg.style.display=''
  svg.append(p)
  let moved=false
  drag(e,(dx,dy,v)=>{
    if(Math.hypot(dx,dy)<5&&!moved)return
    moved=true
    curve(p,n,(v.clientX-board.getBoundingClientRect().left-panX)/z,(v.clientY-board.getBoundingClientRect().top-panY)/z)
  },v=>{
    p.remove();highlightPorts()
    if(typeof linksHidden!=='undefined'&&linksHidden)svg.style.display='none'
    if(!moved)return
    out.addEventListener('click',ev=>ev.stopImmediatePropagation(),{capture:true,once:true,signal:AbortSignal.timeout(250)})
    if(v.type!=='pointerup')return
    const input=document.elementFromPoint(v.clientX,v.clientY)?.closest('.inlet')
    if(input){link=n.id;input.click()}
    link=''
  })
}
