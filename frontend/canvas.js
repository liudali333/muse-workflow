'use strict'
const board=$('main'), selected=new Set(), cards=new ResizeObserver(lines)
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
  board.style.backgroundSize=24*z+'px '+24*z+'px'
  board.style.backgroundPosition=panX+'px '+panY+'px'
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
$('#plus').onclick=()=>zoom(z*1.2)
$('#minus').onclick=()=>zoom(z/1.2)
$('#scale').onclick=()=>zoom(1)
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
  const bound=(v,k)=>Math.max(...group.map(g=>-g[k]),Math.min(Math.round(v/z),...group.map(g=>3000-g[k])))
  drag(e,(dx,dy)=>{
    const u=bound(dx,'x'),v=bound(dy,'y')
    for(const {a,x,y} of group){a.x=x+u;a.y=y+v;place(a)}
    dirty=true;lines()
  })
}
const box=$('#marquee'),mode=$('#selectBox')
mode.onclick=()=>mode.ariaPressed=String(mode.ariaPressed!=='true')
board.onpointerdown=e=>{
  if(e.target.closest('article')||e.button)return
  link='';highlightPorts();selectNodes([])
  const x=panX,y=panY
  if(!e.shiftKey&&mode.ariaPressed!=='true')return drag(e,(dx,dy)=>{panX=x+dx;panY=y+dy;paintView()})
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
  p.setAttribute('stroke',portColors[signalOf(n)])
  highlightPorts(signalOf(n))
  svg.append(p)
  let moved=false
  drag(e,(dx,dy,v)=>{
    if(Math.hypot(dx,dy)<5&&!moved)return
    moved=true
    curve(p,n,(v.clientX-board.getBoundingClientRect().left-panX)/z,(v.clientY-board.getBoundingClientRect().top-panY)/z)
  },v=>{
    p.remove();highlightPorts()
    if(!moved)return
    out.addEventListener('click',ev=>ev.stopImmediatePropagation(),{capture:true,once:true,signal:AbortSignal.timeout(250)})
    if(v.type!=='pointerup')return
    const input=document.elementFromPoint(v.clientX,v.clientY)?.closest('.inlet')
    if(input){link=n.id;input.click()}
    link=''
  })
}
function insertNode(kind){
  const clamp=v=>Math.max(0,Math.min(3000,Math.round(v)))
  let x=clamp((board.clientWidth/2-panX)/z-136),y=clamp((board.clientHeight/2-panY)/z-100)
  for(let i=0;i<100&&nodes.some(n=>Math.abs(n.x-x)<290&&y<n.y+cardOf(n).offsetHeight+20&&y+260>n.y);i++){
    y+=280
    if(y>3000){y=0;x=(x+310)%3001}
  }
  const nid=add(kind,x,y)
  dirty=true;draw();selectNodes([nid])
  panX=(board.clientWidth+56)/2-(x+136)*z;panY=board.clientHeight/2-mid(find(nid))*z;paintView()
}
