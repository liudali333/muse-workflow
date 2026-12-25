'use strict'
const flowTabs=[],tabStrip=$('#flowTabs')
let activeFlow,dragFlow
function guardFlow(){
  if(savingFlow||busy)throw Error('提交中，请稍后切换工作流')
}
function snapshotFlow(){
  if(activeFlow){
    if(typeof syncGroupsIntoNodes==='function')syncGroupsIntoNodes(nodes)
    Object.assign(activeFlow,{title:$('#title').value,nodes,groups:typeof groups!=='undefined'?groups:[],id,version,dirty,shared:$('#shared').checked,z,panX,panY,jobs:state.jobs})
  }
}
function beginTab(){
  guardFlow();snapshotFlow()
  activeFlow={}
  flowTabs.push(activeFlow)
  selected.clear();link=''
}
function switchExisting(b){
  const tab=flowTabs.find(t=>t.id&&Number(t.id)===Number(b.id))
  if(tab)activateFlow(tab)
  return !!tab
}
function activateFlow(t,restoring=false){
  if(t===activeFlow)return
  guardFlow();snapshotFlow()
  activeFlow=t;stamp++;selected.clear();link=''
  ;({nodes,id,version,dirty,z,panX,panY}=t)
  if(typeof loadGroupsFromData==='function')loadGroupsFromData(nodes,t.groups)
  state.jobs=t.jobs;$('#title').value=t.title;$('#shared').checked=!!t.shared
  draw();paintView();results();renderPanel();syncTabs()
  if(!restoring)safe(()=>refresh())()
}
async function closeFlow(t){
  guardFlow();snapshotFlow()
  if(t.dirty&&!await uiConfirm('关闭“'+t.title+'”并放弃未保存的修改？',{title:'关闭标签',okText:'放弃并关闭',danger:true}))return
  const i=flowTabs.indexOf(t)
  flowTabs.splice(i,1)
  if(t!==activeFlow)return syncTabs()
  activeFlow=null
  if(flowTabs.length)activateFlow(flowTabs[Math.min(i,flowTabs.length-1)])
  else newFlow()
}
function newFlow(){
  beginTab();fresh();renderPanel();syncTabs()
}
function syncTabs(){
  snapshotFlow()
  tabStrip.replaceChildren()
  for(const t of flowTabs){
    const item=el('div',{class:'flowTab'+(t.dirty?' dirty':''),draggable:'true'})
    const label=(t.shared?'[模板] ':'')+(t.title.trim()||'未命名工作流')
    const tab=btn(item,label,()=>activateFlow(t))
    tab.title=label+(t.dirty?'（未保存）':'');tab.setAttribute('role','tab');tab.setAttribute('aria-selected',String(t===activeFlow))
    const close=btn(item,'×',()=>closeFlow(t))
    close.setAttribute('aria-label','关闭 '+label)
    item.ondragstart=e=>{dragFlow=t;e.dataTransfer.setData('text/plain',label);e.dataTransfer.effectAllowed='move'}
    item.ondragend=()=>{dragFlow=null}
    item.ondragover=e=>{if(dragFlow)e.preventDefault()}
    item.ondrop=e=>{
      if(!dragFlow||dragFlow===t)return
      e.preventDefault()
      const target=flowTabs.indexOf(t)
      flowTabs.splice(flowTabs.indexOf(dragFlow),1)
      flowTabs.splice(target,0,dragFlow);dragFlow=null;syncTabs()
    }
    tabStrip.append(item)
  }
  tabStrip.querySelector('[aria-selected=true]')?.scrollIntoView({block:'nearest',inline:'nearest'})
}
$('#newFlow').onclick=safe(newFlow)
function unsavedFlows(){return dirty||flowTabs.some(t=>t!==activeFlow&&t.dirty)}
let exitingFlow=false
let workspaceOwner=''
const workspaceKey=()=> 'muse.workspace.v1.'+encodeURIComponent(workspaceOwner)
function rememberWorkspace(){
  if(exitingFlow||!workspaceOwner||!activeFlow||!state)return false
  try{
    snapshotFlow()
    const tabs=flowTabs.map(({title,nodes,id,version,dirty,shared,z,panX,panY})=>
      ({title,nodes,id,version,dirty,shared:!!shared,z,panX,panY}))
    sessionStorage.setItem(workspaceKey(),JSON.stringify({
      tabs,active:flowTabs.indexOf(activeFlow),panel:currentPanel,folded:drawer.hidden,
      search:searchBox.value,rail:!$('#rail').hidden,miniMap:!$('#miniMapBox')?.hidden,jobTab,scroll:feed.scrollTop,
      selection:[...selected],dock:$('#flowDock').scrollLeft
    }))
    return true
  }catch{return false}
}
function clearWorkspace(){
  exitingFlow=true
  try{sessionStorage.removeItem(workspaceKey())}catch{}
}
async function restoreWorkspace(){
  workspaceOwner=state.user.name
  let saved
  try{
    saved=JSON.parse(sessionStorage.getItem(workspaceKey()))
    if(!saved?.tabs?.length)return false
    const tabs=saved.tabs.filter(t=>Array.isArray(t.nodes)&&typeof t.title==='string'&&
      [t.z,t.panX,t.panY].every(Number.isFinite)&&t.z>0&&t.z<=2.5&&
      (!t.id||state.boards.some(b=>(Number(b.mine)||(state.user.admin&&Number(b.shared)))&&Number(b.id)===Number(t.id))))
    if(!tabs.length)return false
    if(Object.hasOwn(panels,saved.panel))currentPanel=saved.panel
    searchBox.value=saved.search||''
    foldPanel(!!saved.folded);toggleRail(!!saved.rail)
    if(typeof toggleMap==='function'&&typeof saved.miniMap==='boolean')toggleMap(saved.miniMap)
    const filter=[...document.querySelectorAll('#jobTabs button')].find(b=>b.dataset.tab===saved.jobTab)
    filter?.click()
    for(const t of tabs){t.jobs=[];flowTabs.push(t)}
    const target=saved.tabs[saved.active]
    activateFlow(tabs.includes(target)?target:tabs[0],true)
    if(activeFlow===target)selectNodes((saved.selection||[]).filter(find))
    $('#flowDock').scrollLeft=saved.dock||0
  }catch{
    flowTabs.length=0;activeFlow=null;selected.clear()
    toast('无法读取上次的工作区，请从我的工作流打开已保存的版本')
    return false
  }
  const restored=activeFlow
  if(id){
    try{await refresh()}catch{toast('工作流已恢复，任务列表暂时无法更新')}
  }
  if(activeFlow===restored)feed.scrollTop=saved.scroll||0
  return true
}
window.addEventListener('pagehide',rememberWorkspace)
document.addEventListener('visibilitychange',()=>{if(document.hidden)rememberWorkspace()})
window.addEventListener('beforeunload',e=>{
  if(!exitingFlow&&!rememberWorkspace()&&unsavedFlows()){e.preventDefault();e.returnValue=''}
})
