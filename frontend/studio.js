'use strict'
const panels={mine:'我的工作流',models:'模型列表',templates:'模板',assets:'资产'}
const drawer=$('#drawer'),panelBody=$('#panelBody'),searchBox=$('#panelSearch')
const narrow=matchMedia('(max-width: 1050px)')
let currentPanel='mine'
let assetItems=[],assetFilter='all',assetsLoaded=false,assetsLoading=false,assetsError=''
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
  if(!state)return
  if(assetsLoading)return
  if(assetsLoaded&&!force)return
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
  const next=prompt(isTpl?'重命名模板':'重命名工作流',b.title)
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
    btn(menu,'重命名',safe(async()=>{hidePopup();await renameBoardItem(b,false)}))
    btn(menu,'删除',safe(async()=>{hidePopup();await deleteBoardItem(b,false)}),'danger')
  }else{
    btn(menu,'添加到我的工作流',safe(async()=>{hidePopup();await cloneTemplateToMine(b)}))
    if(state.user.admin){
      btn(menu,'编辑',safe(async()=>{hidePopup();await openBoard(b,true)}))
      btn(menu,'重命名',safe(async()=>{hidePopup();await renameBoardItem(b,true)}))
      btn(menu,'删除',safe(async()=>{hidePopup();await deleteBoardItem(b,true)}),'danger')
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
    n.filename=item.local_media||('muse_'+item.id+'.'+(item.kind==='video'?'mp4':item.kind==='audio'?'mp3':'png'))
    dirty=true;draw();syncTabs()
    toast('已将素材 #'+item.id+' 添加到画布')
  }
}

function renderAssetsPanel(q){
  const topBar=el('div',{class:'assetBar'})
  const fileIn=el('input',{type:'file',accept:'.jpg,.jpeg,.png,.webp,.mp4,.webm,.mp3,.wav,.ogg,.m4a'})
  fileIn.hidden=true
  const uploadBtn=btn(topBar,'＋ 上传素材',()=>fileIn.click(),'sm go')
  btn(topBar,'刷新',safe(()=>loadAssets(true)),'sm')
  fileIn.onchange=safe(async()=>{
    const f=fileIn.files[0];fileIn.value=''
    if(!f)return
    const ext=(f.name.split('.').pop()||'').toLowerCase()
    const kind=f.type.startsWith('video/')||['mp4','webm'].includes(ext)?'video'
      :(f.type.startsWith('audio/')||['mp3','wav','ogg','m4a'].includes(ext)?'audio':'image')
    uploadBtn.disabled=true;uploadBtn.textContent='上传中…'
    try{
      await uploadFile(kind,f)
      toast('素材已上传至资产库')
      await loadAssets(true)
    }finally{uploadBtn.disabled=false;uploadBtn.textContent='＋ 上传素材'}
  })
  panelBody.append(fileIn,topBar)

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
      const hay=`#${a.id} ${a.kind} ${a.source} ${a.board_title||''} ${a.prompt||''}`.toLowerCase()
      if(!hay.includes(q))return false
    }
    return true
  })
  if(!filtered.length){
    panelBody.append(el('div',{class:'panelNote'},q?'没有匹配的资产':'暂无上传或生成的素材，上传或运行节点后会展示在这里'))
    return
  }
  const grid=el('div',{class:'assetGrid'})
  for(const item of filtered){
    const card=el('div',{class:'assetCard'})
    const mediaBox=el('div',{class:'assetThumb',title:'点击放大预览'})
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
      mediaBox.append(el('div',{class:'assetAudioBadge'},'♫ 音频 #'+item.id))
    }
    const srcText=item.source==='upload'?'上传':item.source==='merged'?'成片':'生成'
    mediaBox.append(el('span',{class:'assetTag tag-'+item.source},srcText))
    mediaBox.onclick=()=>previewJob({id:item.id,kind:item.kind})

    const metaTitle=item.source==='upload'
      ?('上传'+(item.kind==='video'?'视频':item.kind==='audio'?'音频':'图片')+' #'+item.id)
      :(item.source==='merged'
        ?('完整成片 #'+(item.id)+(item.board_title?' · '+item.board_title:''))
        :((item.board_title||'生成素材')+' · #'+item.id))
    const meta=el('div',{class:'assetMeta',title:item.prompt||metaTitle},metaTitle)

    const ops=el('div',{class:'assetOps'})
    btn(ops,'预览',()=>previewJob({id:item.id,kind:item.kind}),'sm')
    const ext=item.local_media&&item.local_media.includes('.')?('.'+item.local_media.split('.').pop()):(item.kind==='video'?'.mp4':item.kind==='audio'?'.mp3':'.png')
    ops.append(el('a',{href:url,download:'muse_'+item.id+ext,class:'assetDl'},'下载'))
    if(item.source==='upload'){
      btn(ops,'上画布',()=>addUploadedAssetToCanvas(item),'sm')
    }
    btn(ops,'删除',async()=>{
      if(!await uiConfirm('确定删除素材「'+metaTitle+'」？删除后本地文件将一并清理且无法恢复。',{title:'删除素材',okText:'确认删除',danger:true}))return
      await api('asset_delete',{asset_id:item.id})
      assetItems=assetItems.filter(v=>Number(v.id)!==Number(item.id))
      if(state?.jobs)state.jobs=state.jobs.filter(v=>Number(v.id)!==Number(item.id))
      if(typeof results==='function')results()
      renderPanel()
      toast('素材已删除')
    },'sm danger')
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
  const editingTpl=$('#shared').checked&&!!state.user.admin&&id>0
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
    btn(panelBody,'＋ 新建工作流',()=>{
      beginTab()
      if(narrow.matches)foldPanel(true)
      fresh();syncTabs();renderPanel()
    },'panelAdd')
  }else if(editingTpl){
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
  hint(mine?'仅自己可见 · 右键可重命名或删除':(state.user.admin?'右键模板可添加到工作流、编辑、重命名或删除':'右键模板可添加到我的工作流'))
  const list=state.boards.filter(b=>(mine?Number(b.mine)&&!Number(b.shared):Number(b.shared))&&b.title.toLowerCase().includes(q))
  if(!list.length)hint(q?'没有匹配项':mine?'保存后会显示在这里':'暂无已发布模板')
  for(const b of list){
    const isCurrent=Number(b.id)===Number(id)&&(mine?!$('#shared').checked:$('#shared').checked)
    const row=el('div',{class:'panelRow'+(isCurrent?' current':'')})
    const openBtn=el('button',{type:'button',class:'boardItemBtn',title:b.title+(mine?'（右键：重命名 / 删除）':'（右键：更多操作）')})
    const ic=el('span',{class:'rowIcon','aria-hidden':'true'})
    ic.innerHTML=mine
      ?'<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5.2 3.2h6.4l3.6 3.6v9.4a1.6 1.6 0 0 1-1.6 1.6H5.2a1.6 1.6 0 0 1-1.6-1.6V4.8a1.6 1.6 0 0 1 1.6-1.6z"/><path d="M11.4 3.4v3.4h3.4"/></svg>'
      :'<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3.4" y="3.6" width="13.2" height="4.8" rx="1.4"/><rect x="3.4" y="10.8" width="5.2" height="5.6" rx="1.4"/><rect x="10.6" y="10.8" width="6" height="5.6" rx="1.4"/></svg>'
    openBtn.append(ic,el('span',{class:'rowLabel'},b.title))
    openBtn.onclick=safe(()=>openBoard(b,false))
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
