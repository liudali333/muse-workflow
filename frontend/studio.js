'use strict'
const panels={mine:'我的工作流',models:'模型列表',templates:'模板',assets:'资产'}
const drawer=$('#drawer'),panelBody=$('#panelBody'),searchBox=$('#panelSearch')
const narrow=matchMedia('(max-width: 1050px)')
let currentPanel='mine'
let assetItems=[],assetFilter='all',assetsLoaded=false,assetsLoading=false,assetsError=''
let selectedAssets=new Set(),assetSelectMode=false
let selectedBoards=new Set(),boardSelectMode=false
function foldPanel(close){
  drawer.hidden=close
  $('#fold').setAttribute('aria-expanded',String(!close))
  $('#fold').setAttribute('aria-label',close?'展开侧栏':'折叠侧栏')
  for(const button of document.querySelectorAll('[data-panel]')){
    button.setAttribute('aria-pressed',String(!close&&button.dataset.panel===currentPanel))
  }
}
function showPanel(key){
  currentPanel=key;searchBox.value=''
  boardSelectMode=false;selectedBoards.clear()
  foldPanel(false);renderPanel()
  if(key==='assets')loadAssets(true)
}
$('#fold').onclick=()=>foldPanel(!drawer.hidden)
$('#foldLeft').onclick=()=>foldPanel(true)
foldPanel(narrow.matches)
narrow.onchange=()=>foldPanel(narrow.matches)
for(const b of document.querySelectorAll('[data-panel]'))b.onclick=safe(async()=>{
  if(!drawer.hidden&&currentPanel===b.dataset.panel)return foldPanel(true)
  showPanel(b.dataset.panel)
  if(b.dataset.panel!=='assets')await refresh()
})
searchBox.oninput=()=>renderPanel()

async function loadAssets(force=false){
  if(!state)return assetItems
  if(assetsLoading)return assetItems
  if(assetsLoaded&&!force)return assetItems
  assetsLoading=true;assetsError=''
  if(currentPanel==='assets')renderPanel()
  try{
    const list=await api('assets_list')
    assetItems=Array.isArray(list)?list:[]
    assetsLoaded=true
  }catch(err){
    assetsError=err.message||'资产加载失败'
  }finally{
    assetsLoading=false
    if(currentPanel==='assets')renderPanel()
  }
  return assetItems
}
async function ensureAssetsLoaded(force=false){
  return await loadAssets(force)
}
async function renameAssetItem(item){
  const next=await uiPrompt('输入新的资产名称（如：1、02、50、图片1、#01，将按数字匹配对应的 @图片N / @视频N / @音频N 加载节点）',item.asset_name||'',{
    title:'修改资产名称',
    placeholder:'例如：1、02、50 或 图片1',
    okText:'保存名称',
  })
  if(next===null)return
  const clean=next.trim()
  if(!clean||clean===(item.asset_name||''))return
  const res=await api('asset_rename',{asset_id:Number(item.id),name:clean})
  item.asset_name=res?.asset_name||clean
  for(const n of nodes){
    if(fileKinds[n.kind]&&Number(n.assetId)===Number(item.id)){
      n.filename=item.asset_name
    }
  }
  if(currentPanel==='assets')renderPanel()
  toast('已修改资产名称：'+item.asset_name)
}

async function openBoard(b,editTemplate=false){
  const isTpl=Number(b.shared)===1
  const asEdit=isTpl&&editTemplate&&!!state?.user?.admin
  if(!isTpl||asEdit){
    if(switchExisting(b))return
  }
  const v=await api('load',{id:Number(b.id)})
  if(!v)throw Error('工作流不可用，请刷新列表')
  if(!isTpl||asEdit){
    if(switchExisting(b))return
  }
  const graph=JSON.parse(v.graph),copy=Number(v.shared)===1&&!asEdit
  beginTab();stamp++;nodes=graph;if(typeof loadGroupsFromData==='function')loadGroupsFromData(nodes);selected.clear();state.jobs=[]
  id=copy?0:Number(v.id);version=copy?0:Number(v.version)
  dirty=copy;$('#title').value=v.title;$('#shared').checked=asEdit
  if(narrow.matches)foldPanel(true)
  draw();if(copy)fitView();else restoreView();syncTabs();renderPanel();await refresh()
  if(asEdit)toast('正在编辑模板「'+v.title+'」，保存将直接更新模板')
  else if(copy)toast('正在预览模板，右键模板可添加到我的工作流')
}

async function renameBoardItem(b,isTpl=false){
  const next=await uiPrompt(isTpl?'输入新的模板名称':'输入新的工作流名称',b.title,{
    title:isTpl?'重命名模板':'重命名工作流',
    placeholder:isTpl?'模板名称':'工作流名称',
    okText:'保存名称',
    maxLength:80,
  })
  if(next===null)return
  const clean=next.trim()
  if(!clean||clean===b.title)return
  const res=await api('rename_board',{id:Number(b.id),title:clean})
  for(const t of flowTabs){
    if(Number(t.id)===Number(b.id)){
      t.title=res.title||clean
      if(Number.isFinite(Number(res.version)))t.version=Number(res.version)
      if(t===activeFlow){
        $('#title').value=t.title
        version=t.version
      }
    }
  }
  syncTabs();await refresh();toast(isTpl?'模板已重命名':'工作流已重命名')
}

async function deleteBoardItem(b,isTpl=false){
  const msg=isTpl?'确定永久删除模板“'+b.title+'”？':'确定永久删除私有工作流“'+b.title+'”？'
  if(!await uiConfirm(msg,{title:'删除工作流',okText:'确认删除',danger:true}))return
  await api('delete_board',{id:Number(b.id)})
  for(const t of flowTabs){
    if(Number(t.id)===Number(b.id)){
      t.id=0;t.version=0;t.dirty=true;t.shared=false;t.jobs=[]
      if(t===activeFlow){id=0;version=0;dirty=true;$('#shared').checked=false;state.jobs=[]}
    }
  }
  syncTabs();await refresh();toast(isTpl?'模板已删除':'工作流已删除')
}

async function cloneTemplateToMine(b){
  const created=await api('clone_template',{id:Number(b.id)})
  await refresh()
  const added=state.boards.find(x=>Number(x.id)===Number(created.id))||{id:created.id,title:created.title||b.title,shared:0,mine:1}
  await openBoard(added,false)
  toast('已添加到我的工作流：'+(created.title||b.title))
}

function showBoardContextMenu(e,b,isTpl){
  e.preventDefault();e.stopPropagation()
  popup(e.clientX,e.clientY,b.title,'context')
  if(!isTpl){
    btn(menu,'重命名',async()=>{hidePopup();await renameBoardItem(b,false)})
    btn(menu,'删除',async()=>{hidePopup();await deleteBoardItem(b,false)},'danger')
  }else{
    btn(menu,'添加到我的工作流',async()=>{hidePopup();await cloneTemplateToMine(b)})
    if(state.user.admin){
      btn(menu,'编辑',async()=>{hidePopup();await openBoard(b,true)})
      btn(menu,'重命名',async()=>{hidePopup();await renameBoardItem(b,true)})
      btn(menu,'删除',async()=>{hidePopup();await deleteBoardItem(b,true)},'danger')
    }
  }
  menu.querySelector('button')?.focus({preventScroll:true})
}

function addUploadedAssetToCanvas(item){
  const kindMap={image:'loadImage',video:'loadVideo',audio:'loadAudio'}
  const nodeKind=kindMap[item.kind]
  if(!nodeKind)return
  const area=board.getBoundingClientRect()
  const wx=(area.width/2-panX)/z-130,wy=(area.height/2-panY)/z-90
  addAt(nodeKind,wx,wy)
  const n=nodes.at(-1)
  if(n){
    n.assetId=Number(item.id)
    if(item.asset_name)n.title=item.asset_name
    n.filename=item.asset_name||item.local_media||('muse_'+item.id+'.'+(item.kind==='video'?'mp4':item.kind==='audio'?'mp3':'png'))
    dirty=true;draw();syncTabs()
    toast('已将素材 '+(item.asset_name||('#'+item.id))+' 添加到画布')
  }
}

async function uploadAssetFilesBatch(files,uploadBtn=null){
  const list=Array.from(files||[])
  if(!list.length)return
  if(!assetsLoaded)await loadAssets(true)
  const seenNames=new Set()
  for(const item of assetItems){
    const nm=String(item.asset_name||'').trim().toLowerCase()
    if(nm)seenNames.add(item.kind+':'+nm)
  }
  if(uploadBtn)uploadBtn.disabled=true
  let uploaded=0,skipped=0,failed=0,lastErr=''
  try{
    for(let i=0;i<list.length;i++){
      const f=list[i]
      const ext=(f.name.split('.').pop()||'').toLowerCase()
      const kind=f.type.startsWith('video/')||['mp4','webm'].includes(ext)?'video'
        :(f.type.startsWith('audio/')||['mp3','wav','ogg','m4a'].includes(ext)?'audio':'image')
      const stem=f.name.replace(/\.[^.]+$/,'').trim()
      const dupKey=stem?(kind+':'+stem.toLowerCase()):''
      if(dupKey&&seenNames.has(dupKey)){
        skipped++
        continue
      }
      if(uploadBtn)uploadBtn.textContent=list.length>1?`上传中 ${i+1}/${list.length}…`:'上传中…'
      try{
        const res=await uploadFile(kind,f,{skipDup:true})
        if(res?.skipped){
          skipped++
          if(dupKey)seenNames.add(dupKey)
        }else{
          uploaded++
          if(dupKey)seenNames.add(dupKey)
        }
      }catch(err){
        failed++
        lastErr=err.message||'上传失败'
      }
    }
    if(uploaded>0)await loadAssets(true)
    const parts=[]
    if(uploaded>0)parts.push(`已上传 ${uploaded} 个素材`)
    if(skipped>0)parts.push(`跳过 ${skipped} 个重名素材`)
    if(failed>0)parts.push(`失败 ${failed} 个${lastErr?'（'+lastErr+'）':''}`)
    toast(parts.length?parts.join('，'):'未上传任何素材',failed>0&&uploaded===0?'err':uploaded>0?'ok':'info')
  }finally{
    if(uploadBtn){uploadBtn.disabled=false;uploadBtn.textContent='＋ 上传素材'}
  }
}

let assetDropDepth=0
drawer.addEventListener('dragenter',e=>{
  if(currentPanel!=='assets'||!e.dataTransfer?.types?.includes('Files'))return
  e.preventDefault();assetDropDepth++
  drawer.classList.add('is-drop-active')
})
drawer.addEventListener('dragover',e=>{
  if(currentPanel!=='assets'||!e.dataTransfer?.types?.includes('Files'))return
  e.preventDefault();e.dataTransfer.dropEffect='copy'
})
drawer.addEventListener('dragleave',e=>{
  if(currentPanel!=='assets')return
  assetDropDepth=Math.max(0,assetDropDepth-1)
  if(assetDropDepth===0)drawer.classList.remove('is-drop-active')
})
drawer.addEventListener('drop',safe(async e=>{
  if(currentPanel!=='assets'||!e.dataTransfer?.files?.length)return
  e.preventDefault()
  assetDropDepth=0
  drawer.classList.remove('is-drop-active')
  const uploadBtn=panelBody.querySelector('.assetBar .go')
  await uploadAssetFilesBatch(e.dataTransfer.files,uploadBtn)
}))

function renderAssetsPanel(q){
  const validIds=new Set(assetItems.map(a=>Number(a.id)))
  for(const sid of [...selectedAssets])if(!validIds.has(sid))selectedAssets.delete(sid)

  const topBar=el('div',{class:'assetBar'})
  const fileIn=el('input',{type:'file',multiple:'',accept:'.jpg,.jpeg,.png,.webp,.mp4,.webm,.mp3,.wav,.ogg,.m4a'})
  fileIn.hidden=true
  const uploadBtn=btn(topBar,'＋ 上传素材',()=>fileIn.click(),'sm go')
  const selToggle=btn(topBar,assetSelectMode?'完成':'多选',()=>{
    assetSelectMode=!assetSelectMode
    if(!assetSelectMode)selectedAssets.clear()
    renderPanel()
  },'sm'+(assetSelectMode?' activeSel':''))
  selToggle.setAttribute('aria-pressed',String(assetSelectMode))
  btn(topBar,'刷新',()=>loadAssets(true),'sm')
  fileIn.onchange=safe(async()=>{
    const files=Array.from(fileIn.files||[]);fileIn.value=''
    await uploadAssetFilesBatch(files,uploadBtn)
  })
  const dropHint=el('div',{class:'assetDropHint'},'支持拖放多个文件到此面板上传 · 重名自动跳过')
  panelBody.append(fileIn,topBar,dropHint)

  const filters=[
    ['all','全部'],
    ['image','图片'],
    ['video','视频'],
    ['audio','音频'],
    ['upload','上传'],
    ['generated','生成'],
  ]
  const chipBar=el('div',{class:'assetFilters'})
  for(const [k,label] of filters){
    const c=btn(chipBar,label,()=>{assetFilter=k;renderPanel()},'assetChip'+(assetFilter===k?' active':''))
    c.setAttribute('aria-pressed',String(assetFilter===k))
  }
  panelBody.append(chipBar)

  if(assetsLoading&&!assetsLoaded){
    panelBody.append(el('div',{class:'panelNote'},'正在加载资产…'))
    return
  }
  if(assetsError){
    panelBody.append(el('div',{class:'panelNote assetErr'},assetsError))
    return
  }
  const filtered=assetItems.filter(a=>{
    if(assetFilter==='image'&&a.kind!=='image')return false
    if(assetFilter==='video'&&a.kind!=='video')return false
    if(assetFilter==='audio'&&a.kind!=='audio')return false
    if(assetFilter==='upload'&&a.source!=='upload')return false
    if(assetFilter==='generated'&&a.source==='upload')return false
    if(q){
      const normQ=typeof normalizeAssetText==='function'?normalizeAssetText(q).toLowerCase():q.toLowerCase()
      const kindCn=a.kind==='video'?'视频':a.kind==='audio'?'音频':'图片 图'
      const srcCn=a.source==='upload'?'上传':a.source==='merged'?'成片 合并':'生成'
      const idNum=String(a.id)
      const idPad=idNum.padStart(2,'0')
      const hay=`#${idNum} #${idPad} ${idNum} ${idPad} ${a.asset_name||''} ${kindCn} ${kindCn.split(' ')[0]}${idNum} ${kindCn.split(' ')[0]}${idPad} ${srcCn} ${a.kind} ${a.source} ${a.board_title||''} ${a.prompt||''} ${a.local_media||''}`.toLowerCase()
      const compactQ=normQ.replace(/\s+/g,'')
      const numMatch=compactQ.match(/^(@|#|图片|图|视频|音频|素材|资产|上传|生成)?#?0*([1-9][0-9]*)$/)
      const numPrefix=numMatch?.[1]||''
      const kindOk=!numPrefix||['@','#','素材','资产','上传','生成'].includes(numPrefix)
        ||(numPrefix==='视频'&&a.kind==='video')
        ||(numPrefix==='音频'&&a.kind==='audio')
        ||((numPrefix==='图片'||numPrefix==='图')&&a.kind==='image')
      const numHit=!!numMatch&&kindOk&&Number(a.id)===Number(numMatch[2])
      if(!hay.includes(normQ)&&!hay.replace(/\s+/g,'').includes(compactQ)&&!numHit)return false
    }
    return true
  })

  if(assetSelectMode||selectedAssets.size>0){
    const batchBar=el('div',{class:'assetBatchBar'})
    const allFilteredSelected=filtered.length>0&&filtered.every(a=>selectedAssets.has(Number(a.id)))
    btn(batchBar,allFilteredSelected?'取消全选':'全选',()=>{
      if(allFilteredSelected){
        for(const a of filtered)selectedAssets.delete(Number(a.id))
      }else{
        for(const a of filtered)selectedAssets.add(Number(a.id))
      }
      renderPanel()
    },'sm')
    const delBatchBtn=btn(batchBar,`批量删除 (${selectedAssets.size})`,async()=>{
      const ids=[...selectedAssets]
      if(!ids.length)return toast('请先勾选要删除的素材')
      if(!await uiConfirm(`确定批量删除已选中的 ${ids.length} 个素材？删除后本地文件将一并清理且无法恢复。`,{title:'批量删除素材',okText:`确认删除 ${ids.length} 项`,danger:true}))return
      const res=await api('asset_delete_batch',{asset_ids:ids})
      const removed=new Set((res?.deleted||[]).map(Number))
      assetItems=assetItems.filter(v=>!removed.has(Number(v.id)))
      for(const rid of removed)selectedAssets.delete(rid)
      if(state?.jobs)state.jobs=state.jobs.filter(v=>!removed.has(Number(v.id)))
      if(typeof results==='function')results()
      if(!selectedAssets.size)assetSelectMode=false
      renderPanel()
      const skipCount=res?.skipped?.length||0
      toast(skipCount?`已批量删除 ${removed.size} 个素材（${skipCount} 个无法删除已跳过）`:`已批量删除 ${removed.size} 个素材`)
    },'sm danger')
    delBatchBtn.disabled=selectedAssets.size===0
    if(selectedAssets.size>0){
      btn(batchBar,'清空',()=>{selectedAssets.clear();renderPanel()},'sm')
    }
    panelBody.append(batchBar)
  }

  if(!filtered.length){
    panelBody.append(el('div',{class:'panelNote'},q?'没有匹配的资产':'暂无上传或生成的素材，上传或运行节点后会展示在这里'))
    return
  }
  const grid=el('div',{class:'assetGrid'})
  for(const item of filtered){
    const itemId=Number(item.id)
    const isSelected=selectedAssets.has(itemId)
    const card=el('div',{class:'assetCard'+(isSelected?' is-selected':'')})
    const mediaBox=el('div',{class:'assetThumb',title:assetSelectMode?'点击勾选 / 取消勾选':'点击放大预览'})
    const url=apiUrl('api.php?media='+item.id)
    if(item.kind==='image'){
      const img=el('img',{src:url,alt:item.prompt||('图片 #'+item.id),loading:'lazy'})
      img.onerror=()=>img.replaceWith(el('small',{class:'assetFallback'},'图片暂不可用'))
      mediaBox.append(img)
    }else if(item.kind==='video'){
      const vid=el('video',{src:url+'#t=0.001',preload:'metadata',muted:'',playsinline:''})
      vid.muted=true;vid.playsInline=true
      vid.onerror=()=>vid.replaceWith(el('small',{class:'assetFallback'},'视频暂不可用'))
      mediaBox.append(vid,el('span',{class:'assetPlay'},'▶ '+(item.duration||10)+'s'))
    }else{
      mediaBox.append(el('div',{class:'assetAudioBadge'},'♫ '+(item.asset_name||'音频')))
    }
    const srcText=item.source==='upload'?'上传':item.source==='merged'?'成片':'生成'
    mediaBox.append(el('span',{class:'assetTag tag-'+item.source},srcText))
    const checkBtn=el('button',{
      type:'button',
      class:'assetCheck'+(isSelected?' checked':'')+(assetSelectMode?' always-show':''),
      'aria-pressed':String(isSelected),
      'aria-label':isSelected?'取消勾选此素材':'勾选此素材',
      title:isSelected?'取消勾选':'勾选以便批量删除',
    },isSelected?'✓':'')
    checkBtn.onclick=e=>{
      e.stopPropagation()
      if(selectedAssets.has(itemId))selectedAssets.delete(itemId)
      else selectedAssets.add(itemId)
      renderPanel()
    }
    mediaBox.append(checkBtn)
    mediaBox.onclick=()=>{
      if(assetSelectMode){
        if(selectedAssets.has(itemId))selectedAssets.delete(itemId)
        else selectedAssets.add(itemId)
        renderPanel()
        return
      }
      previewJob({id:item.id,kind:item.kind})
    }

    const metaTitle=item.asset_name
      ?item.asset_name
      :(item.source==='upload'
        ?('上传'+(item.kind==='video'?'视频':item.kind==='audio'?'音频':'图片'))
        :(item.source==='merged'
          ?(item.board_title?('完整成片 · '+item.board_title):'完整成片')
          :(item.board_title||'生成素材')))
    const meta=el('div',{class:'assetMeta',title:item.asset_name?(item.asset_name+(item.prompt?'\n'+item.prompt:'')):(item.prompt||metaTitle)},metaTitle)

    const ops=el('div',{class:'assetOps'})
    btn(ops,'改名',()=>renameAssetItem(item),'sm assetActPrimary')
    btn(ops,'上画布',()=>addUploadedAssetToCanvas(item),'sm assetActPrimary')
    const previewBtn=btn(ops,'',()=>previewJob({id:item.id,kind:item.kind}),'sm assetIconBtn')
    previewBtn.title='预览';previewBtn.setAttribute('aria-label','预览素材')
    previewBtn.innerHTML='<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M2.5 10s2.8-4.8 7.5-4.8S17.5 10 17.5 10s-2.8 4.8-7.5 4.8S2.5 10 2.5 10z"/><circle cx="10" cy="10" r="2.2"/></svg>'
    const ext=item.local_media&&item.local_media.includes('.')?('.'+item.local_media.split('.').pop()):(item.kind==='video'?'.mp4':item.kind==='audio'?'.mp3':'.png')
    const dlLink=el('a',{href:url,download:(item.asset_name||'muse_'+item.id)+ext,class:'assetDl assetIconBtn',title:'下载','aria-label':'下载素材'})
    dlLink.innerHTML='<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3.5v9.2M6.4 9.5L10 13.1l3.6-3.6M4 15.8h12"/></svg>'
    ops.append(dlLink)
    const delBtn=btn(ops,'',async()=>{
      if(!await uiConfirm('确定删除素材「'+metaTitle+'」？删除后本地文件将一并清理且无法恢复。',{title:'删除素材',okText:'确认删除',danger:true}))return
      await api('asset_delete',{asset_id:item.id})
      assetItems=assetItems.filter(v=>Number(v.id)!==itemId)
      selectedAssets.delete(itemId)
      if(state?.jobs)state.jobs=state.jobs.filter(v=>Number(v.id)!==itemId)
      if(typeof results==='function')results()
      renderPanel()
      toast('素材已删除')
    },'sm danger assetIconBtn')
    delBtn.title='删除';delBtn.setAttribute('aria-label','删除素材')
    delBtn.innerHTML='<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4.2 6h11.6M8 6V4.4a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1V6M6 6l.7 9.6a1.3 1.3 0 0 0 1.3 1.2h4a1.3 1.3 0 0 0 1.3-1.2L14 6"/></svg>'
    card.append(mediaBox,meta,ops)
    grid.append(card)
  }
  panelBody.append(grid)
}

$('#admin').onclick=safe(async()=>{
  if(!nodes.length)throw Error('请先添加节点')
  if(!await uiConfirm('发布独立模板？所有登录用户都能复制节点和提示词。上传素材不随模板发布，个人工作流仍然私密。',{title:'发布模板',okText:'确认发布'}))return
  if(typeof syncGroupsIntoNodes==='function')syncGroupsIntoNodes(nodes)
  await api('save',{id:0,title:$('#title').value,nodes,shared:true,publish:true})
  await refresh();showPanel('templates');toast('已发布模板副本')
})
function renderPanel(){
  if(!state)return
  const p=currentPanel,q=searchBox.value.trim().toLowerCase()
  $('#panelName').textContent=panels[p]
  searchBox.placeholder='搜索'+panels[p]
  panelBody.replaceChildren()
  const hint=text=>panelBody.append(el('div',{class:'panelNote'},text))
  if(p==='models'){
    hint('点击类别选择默认模型，已有节点保持原设置。')
    for(const kind of ['video','text','image']){
      const title=labels[kind]+'模型'
      const active=state.models.find(m=>m.id===defaultModel(kind))
      if(!(title+(active?.name||'Muse 本地模型')).toLowerCase().includes(q))continue
      const item=btn(panelBody,title,()=>chooseProvider(kind),'provider')
      item.append(el('small',{},active?.name||'Muse 本地模型'))
    }
    return
  }
  if(p==='assets'){
    renderAssetsPanel(q)
    return
  }
  const mine=p==='mine'
  const canBatchBoards=mine||!!state.user.admin
  const editingTpl=$('#shared').checked&&!!state.user.admin&&id>0
  const list=state.boards.filter(b=>(mine?Number(b.mine)&&!Number(b.shared):Number(b.shared))&&b.title.toLowerCase().includes(q))
  const validBoardIds=new Set(state.boards.filter(b=>mine?Number(b.mine)&&!Number(b.shared):Number(b.shared)).map(b=>Number(b.id)))
  for(const bid of [...selectedBoards])if(!validBoardIds.has(bid))selectedBoards.delete(bid)

  if(mine){
    const titleEdit=el('input',{class:'drawerTitleInput',value:$('#title').value,placeholder:'工作流名称','aria-label':'当前工作流名称'})
    titleEdit.oninput=()=>{
      $('#title').value=titleEdit.value
      dirty=true;syncTabs()
    }
    const bar=el('div',{class:'drawerActions'})
    btn(bar,editingTpl?'保存模板':'保存',async()=>{await save();toast(editingTpl?'模板已保存':'已保存')},'sm go')
    btn(bar,'↑ 导入',()=>$('#flowFile').click(),'sm')
    btn(bar,'导出',()=>$('#exportFlow').click(),'sm')
    panelBody.append(titleEdit,bar)
    const topOps=el('div',{class:'boardTopOps'})
    btn(topOps,'＋ 新建工作流',()=>{
      beginTab()
      if(narrow.matches)foldPanel(true)
      fresh();syncTabs();renderPanel()
    },'panelAdd')
    const selBtn=btn(topOps,boardSelectMode?'完成':'多选',()=>{
      boardSelectMode=!boardSelectMode
      if(!boardSelectMode)selectedBoards.clear()
      renderPanel()
    },'sm'+(boardSelectMode?' activeSel':''))
    selBtn.setAttribute('aria-pressed',String(boardSelectMode))
    panelBody.append(topOps)
  }else{
    if(editingTpl){
      const tplBar=el('div',{class:'tplEditBanner'})
      tplBar.append(el('small',{},'正在编辑模板'))
      const tplName=el('input',{class:'drawerTitleInput',value:$('#title').value,placeholder:'模板名称','aria-label':'编辑中的模板名称'})
      tplName.oninput=()=>{$('#title').value=tplName.value;dirty=true;syncTabs()}
      const tplOps=el('div',{class:'drawerActions tplOps'})
      btn(tplOps,'保存模板',async()=>{await save();toast('模板已更新')},'sm go')
      btn(tplOps,'另存个人',async()=>{await save(true);toast('已另存为个人工作流')},'sm')
      tplBar.append(tplName,tplOps)
      panelBody.append(tplBar)
    }
    if(canBatchBoards&&list.length){
      const tplTools=el('div',{class:'boardTopOps'})
      const selBtn=btn(tplTools,boardSelectMode?'完成多选':'多选管理',()=>{
        boardSelectMode=!boardSelectMode
        if(!boardSelectMode)selectedBoards.clear()
        renderPanel()
      },'sm'+(boardSelectMode?' activeSel':''))
      selBtn.setAttribute('aria-pressed',String(boardSelectMode))
      panelBody.append(tplTools)
    }
  }
  if(canBatchBoards&&(boardSelectMode||selectedBoards.size>0)){
    const batchBar=el('div',{class:'assetBatchBar'})
    const allSel=list.length>0&&list.every(b=>selectedBoards.has(Number(b.id)))
    btn(batchBar,allSel?'取消全选':'全选',()=>{
      if(allSel){for(const b of list)selectedBoards.delete(Number(b.id))}
      else{for(const b of list)selectedBoards.add(Number(b.id))}
      renderPanel()
    },'sm')
    const delBtn=btn(batchBar,`批量删除 (${selectedBoards.size})`,async()=>{
      const ids=[...selectedBoards]
      if(!ids.length)return toast(mine?'请先勾选要删除的工作流':'请先勾选要删除的模板')
      const kindLabel=mine?'私有工作流':'模板'
      if(!await uiConfirm(`确定永久删除已选中的 ${ids.length} 个${kindLabel}？`,{title:`批量删除${kindLabel}`,okText:`确认删除 ${ids.length} 项`,danger:true}))return
      const res=await api('delete_boards_batch',{board_ids:ids})
      const removed=new Set((res?.deleted||[]).map(Number))
      for(const rid of removed)selectedBoards.delete(rid)
      for(const t of flowTabs){
        if(removed.has(Number(t.id))){
          t.id=0;t.version=0;t.dirty=true;t.shared=false;t.jobs=[]
          if(t===activeFlow){id=0;version=0;dirty=true;$('#shared').checked=false;state.jobs=[]}
        }
      }
      if(!selectedBoards.size)boardSelectMode=false
      syncTabs();await refresh()
      const skipCount=res?.skipped?.length||0
      toast(skipCount?`已批量删除 ${removed.size} 个${kindLabel}（${skipCount} 个无法删除已跳过）`:`已批量删除 ${removed.size} 个${kindLabel}`)
    },'sm danger')
    delBtn.disabled=selectedBoards.size===0
    if(selectedBoards.size>0){
      btn(batchBar,'清空',()=>{selectedBoards.clear();renderPanel()},'sm')
    }
    panelBody.append(batchBar)
  }
  hint(mine?'仅自己可见 · 右键可重命名或删除':(state.user.admin?'右键模板可添加到工作流、编辑、重命名或删除':'右键模板可添加到我的工作流'))
  if(!list.length)hint(q?'没有匹配项':mine?'保存后会显示在这里':'暂无已发布模板')
  for(const b of list){
    const bid=Number(b.id)
    const isCurrent=bid===Number(id)&&(mine?!$('#shared').checked:$('#shared').checked)
    const isSel=canBatchBoards&&selectedBoards.has(bid)
    const row=el('div',{class:'panelRow'+(isCurrent?' current':'')+(isSel?' is-selected':'')})
    const openBtn=el('button',{type:'button',class:'boardItemBtn',title:boardSelectMode?'点击勾选 / 取消勾选':b.title+(mine?'（右键：重命名 / 删除）':'（右键：更多操作）')})
    if(canBatchBoards&&boardSelectMode){
      const chk=el('span',{class:'boardCheck'+(isSel?' checked':''),'aria-hidden':'true'},isSel?'✓':'')
      openBtn.append(chk)
    }
    const ic=el('span',{class:'rowIcon','aria-hidden':'true'})
    ic.innerHTML=mine
      ?'<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5.2 3.2h6.4l3.6 3.6v9.4a1.6 1.6 0 0 1-1.6 1.6H5.2a1.6 1.6 0 0 1-1.6-1.6V4.8a1.6 1.6 0 0 1 1.6-1.6z"/><path d="M11.4 3.4v3.4h3.4"/></svg>'
      :'<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3.4" y="3.6" width="13.2" height="4.8" rx="1.4"/><rect x="3.4" y="10.8" width="5.2" height="5.6" rx="1.4"/><rect x="10.6" y="10.8" width="6" height="5.6" rx="1.4"/></svg>'
    openBtn.append(ic,el('span',{class:'rowLabel'},b.title))
    openBtn.onclick=safe(async()=>{
      if(canBatchBoards&&boardSelectMode){
        if(selectedBoards.has(bid))selectedBoards.delete(bid)
        else selectedBoards.add(bid)
        renderPanel()
        return
      }
      await openBoard(b,false)
    })
    row.append(openBtn)
    row.oncontextmenu=e=>showBoardContextMenu(e,b,!mine)
    panelBody.append(row)
  }
}
function modelForm(m,initial='video'){
  modal(m?'编辑在线模型':'配置在线模型')
  const form=el('form',{class:'modelForm'})
  const kind=el('select')
  for(const [value,label] of [['video','视频'],['text','文字'],['image','图片']])kind.add(new Option(label+'模型',value))
  kind.value=m?.kind||initial;kind.disabled=!!m
  const name=el('input',{required:'',placeholder:'服务商提供的模型 ID',maxlength:'64'})
  name.value=m?.name||'';name.readOnly=!!m
  const url=el('input',{type:'url',required:'',placeholder:'https://api.example.com/v1'})
  url.value=m?.base_url||''
  const key=el('input',{type:'password',autocomplete:'new-password',placeholder:m?'不修改时留空':'Bearer API Key'})
  key.required=!m
  const info=el('small')
  kind.onchange=()=>info.textContent=({text:'POST /v1/chat/completions · 非流式文字回复',image:'POST /v1/images/generations · 返回 data[0].url',video:'POST /v1/videos · 使用任务 ID 轮询，成功后返回视频 URL'})[kind.value]
  kind.onchange()
  form.append('类型',kind,info,'模型 ID',name,'接口地址',url,'API Key',key,el('small',{},'所有用户可调用该模型。请确认服务商支持上述接口，任务提示词和参考图将发送至该服务。'))
  const submit=el('button',{class:'go',type:'submit'},'保存并启用')
  const errBox=el('small',{style:'color:#ff9dad'})
  form.append(errBox,submit);side.append(form)
  form.onsubmit=async e=>{
    e.preventDefault();submit.disabled=true;errBox.textContent=''
    try{
      const modelId=await api('model_save',{id:m?.id||0,kind:kind.value,name:name.value,base_url:url.value,api_key:key.value})
      key.value='';$('#modal').close();await refresh();setDefault(kind.value,Number(modelId));draw();showPanel('models')
    }catch(err){errBox.textContent=err.message}finally{submit.disabled=false}
  }
  if(m)btn(side,m.status==='disabled'?'启用模型':'停用模型',async()=>{
    await api('pool_toggle',{id:m.id,enable:m.status==='disabled'})
    $('#modal').close();await refresh();draw()
  })
}
function modelControl(n,card,ta){
  if(n.heading||(n.kind==='text'&&!isWriter(n))||!['text','image','video'].includes(n.kind))return
  const select=el('select',{class:'modelPick','aria-label':'选择模型'})
  const text=n.kind==='text'
  select.add(new Option('Muse 本地模型','0'))
  for(const m of state.models||[])if(m.kind===n.kind&&m.status==='active')select.add(new Option(m.name,String(m.id)))
  select.value=String(n.modelId||0)
  if(select.selectedIndex===-1){
    select.add(new Option('模型不可用，请切换',String(n.modelId)))
    select.value=String(n.modelId)
  }
  ta.before(select)
  if(text)btn(card.querySelector('.row'),'生成文字 · '+state.prices.text+' 分',()=>run(n),'go')

  select.onchange=()=>{
    if(text)n.generator=true
    const was=dirty
    n.modelId=Number(select.value);dirty=true
    if(!was)syncTabs()
  }
}
function textResult(parent,j,n){
  parent.append(el('pre',{class:'textOutput'},j.output||'未返回文字'))
  if(n&&j.output)btn(parent,'连接新文本节点',()=>createResultText(n,j),'sm')
}
