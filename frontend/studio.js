'use strict'
const panels={mine:'我的工作流',models:'模型列表',templates:'模板'}
const drawer=$('#drawer'),panelBody=$('#panelBody'),searchBox=$('#panelSearch')
const narrow=matchMedia('(max-width: 1050px)')
let currentPanel='mine'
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
}
$('#fold').onclick=()=>foldPanel(!drawer.hidden)
$('#foldLeft').onclick=()=>foldPanel(true)
foldPanel(narrow.matches)
narrow.onchange=()=>foldPanel(narrow.matches)
for(const b of document.querySelectorAll('[data-panel]'))b.onclick=safe(async()=>{
  if(!drawer.hidden&&currentPanel===b.dataset.panel)return foldPanel(true)
  showPanel(b.dataset.panel)
  await refresh()
})
searchBox.oninput=()=>renderPanel()
async function openBoard(b){
  if(switchExisting(b))return
  const v=await api('load',{id:Number(b.id)})
  if(!v)throw Error('工作流不可用，请刷新列表')
  if(switchExisting(b))return
  const graph=JSON.parse(v.graph),copy=Number(v.shared)===1
  beginTab();stamp++;nodes=graph;selected.clear();state.jobs=[]
  id=copy?0:Number(v.id);version=copy?0:Number(v.version)
  dirty=copy;$('#title').value=v.title;$('#shared').checked=false
  if(narrow.matches)foldPanel(true)
  draw();if(copy)fitView();else restoreView();syncTabs();renderPanel();await refresh()
  if(copy)toast('正在试用模板，保存后仅自己可见')
}
$('#admin').onclick=safe(async()=>{
  if(!nodes.length)throw Error('请先添加节点')
  if(!confirm('发布独立模板？所有登录用户都能复制节点和提示词。上传素材不随模板发布，个人工作流仍然私密。'))return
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
  const mine=p==='mine'
  if(mine)btn(panelBody,'＋ 新建工作流',()=>{
    beginTab()
    if(narrow.matches)foldPanel(true)
    fresh();syncTabs();renderPanel()
  },'panelAdd')
  hint(mine?'仅自己可见':'试用后可保存为个人工作流')
  const list=state.boards.filter(b=>(mine?Number(b.mine)&&!Number(b.shared):Number(b.shared))&&b.title.toLowerCase().includes(q))
  if(!list.length)hint(q?'没有匹配项':mine?'保存后会显示在这里':'暂无已发布模板')
  for(const b of list){
    const row=el('div',{class:'panelRow'+(Number(b.id)===Number(id)?' current':'')})
    btn(row,b.title,()=>openBoard(b)).title=b.title
    if(mine){
      btn(row,'删除',async()=>{
        if(!confirm('确定永久删除私有工作流“'+b.title+'”？'))return
        await api('delete_board',{id:b.id})
        for(const t of flowTabs){
          if(Number(t.id)===Number(b.id)){
            t.id=0;t.version=0;t.dirty=true;t.jobs=[]
            if(t===activeFlow){id=0;version=0;dirty=true;state.jobs=[]}
          }
        }
        syncTabs();await refresh();toast('工作流已删除')
      },'minor danger')
    }else{
      btn(row,'试用',()=>openBoard(b),'minor')
      if(state.user.admin&&Number(b.mine))btn(row,'下架',async()=>{
        if(!confirm('下架此模板并转为私有工作流？'))return
        await api('unpublish',{id:b.id});await refresh()
      },'minor')
    }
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
