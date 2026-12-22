'use strict'
const assetWords={tailFrame:'图片',loadImage:'图片',loadVideo:'视频',loadAudio:'音频'}
const assetTag=a=>'@'+assetWords[a.kind]+a.assetNo
const plainText=n=>n.kind==='text'&&!isWriter(n)&&!n.heading
function numberAssets(){
  for(const word of new Set(Object.values(assetWords))){
    const list=nodes.filter(n=>assetWords[n.kind]===word),used=new Set()
    for(const n of list){
      if(!Number.isSafeInteger(n.assetNo)||n.assetNo<1||n.assetNo>999999||used.has(n.assetNo))delete n.assetNo
      else used.add(n.assetNo)
    }
    // A deleted reference must not silently point at the next upload.
    for(const n of nodes)if(n.kind==='text'){
      for(const m of n.text.matchAll(new RegExp('@'+word+'([0-9]+)','g')))used.add(Number(m[1]))
    }
    let i=1
    for(const a of list)if(!a.assetNo){
      while(used.has(i))i++
      a.assetNo=i;used.add(i)
    }
  }
}
function validateTextLink(n,a){
  if(plainText(n)){
    if(fileKinds[a.kind])return
    if(!isWriter(a))throw Error('文本节点左侧可连接加载素材或文字模型')
    if(inputs(n).some(k=>isWriter(find(k))&&k!==a.id))throw Error('请先断开已有文字模型')
  }else if(!plainText(a))throw Error('请将文本节点接入文字模型')
  const seen=new Set()
  function upstream(v){
    if(!v||seen.has(v.id))return false
    seen.add(v.id)
    return v===n||inputs(v).some(k=>upstream(find(k)))
  }
  if(upstream(a))throw Error('不能循环连接，请添加新的文本节点接收结果')
}
function latestText(writer){
  return state.jobs.find(j=>j.node===writer.id&&j.kind==='text'&&j.state==='done'&&j.output)
}
function fillResult(n,j){
  if(new TextEncoder().encode(j.output).length>16000)throw Error('结果超过 16000 字节，请从任务中复制需要的部分')
  n.text=j.output;n.followJob=Number(j.id);dirty=true
  cardOf(n).querySelector('textarea').value=n.text
}
function syncTextResults(){
  for(const n of nodes.filter(plainText)){
    const writer=inputs(n).map(find).map(relaySource).find(a=>a&&isWriter(a))
    if(!writer)continue
    const j=latestText(writer),button=cardOf(n).querySelector('.followText')
    if(!j){button.textContent='等待文字模型生成';button.disabled=true;continue}
    const long=new TextEncoder().encode(j.output).length>16000
    if(!long&&((!n.text&&n.followJob!==0)||n.followJob)&&Number(j.id)!==n.followJob)fillResult(n,j)
    const synced=Number(j.id)===n.followJob
    button.disabled=synced||long
    button.textContent=long?'结果过长，请从任务中复制':synced?'已同步 · 任务 '+j.id:'使用最新提示词 · 任务 '+j.id
  }
}
function createResultText(writer,j){
  if(!isWriter(writer)||!nodes.includes(writer))throw Error('找不到原文字模型节点')
  if(new TextEncoder().encode(j.output).length>16000)throw Error('结果过长，请复制需要的部分')
  const width=cardOf(writer).offsetWidth
  let x=writer.x+width+72,y=writer.y
  if(x>3000)x=Math.max(0,writer.x-352)
  for(let i=0;i<40&&nodes.some(a=>Math.abs(a.x-x)<280&&Math.abs(a.y-y)<220);i++)y=(y+260)%3001
  addAt('text',x,y)
  const n=nodes.at(-1)
  setInputs(n,[writer.id])
  n.text=j.output
  if(latestText(writer)?.id===j.id)n.followJob=Number(j.id)
  draw();focusNode(n)
}
function setupText(n,card,ta){
  if(fileKinds[n.kind]){
    ta.before(el('small',{class:'assetLabel'},assetTag(n)+(n.filename?' · '+n.filename:'')))
    return
  }
  if(isWriter(n)){
    ta.hidden=true
    return
  }
  if(!plainText(n))return
  ta.placeholder='输入文本，键入 @ 引用图片、视频或音频'
  const writer=inputs(n).map(find).map(relaySource).find(a=>a&&isWriter(a))
  if(writer){
    const follow=btn(card,'等待文字模型生成',()=>{
      const j=latestText(writer)
      if(j&&(!n.text||confirm('用最新提示词替换当前编辑内容？'))){
        fillResult(n,j);syncTextResults();renderOutputs()
      }
    },'sm followText')
    ta.before(follow)
  }
  const tags=el('div',{class:'assetTags'}),list=el('div',{class:'mentionList'})
  ta.after(tags,list)
  let start=-1,active=0
  function insert(a,at){
    const end=ta.selectionEnd
    const value=ta.value.slice(0,at)+assetTag(a)+' '+ta.value.slice(end)
    const pos=at+assetTag(a).length+1
    n.text=value;dirty=true;n.followJob=0
    if(!inputs(n).some(k=>relaySource(find(k))===a)){
      checkConnection(a,n,signalOf(a))
      setInputs(n,[...inputs(n),a.id]);draw()
    }else{
      ta.value=value;list.hidden=true;renderOutputs();syncTextResults()
    }
    const field=cardOf(n).querySelector('textarea')
    field.focus();field.setSelectionRange(pos,pos)
  }
  for(const a of inputs(n).map(find).map(relaySource).filter(a=>a&&fileKinds[a.kind])){
    const tag=btn(tags,assetTag(a),()=>insert(a,ta.selectionStart),'sm')
    tag.title=(a.filename||'尚未加载文件')+' · 点击插入'
    tag.onpointerdown=e=>e.preventDefault()
  }
  const choicesForText=nodes.filter(a=>fileKinds[a.kind])
  function suggest(){
    const match=ta.value.slice(0,ta.selectionStart).match(/@([图片视频音频0-9]*)$/)
    list.replaceChildren();list.hidden=!match
    if(!match)return
    start=ta.selectionStart-match[0].length;active=0
    for(const a of choicesForText.filter(a=>assetTag(a).startsWith(match[0]))){
      const option=btn(list,assetTag(a)+' · '+(a.filename||'节点 #'+(nodes.indexOf(a)+1)),()=>insert(a,start))
      option.onpointerdown=e=>e.preventDefault()
    }
    if(list.firstChild)list.firstChild.classList.add('active')
    else list.textContent='请先添加对应的加载节点'
  }
  list.hidden=true
  ta.addEventListener('input',()=>{suggest();syncTextResults()})
  ta.onblur=()=>{list.hidden=true}
  ta.onkeydown=e=>{
    if(list.hidden||e.isComposing)return
    if(e.key==='Escape'){list.hidden=true;return}
    const items=list.children
    if(!items.length)return
    if(e.key==='Enter'){e.preventDefault();items[active].click()}
    if(e.key==='ArrowDown'||e.key==='ArrowUp'){
      e.preventDefault();items[active].classList.remove('active')
      active=(active+(e.key==='ArrowDown'?1:-1)+items.length)%items.length
      items[active].classList.add('active');items[active].scrollIntoView({block:'nearest'})
    }
  }
}
