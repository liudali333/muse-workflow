'use strict'
const assetWords={tailFrame:'图片',loadImage:'图片',loadVideo:'视频',loadAudio:'音频'}
const assetTag=a=>'@'+assetWords[a.kind]+a.assetNo
const plainText=n=>n.kind==='text'&&!isWriter(n)&&!n.heading
const isTextSource=n=>isWriter(n)||n?.kind==='split'
const autoLinkedAssets=new WeakMap()
const blockedAutoAssets=new WeakMap()

function normalizeAssetText(raw){
  return String(raw||'').replace(/[Ａ-Ｚａ-ｚ０-９＠＃－＿]/g,ch=>String.fromCharCode(ch.charCodeAt(0)-0xFEE0)).replace(/\u3000/g,' ')
}
function parseAssetNum(raw){
  const s=normalizeAssetText(raw).trim()
  if(!s)return 0
  const dm=s.match(/^0*([1-9][0-9]*)$/)
  if(dm){
    const v=Number(dm[1])
    return Number.isSafeInteger(v)&&v>=1&&v<=999999?v:0
  }
  const n=cnDigitToNum(s)
  return Number.isSafeInteger(n)&&n>=1&&n<=99?n:0
}
function assetWordFromToken(tok){
  const t=normalizeAssetText(tok).trim().toLowerCase()
  if(t==='尾帧')return {word:'图片',preferTail:true}
  if(['图片','图','参考图','素材图','首帧图','底图','原图','image','img','pic','photo'].includes(t)){
    return {word:'图片',preferTail:false}
  }
  if(['视频','video','vid'].includes(t))return {word:'视频',preferTail:false}
  if(['音频','配音','audio','bgm'].includes(t))return {word:'音频',preferTail:false}
  return {word:'',preferTail:false}
}
function extractAssetRefs(rawText){
  const norm=normalizeAssetText(rawText)
  if(!norm)return []
  let work=norm
  const refs=[]
  const mask=(start,len)=>{work=work.slice(0,start)+' '.repeat(len)+work.slice(start+len)}
  const scan=(re,handler)=>{
    const hits=[]
    for(const m of work.matchAll(re))hits.push({m,index:m.index,len:m[0].length})
    for(const {m,index,len} of hits){
      if(handler(m,index))mask(index,len)
    }
  }
  // 1. Explicit @ + media word + number (e.g. @图片1, @图片01, @图1, @尾帧1, @视频01, @音频1, @img01)
  scan(/@\s*(参考图|素材图|首帧图|底图|原图|图片|图|尾帧|视频|音频|配音|image|img|pic|photo|video|vid|audio|bgm)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*|[一二三四五六七八九十两]{1,3})(?![0-9a-zA-Z]|[:：\/]\d)/gi,(m,pos)=>{
    const num=parseAssetNum(m[2])
    if(num<1)return false
    const {word,preferTail}=assetWordFromToken(m[1])
    if(!word)return false
    refs.push({explicit:true,word,preferTail,num,name:'',raw:m[0].trim(),pos})
    return true
  })
  // 2. Explicit @ + #/keyword/number (e.g. @#01, @#1, @01, @1, @素材01, @资产#01)
  scan(/(?<![a-zA-Z0-9._+-])@\s*(?:#\s*|(?:素材|资产|节点)\s*#?\s*)?(0*[1-9][0-9]*)(?![0-9a-zA-Z.]|[:：\/]\d)/g,(m,pos)=>{
    const num=parseAssetNum(m[1])
    if(num<1)return false
    refs.push({explicit:true,word:'',preferTail:false,num,name:'',raw:m[0].trim(),pos})
    return true
  })
  // 3a. Fuzzy 2+ char Chinese media word + number (e.g. 图片1, 图片01, 图片 1, 图片#01, 参考图1, 尾帧1, 视频01, 音频1)
  scan(/(参考图|素材图|首帧图|底图|原图|图片|尾帧|视频|音频|配音)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*|[一二三四五六七八九十两]{1,3})(?![0-9a-zA-Z%]|[:：\/.]\d)/g,(m,pos)=>{
    const num=parseAssetNum(m[2])
    if(num<1)return false
    const {word,preferTail}=assetWordFromToken(m[1])
    if(!word)return false
    refs.push({explicit:false,word,preferTail,num,name:'',raw:m[0].trim(),pos})
    return true
  })
  // 3b. Fuzzy single-char 图 + number (e.g. 图1, 图01, 图#01), avoiding 构图/地图/蓝图/意图/试图/企图/宏图/版图/贪图/妄图
  scan(/(?<![构地蓝意试企宏版贪妄])图\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*|[一二三四五六七八九十两]{1,3})(?![0-9a-zA-Z%秒分]|[:：\/.]\d)/g,(m,pos)=>{
    const num=parseAssetNum(m[1])
    if(num<1)return false
    refs.push({explicit:false,word:'图片',preferTail:false,num,name:'',raw:m[0].trim(),pos})
    return true
  })
  // 3c. Fuzzy English media word + number (e.g. img1, img01, image 01, video1, audio1)
  scan(/(?<![a-zA-Z0-9_])(image|img|pic|photo|video|vid|audio|bgm)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*)(?![0-9a-zA-Z%]|[:：\/.]\d)/gi,(m,pos)=>{
    const num=parseAssetNum(m[2])
    if(num<1)return false
    const {word,preferTail}=assetWordFromToken(m[1])
    if(!word)return false
    refs.push({explicit:false,word,preferTail,num,name:'',raw:m[0].trim(),pos})
    return true
  })
  // 4a. Fuzzy 素材/资产/节点 + number (e.g. 素材01, 资产#01, 节点#1)
  scan(/(?:素材|资产|节点)\s*(?:[#\-_]\s*)?(0*[1-9][0-9]*)(?![0-9a-zA-Z%]|[:：\/.]\d)/g,(m,pos)=>{
    const num=parseAssetNum(m[1])
    if(num<1)return false
    refs.push({explicit:false,word:'',preferTail:false,num,name:'',raw:m[0].trim(),pos})
    return true
  })
  // 4b. Fuzzy #01 / #1 standalone hash reference (no space after #, excludes ## headings & hex colors)
  scan(/(?<![#a-zA-Z0-9])#(0*[1-9][0-9]*)(?![0-9a-zA-Z%#]|[:：\/.]\d)/g,(m,pos)=>{
    const num=parseAssetNum(m[1])
    if(num<1)return false
    refs.push({explicit:false,word:'',preferTail:false,num,name:'',raw:m[0].trim(),pos})
    return true
  })
  // 5. Optional @title / @filename match
  scan(/(?<![a-zA-Z0-9._+-])@([^\s@，。；：、！？,.!?;:()（）\[\]【】]{1,32})/g,(m,pos)=>{
    const name=m[1].trim()
    if(!name)return false
    refs.push({explicit:false,word:'',preferTail:false,num:0,name,raw:m[0].trim(),pos})
    return true
  })
  refs.sort((a,b)=>a.pos-b.pos)
  return refs
}
function assetMetaMatchesHash(node,num){
  const title=normalizeAssetText(node.title||'')
  const filename=normalizeAssetText(node.filename||'')
  const stem=filename.replace(/\.[a-z0-9]{1,8}$/i,'')
  for(const text of [title,stem]){
    if(!text)continue
    for(const m of text.matchAll(/(?<![#a-zA-Z0-9])#(0*[1-9][0-9]*)(?![0-9a-zA-Z])/g)){
      if(parseAssetNum(m[1])===num)return true
    }
  }
  const lead=stem.match(/^0*([1-9][0-9]*)(?:$|[\s_\-.\u4e00-\u9fa5])/)
  if(lead&&parseAssetNum(lead[1])===num)return true
  return false
}
function assetMetaMatchesNum(node,num){
  if(assetMetaMatchesHash(node,num))return true
  const title=normalizeAssetText(node.title||'')
  const filename=normalizeAssetText(node.filename||'')
  const stem=filename.replace(/\.[a-z0-9]{1,8}$/i,'')
  for(const text of [title,stem]){
    if(!text)continue
    for(const m of text.matchAll(/(?:图片|图|尾帧|视频|音频|素材|资产|img|image|video|audio)\s*[#\-_]?\s*(0*[1-9][0-9]*)(?![0-9])/gi)){
      if(parseAssetNum(m[1])===num)return true
    }
  }
  return false
}
function allAssetCandidates(){
  const out=[]
  let tailCounter=0
  nodes.forEach((a,idx)=>{
    const word=assetWords[a.kind]
    if(!word)return
    const tailOrdinal=a.kind==='tailFrame'?(++tailCounter):0
    out.push({
      node:a,
      word,
      assetNo:Number.isSafeInteger(a.assetNo)?a.assetNo:0,
      serial:idx+1,
      tailOrdinal,
      assetId:Number.isSafeInteger(Number(a.assetId))?Number(a.assetId):0,
    })
  })
  return out
}
function resolveAssetRef(ref,candidates,preferredIds=null){
  if(!candidates.length)return null
  const kindRank={loadImage:0,tailFrame:1,loadVideo:2,loadAudio:3}
  const sortCands=list=>list.slice().sort((a,b)=>{
    const pa=preferredIds?.has(a.node.id)?0:1
    const pb=preferredIds?.has(b.node.id)?0:1
    if(pa!==pb)return pa-pb
    const ka=kindRank[a.node.kind]??9,kb=kindRank[b.node.kind]??9
    if(ka!==kb)return ka-kb
    return a.serial-b.serial
  })
  if(ref.name){
    const q=normalizeAssetText(ref.name).toLowerCase()
    const exact=[],partial=[]
    for(const c of candidates){
      const title=normalizeAssetText(c.node.title||'').toLowerCase()
      const file=normalizeAssetText(c.node.filename||'').toLowerCase()
      const stem=file.replace(/\.[a-z0-9]{1,8}$/i,'')
      if((title&&title===q)||(file&&file===q)||(stem&&stem===q))exact.push(c)
      else if(q.length>=2&&((title&&title.includes(q))||(stem&&stem.includes(q))))partial.push(c)
    }
    if(exact.length)return sortCands(exact)[0].node
    if(partial.length===1)return partial[0].node
    return null
  }
  const num=Number(ref.num)
  if(!Number.isSafeInteger(num)||num<1)return null
  if(ref.word){
    const pool=candidates.filter(c=>c.word===ref.word)
    if(!pool.length)return null
    if(ref.preferTail){
      const tails=pool.filter(c=>c.node.kind==='tailFrame')
      const m=tails.filter(c=>c.tailOrdinal===num||assetMetaMatchesNum(c.node,num)||c.assetNo===num)
      if(m.length)return sortCands(m)[0].node
    }
    const byNo=pool.filter(c=>c.assetNo===num)
    if(byNo.length)return sortCands(byNo)[0].node
    const byMeta=pool.filter(c=>assetMetaMatchesNum(c.node,num))
    if(byMeta.length)return sortCands(byMeta)[0].node
    const byAssetId=pool.filter(c=>c.assetId===num)
    if(byAssetId.length)return sortCands(byAssetId)[0].node
    return null
  }
  // Generic hash/number reference (#01, #1, @#01, 素材01, 资产#01) — match by assetNo (1/01, 2/02), NOT canvas node serial
  const byMeta=candidates.filter(c=>assetMetaMatchesHash(c.node,num))
  if(byMeta.length)return sortCands(byMeta)[0].node
  const byNo=candidates.filter(c=>c.assetNo===num)
  if(byNo.length)return sortCands(byNo)[0].node
  const byAssetId=candidates.filter(c=>c.assetId===num)
  if(byAssetId.length)return sortCands(byAssetId)[0].node
  return null
}
function matchAssetsInText(text,node=null){
  const refs=extractAssetRefs(text)
  const matched=new Map()
  if(!refs.length)return matched
  const candidates=allAssetCandidates()
  if(!candidates.length)return matched
  const preferred=node?new Set(inputs(node).map(k=>relaySource(find(k))?.id).filter(Boolean)):null
  for(const ref of refs){
    const hit=resolveAssetRef(ref,candidates,preferred)
    if(!hit)continue
    if(!matched.has(hit))matched.set(hit,[])
    if(!matched.get(hit).includes(ref.raw))matched.get(hit).push(ref.raw)
  }
  return matched
}
function markManualDisconnectAsset(n,sourceId){
  if(!n||!sourceId)return
  const resolved=relaySource(find(sourceId))
  const tid=resolved?.id||sourceId
  let set=blockedAutoAssets.get(n)
  if(!set){set=new Set();blockedAutoAssets.set(n,set)}
  set.add(tid)
  autoLinkedAssets.get(n)?.delete(tid)
  autoLinkedAssets.get(n)?.delete(sourceId)
}
function clearBlockedAutoAssets(n){
  if(n)blockedAutoAssets.delete(n)
}
function syncRefsButton(n,card=cardOf(n)){
  if(!card)return
  const count=inputs(n).length
  let b=card.querySelector('button.refs')
  if(!count){if(b)b.remove();return}
  if(!b){
    b=btn(card,'管理 '+count+' 个输入',()=>{link='';changeInput(n)},'sm refs')
    const footer=card.querySelector('footer')
    if(footer)card.insertBefore(b,footer)
  }else{
    b.textContent='管理 '+count+' 个输入'
  }
}
function renderTextAssetTags(n,card=cardOf(n)){
  if(!card||!plainText(n))return
  const tags=card.querySelector('.assetTags')
  const ta=card.querySelector('textarea')
  if(!tags||!ta)return
  const matched=matchAssetsInText(n.text,n)
  const connected=inputs(n).map(find).map(relaySource).filter(a=>a&&fileKinds[a.kind])
  const seen=new Set()
  const list=[]
  for(const a of connected){
    if(seen.has(a.id))continue
    seen.add(a.id)
    list.push(a)
  }
  tags.replaceChildren()
  for(const a of list){
    const tokens=matched.get(a)
    const isMatched=!!tokens?.length
    const missing=!a.assetId
    const label=(isMatched?'✓ ':'')+assetTag(a)+(missing?' · 待加载':'')
    const cls='sm'+(isMatched?' matched':'')+(missing?' unloaded':'')
    const tag=btn(tags,label,()=>{
      const at=ta.selectionStart??ta.value.length
      const end=ta.selectionEnd??at
      const value=ta.value.slice(0,at)+assetTag(a)+' '+ta.value.slice(end)
      const pos=at+assetTag(a).length+1
      n.text=value;dirty=true;n.followJob=0;n.followSplit=''
      ta.value=value
      clearBlockedAutoAssets(n)
      autoMatchTextAssets(n,{live:true})
      ta.focus();ta.setSelectionRange(pos,pos)
    },cls)
    const serial='#'+(nodes.indexOf(a)+1)
    const matchInfo=isMatched?`已通过「${tokens.join(' / ')}」自动匹配`:'已连接素材'
    tag.title=`${matchInfo} · ${serial} ${a.filename||nodeTitle(a)}${missing?'（尚未加载文件）':''} · 点击插入标准标签`
    tag.onpointerdown=e=>e.preventDefault()
  }
}
function autoMatchTextAssets(n,opts={}){
  if(!n||!plainText(n))return false
  const matched=matchAssetsInText(n.text,n)
  const blocked=blockedAutoAssets.get(n)
  let autoSet=autoLinkedAssets.get(n)
  if(!autoSet){autoSet=new Set();autoLinkedAssets.set(n,autoSet)}
  const cur=inputs(n)
  let next=[...cur]
  let changed=false
  const matchedIds=new Set([...matched.keys()].map(a=>a.id))
  for(const a of matched.keys()){
    if(blocked?.has(a.id))continue
    if(next.some(k=>relaySource(find(k))===a))continue
    try{
      checkConnection(a,n,signalOf(a))
      next.push(a.id)
      autoSet.add(a.id)
      changed=true
    }catch{}
  }
  // Clean up previously auto-linked assets that are no longer referenced in text
  for(const aid of [...autoSet]){
    if(matchedIds.has(aid))continue
    if(!next.includes(aid)){autoSet.delete(aid);continue}
    next=next.filter(k=>k!==aid)
    autoSet.delete(aid)
    changed=true
  }
  if(changed){
    setInputs(n,next)
    if(!opts.silentDirty){
      const was=dirty;dirty=true
      if(!was&&typeof syncTabs==='function')syncTabs()
    }
    if(opts.live){
      scheduleLines()
      syncRefsButton(n)
      renderOutputs()
    }
  }
  if(opts.live)renderTextAssetTags(n)
  return changed
}
function syncAllAutoMatchedAssets(opts={}){
  numberAssets()
  let any=false
  for(const n of nodes)if(plainText(n)){
    if(autoMatchTextAssets(n,opts))any=true
  }
  return any
}
function scoreAssetSuggestion(a,rawQuery){
  const q=normalizeAssetText(rawQuery||'').trim().toLowerCase()
  const word=assetWords[a.kind]||''
  const tag=assetTag(a).toLowerCase()
  const no=a.assetNo||0
  const padNo=no>0?String(no).padStart(2,'0'):''
  const title=normalizeAssetText(a.title||'').toLowerCase()
  const file=normalizeAssetText(a.filename||'').toLowerCase()
  const kindEn=a.kind==='loadVideo'?'video':a.kind==='loadAudio'?'audio':'image img'
  if(!q)return 100-no
  const clean=q.replace(/^[@#]+/,'').trim()
  const qNum=parseAssetNum(clean)
  if(tag===q||tag==='@'+clean)return 1000
  if(q.startsWith('@')&&tag.startsWith(q))return 920
  if(clean&&(word+no===clean||word+padNo===clean||'图'+no===clean||'图'+padNo===clean))return 900
  if(qNum>=1){
    if(assetMetaMatchesHash(a,qNum))return 880
    if(no===qNum)return 860
    if(Number(a.assetId)===qNum)return 760
  }
  const mMedia=clean.match(/^(参考图|素材图|首帧图|底图|原图|图片|图|尾帧|视频|音频|配音|image|img|pic|photo|video|vid|audio|bgm)\s*[#\-_]?\s*([0-9一二三四五六七八九十两]*)$/)
  if(mMedia){
    const {word:mw,preferTail}=assetWordFromToken(mMedia[1])
    if(mw&&mw!==word)return 0
    if(preferTail&&a.kind!=='tailFrame')return 0
    if(!mMedia[2])return preferTail?740:720
    const mn=parseAssetNum(mMedia[2])
    if(mn>=1){
      if(no===mn)return 910
      if(assetMetaMatchesNum(a,mn))return 850
      return String(no).startsWith(String(mn))?650:0
    }
  }
  const hay=`${tag} ${word}${padNo} #${no} #${padNo} ${title} ${file} ${kindEn}`
  if(hay.includes(clean||q))return 600
  return 0
}
function numberAssets(){
  for(const word of new Set(Object.values(assetWords))){
    const list=nodes.filter(n=>assetWords[n.kind]===word),used=new Set()
    for(const n of list){
      if(!Number.isSafeInteger(n.assetNo)||n.assetNo<1||n.assetNo>999999||used.has(n.assetNo))delete n.assetNo
      else used.add(n.assetNo)
    }
    // A deleted reference must not silently point at the next upload.
    for(const n of nodes)if(n.kind==='text'){
      for(const m of normalizeAssetText(n.text).matchAll(new RegExp('@'+word+'0*([1-9][0-9]*)','g')))used.add(Number(m[1]))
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
    if(!isTextSource(a))throw Error('文本节点左侧可连接加载素材、文字模型或分镜分配节点')
    if(inputs(n).some(k=>isTextSource(find(k))&&k!==a.id))throw Error('请先断开已有文字模型或分镜分配节点')
  }else if(!plainText(a)&&a.kind!=='plan')throw Error('请将文本节点或分镜设计节点接入文字模型')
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
  clearBlockedAutoAssets(n)
  autoMatchTextAssets(n,{live:true})
}
function cnDigitToNum(raw){
  const s=String(raw||'').trim()
  if(/^\d+$/.test(s))return Number(s)
  const map={'零':0,'一':1,'二':2,'两':2,'三':3,'四':4,'五':5,'六':6,'七':7,'八':8,'九':9}
  if(s==='十')return 10
  if(s.startsWith('十')&&s.length===2&&map[s[1]]!=null)return 10+map[s[1]]
  if(s.endsWith('十')&&s.length===2&&map[s[0]]!=null)return map[s[0]]*10
  if(s.length===3&&s[1]==='十'&&map[s[0]]!=null&&map[s[2]]!=null)return map[s[0]]*10+map[s[2]]
  return map[s]??NaN
}
function normalizeSplitKey(raw){
  let s=String(raw||'').replace(/[Ａ-Ｚａ-ｚ０-９]/g,ch=>String.fromCharCode(ch.charCodeAt(0)-0xFEE0))
  s=s.replace(/^[=#*【】\[\]（）()\s\-·:：]+|[=#*【】\[\]（）()\s\-·:：]+$/g,'')
  s=s.replace(/[（(][^）)]*[）)]/g,'').trim()
  const compact=s.replace(/\s+/g,'').toLowerCase()
  const charM=compact.match(/(?:人物|角色|主角)([a-z])/)
  if(charM)return 'char_'+charM[1]
  if(/(?:主场景|场景设定|场景图|核心场景|^场景$)/.test(compact))return 'scene'
  const shotM=compact.match(/(?:分镜|镜头|段落|场次|shot|clip|part)#?([0-9一二三四五六七八九十]+)/)||compact.match(/第([0-9一二三四五六七八九十]+)[段镜幕场]/)
  if(shotM){
    const num=cnDigitToNum(shotM[1])
    if(Number.isFinite(num)&&num>=1)return 'shot_'+num
  }
  return compact.replace(/[^a-z0-9\u4e00-\u9fa5_]+/g,'')
}
function parseStoryboardSections(rawText){
  const lines=String(rawText||'').replace(/\r\n?/g,'\n').split('\n')
  const sections=[]
  let cur=null
  const pushHeader=(label,inline='')=>{
    const cleanLabel=label.replace(/^[*#=\s]+|[*#=\s:：]+$/g,'').trim()
    if(!cleanLabel)return
    const key=normalizeSplitKey(cleanLabel)
    if(!key)return
    cur={key,label:cleanLabel,lines:[]}
    if(inline.trim())cur.lines.push(inline.trim())
    sections.push(cur)
  }
  for(const line of lines){
    const t=line.trim()
    let m
    if((m=t.match(/^={2,}\s*(.+?)\s*={2,}$/))){pushHeader(m[1]);continue}
    if((m=t.match(/^#{1,6}\s*(.+?)\s*#*$/))&&normalizeSplitKey(m[1])){
      const k=normalizeSplitKey(m[1])
      if(k.startsWith('char_')||k==='scene'||k.startsWith('shot_')){pushHeader(m[1]);continue}
    }
    if((m=t.match(/^【([^】]{1,42})】\s*[:：]?\s*(.*)$/))){
      const k=normalizeSplitKey(m[1])
      if(k.startsWith('char_')||k==='scene'||k.startsWith('shot_')){pushHeader(m[1],m[2]);continue}
    }
    if((m=t.match(/^\*{2}([^*]{1,42})\*{2}\s*[:：]?\s*(.*)$/))){
      const k=normalizeSplitKey(m[1])
      if(k.startsWith('char_')||k==='scene'||k.startsWith('shot_')){pushHeader(m[1],m[2]);continue}
    }
    if((m=t.match(/^(?:[-*•]\s*)?((?:人物|角色)\s*[A-Za-zＡ-Ｚ](?:\s*[（(][^）)]*[）)])?|主场景(?:设定)?|场景设定|(?:分镜|镜头)\s*[0-9一二三四五六七八九十]+(?:\s*[（(][^）)]*[）)])?|第\s*[0-9一二三四五六七八九十]+\s*[段镜](?:\s*[（(][^）)]*[）)])?)\s*[:：]\s*(.*)$/))){
      pushHeader(m[1],m[2]);continue
    }
    if(cur)cur.lines.push(line)
  }
  const dedup=new Map()
  for(const sec of sections){
    const content=sec.lines.join('\n').trim()
    if(!content)continue
    if(!dedup.has(sec.key))dedup.set(sec.key,{key:sec.key,label:sec.label,content})
    else dedup.get(sec.key).content+='\n'+content
  }
  return [...dedup.values()]
}
function splitSourceInfo(splitter){
  const src=relaySource(find(inputs(splitter)[0]))
  if(!src)return {src:null,text:'',version:'',jobId:0}
  if(isWriter(src)){
    const j=latestText(src)
    return {src,text:j?.output||'',version:j?'job:'+j.id:'',jobId:j?Number(j.id):0}
  }
  const text=src.text||''
  let h=0
  for(let i=0;i<text.length;i++)h=((h<<5)-h+text.charCodeAt(i))|0
  return {src,text,version:text?'txt:'+text.length+':'+h:'',jobId:0}
}
function splitTargetsOf(splitter){
  return nodes.filter(t=>plainText(t)&&inputs(t).some(k=>relaySource(find(k))===splitter))
}
function matchSplitSection(target,sections){
  const want=normalizeSplitKey(target.splitKey||nodeTitle(target))
  if(!want)return null
  return sections.find(s=>s.key===want)||sections.find(s=>s.key.includes(want)||want.includes(s.key))||null
}
// --- Storyboard Plan Node (Shot Switches & Durations -> Director Text Model + Video Sync) ---
function ensurePlanShots(n){
  if(!Array.isArray(n.shots)||!n.shots.length){
    n.shots=[1,2,3,4,5].map(i=>({index:i,enabled:true,duration:10}))
  }
  n.shots=n.shots.slice(0,12).map((s,i)=>({
    index:Number.isInteger(Number(s?.index))&&Number(s.index)>=1?Number(s.index):(i+1),
    enabled:s?.enabled!==false,
    duration:Math.max(1,Math.min(30,Math.round(Number(s?.duration)||10))),
  }))
  return n.shots
}
function formatPlanPrompt(n){
  const shots=ensurePlanShots(n)
  const active=shots.filter(s=>s.enabled)
  const totalSec=active.reduce((sum,s)=>sum+s.duration,0)
  if(!active.length){
    n.text='【分镜排期】当前未启用任何分镜，请先在「分镜设计」节点中开启至少一个分镜。'
    return n.text
  }
  let cursor=0
  const lines=[
    '【分镜排期与时长（由分镜设计节点自动生成，严格遵循）】',
    `- 启用分段数：${active.length} 段，总时长：${totalSec} 秒`,
  ]
  for(const s of active){
    const start=cursor,end=cursor+s.duration
    cursor=end
    lines.push(`- ===分镜${s.index}（${start}-${end}s）===：严格设计 ${s.duration} 秒画面与运镜，尾帧自然衔接下一启用分镜`)
  }
  const disabled=shots.filter(s=>!s.enabled).map(s=>`分镜${s.index}`)
  if(disabled.length)lines.push(`- 已关闭（请勿生成）：${disabled.join('、')}`)
  n.text=lines.join('\n')
  return n.text
}
function findUpstreamPlan(splitter){
  const visited=new Set(),queue=[splitter]
  while(queue.length){
    const cur=queue.shift()
    if(!cur||visited.has(cur.id))continue
    visited.add(cur.id)
    if(cur.kind==='plan')return cur
    for(const k of inputs(cur)){
      const up=relaySource(find(k))
      if(up)queue.push(up)
    }
  }
  const allPlans=nodes.filter(v=>v.kind==='plan')
  return allPlans.length===1?allPlans[0]:null
}
function applyVideoDuration(videoNode,sec){
  const clamped=Math.max(1,Math.min(30,Math.round(Number(sec)||10)))
  const changed=Number(videoNode.duration)!==clamped
  videoNode.duration=clamped
  const card=cardOf(videoNode)
  if(card){
    const durIn=card.querySelector('.durInput')
    if(durIn&&Number(durIn.value)!==clamped)durIn.value=String(clamped)
    const goBtn=card.querySelector('.row .go')
    if(goBtn){
      const label='运行 · '+clamped+' 分'
      if(videoNode.bypassed)goBtn.dataset.origLabel=label
      else goBtn.textContent=label
    }
  }
  return changed
}
function syncPlanToSplitAndVideos(splitter,planNode,syncSwitches=true){
  if(!splitter||!planNode)return {videosSynced:0,switchesSynced:0}
  const shots=ensurePlanShots(planNode)
  const shotMap=new Map(shots.map(s=>['shot_'+s.index,s]))
  const targets=splitTargetsOf(splitter)
  let videosSynced=0,switchesSynced=0,changed=false
  for(const t of targets){
    const key=normalizeSplitKey(t.splitKey||nodeTitle(t))
    const shot=shotMap.get(key)
    if(!shot)continue
    const videos=nodes.filter(v=>v.kind==='video'&&inputs(v).some(k=>relaySource(find(k))===t))
    const tails=nodes.filter(tf=>tf.kind==='tailFrame'&&inputs(tf).some(k=>videos.includes(relaySource(find(k)))))
    for(const v of videos){
      if(applyVideoDuration(v,shot.duration))changed=true
      videosSynced++
    }
    if(syncSwitches){
      const shouldBypass=!shot.enabled
      for(const item of [t,...videos,...tails]){
        if(!!item.bypassed!==shouldBypass){
          if(shouldBypass)item.bypassed=true
          else delete item.bypassed
          changed=true
          switchesSynced++
        }
      }
    }
  }
  if(changed){
    dirty=true
    if(typeof applyBypassVisuals==='function')applyBypassVisuals()
    if(typeof renderGroups==='function')renderGroups()
    lines()
    if(typeof syncTabs==='function')syncTabs()
  }
  return {videosSynced,switchesSynced}
}
function syncPlanDownstream(planNode,syncSwitches=true){
  formatPlanPrompt(planNode)
  const splitters=nodes.filter(v=>v.kind==='split'&&findUpstreamPlan(v)===planNode)
  let videos=0,switches=0
  for(const sp of splitters){
    const r=syncPlanToSplitAndVideos(sp,planNode,syncSwitches)
    videos+=r.videosSynced;switches+=r.switchesSynced
  }
  return {splitters:splitters.length,videos,switches}
}
function renderPlanRows(card,n){
  const shots=ensurePlanShots(n)
  formatPlanPrompt(n)
  const active=shots.filter(s=>s.enabled)
  const totalSec=active.reduce((sum,s)=>sum+s.duration,0)
  const summary=card.querySelector('.planSummary')
  if(summary)summary.textContent=`已启用 ${active.length} / ${shots.length} 段 · 共 ${totalSec} 秒`
  const list=card.querySelector('.planRows')
  if(!list)return
  list.replaceChildren()
  for(const s of shots){
    const row=el('div',{class:'planRow'+(s.enabled?'':' is-off')})
    row.append(el('span',{class:'planName'},`分镜 ${s.index}`))
    const toggle=el('button',{
      type:'button',
      class:'planToggle'+(s.enabled?' is-on':' is-off'),
      'aria-pressed':String(s.enabled),
      title:s.enabled?'点击关闭此分镜（跳过生成）':'点击启用此分镜',
    },s.enabled?'开':'关')
    toggle.onclick=()=>{
      s.enabled=!s.enabled
      dirty=true
      renderPlanRows(card,n)
      syncPlanDownstream(n,true)
      renderOutputs()
      if(typeof syncTabs==='function')syncTabs()
    }
    const durWrap=el('label',{class:'planDur',title:'本段视频时长（1–30 秒）'})
    const durIn=el('input',{type:'number',min:'1',max:'30',step:'1',inputmode:'numeric',value:String(s.duration),'aria-label':`分镜 ${s.index} 时长`})
    const commitDur=(clampEmpty=false)=>{
      const raw=durIn.value.trim()
      if(raw===''&&!clampEmpty)return
      const parsed=Math.round(Number(raw))
      s.duration=Number.isFinite(parsed)&&parsed>=1?Math.min(30,parsed):(clampEmpty?10:s.duration)
      if(clampEmpty)durIn.value=String(s.duration)
      dirty=true
      formatPlanPrompt(n)
      const curActive=n.shots.filter(x=>x.enabled)
      const curSec=curActive.reduce((sum,x)=>sum+x.duration,0)
      if(summary)summary.textContent=`已启用 ${curActive.length} / ${n.shots.length} 段 · 共 ${curSec} 秒`
      syncPlanDownstream(n,false)
      renderOutputs()
      if(typeof syncTabs==='function')syncTabs()
    }
    durIn.oninput=()=>commitDur(false)
    durIn.onchange=durIn.onblur=()=>commitDur(true)
    durWrap.append(durIn,el('span',{},'秒'))
    row.append(toggle,durWrap)
    if(shots.length>1){
      const rm=el('button',{type:'button',class:'planRm',title:`删除分镜 ${s.index}`,'aria-label':`删除分镜 ${s.index}`},'×')
      rm.onclick=()=>{
        n.shots=n.shots.filter(x=>x!==s)
        dirty=true
        renderPlanRows(card,n)
        syncPlanDownstream(n,true)
        if(typeof syncTabs==='function')syncTabs()
      }
      row.append(rm)
    }
    list.append(row)
  }
}
function planCard(card,n){
  card.append(el('small',{class:'planSummary'},''))
  card.append(el('div',{class:'planRows'}))
  const ops=el('div',{class:'row planOps'})
  btn(ops,'＋ 添加分镜',()=>{
    const shots=ensurePlanShots(n)
    if(shots.length>=12)return toast('单个分镜设计节点最多 12 段')
    const nextIdx=Math.max(0,...shots.map(s=>s.index))+1
    shots.push({index:nextIdx,enabled:true,duration:10})
    dirty=true
    renderPlanRows(card,n)
    syncPlanDownstream(n,true)
    if(typeof syncTabs==='function')syncTabs()
  },'sm')
  btn(ops,'同步时长',()=>{
    const r=syncPlanDownstream(n,true)
    toast(r.videos?`已同步 ${r.videos} 个视频节点时长与开关`:'已更新排期提示词（连入导演模型与分镜分配后自动同步视频时长）')
  },'go sm')
  card.append(ops)
  renderPlanRows(card,n)
}

function applySplitDispatch(splitter,force=false){
  const info=splitSourceInfo(splitter)
  const sections=parseStoryboardSections(info.text)
  const targets=splitTargetsOf(splitter)
  const matchedKeys=new Set()
  let updated=0
  for(const t of targets){
    const sec=matchSplitSection(t,sections)
    if(!sec)continue
    matchedKeys.add(sec.key)
    const long=new TextEncoder().encode(sec.content).length>16000
    if(!long&&(force||(!t.text&&t.followSplit!==info.version)||(t.followSplit&&t.followSplit!==info.version)||(!t.followSplit&&info.jobId&&t.followJob!==info.jobId))){
      if(t.text!==sec.content){
        t.text=sec.content
        const ta=cardOf(t)?.querySelector('textarea')
        if(ta)ta.value=sec.content
        dirty=true
        updated++
        clearBlockedAutoAssets(t)
      }
      autoMatchTextAssets(t,{live:true})
      t.followSplit=info.version
      t.followJob=info.jobId
    }
    const followBtn=cardOf(t)?.querySelector('.followText')
    if(followBtn){
      const synced=t.text===sec.content&&t.followSplit===info.version
      followBtn.disabled=synced||long
      followBtn.textContent=long?'分段内容过长':synced?'已自动分配 · '+sec.label:'同步分块 · '+sec.label
    }
  }
  const upPlan=findUpstreamPlan(splitter)
  const synced=upPlan?syncPlanToSplitAndVideos(splitter,upPlan,force):{videosSynced:0,switchesSynced:0}
  const card=cardOf(splitter)
  if(card){
    const hint=card.querySelector('.splitHint')
    const chips=card.querySelector('.splitChips')
    const applyBtn=card.querySelector('.splitApply')
    const createBtn=card.querySelector('.splitCreate')
    if(hint){
      const durTip=upPlan&&synced.videosSynced?` · 已同步 ${synced.videosSynced} 个视频时长`:''
      hint.textContent=!info.src?'请将「加载文本模型」或「分镜总稿」连到左侧'
        :!info.text?'等待上游文本模型生成分镜…'
        :!sections.length?'未识别到 ===人物A=== / ===分镜1=== 等分块标记'
        :`已识别 ${sections.length} 个分块 · 已连接 ${matchedKeys.size} 个下游节点${durTip}`
    }
    if(chips){
      chips.replaceChildren(...sections.map(s=>el('span',{class:'splitChip'+(matchedKeys.has(s.key)?' linked':'')},s.label+(matchedKeys.has(s.key)?' ✓':''))))
    }
    if(applyBtn)applyBtn.disabled=(!sections.length&&!upPlan)||!targets.length
    if(createBtn){
      const missing=sections.filter(s=>!matchedKeys.has(s.key)).length
      createBtn.hidden=!sections.length||!missing
      createBtn.textContent=`＋ 自动补建 ${missing} 个下游节点`
    }
  }
  if(updated&&typeof syncTabs==='function')syncTabs()
  return {sections,matched:matchedKeys.size,updated,videosSynced:synced.videosSynced}
}
function createMissingSplitNodes(splitter){
  const info=splitSourceInfo(splitter)
  const sections=parseStoryboardSections(info.text)
  if(!sections.length)return toast('暂无可拆分的分块内容')
  const targets=splitTargetsOf(splitter)
  const matched=new Set(targets.map(t=>matchSplitSection(t,sections)?.key).filter(Boolean))
  const missing=sections.filter(s=>!matched.has(s.key))
  if(!missing.length)return toast('所有识别到的分块都已连接下游节点')
  if(nodes.length+missing.length>40)throw Error(`新增 ${missing.length} 个节点会超过 40 个节点上限`)
  const baseX=splitter.x+(cardOf(splitter)?.offsetWidth||278)+90
  let y=splitter.y
  for(const sec of missing){
    while(nodes.some(a=>Math.abs(a.x-baseX)<260&&Math.abs(a.y-y)<200))y+=240
    const nid=add('text',Math.min(9600,Math.round(baseX)),Math.min(9600,Math.round(y)),sec.content)
    const node=find(nid)
    node.title=sec.label
    node.splitKey=sec.key
    node.followSplit=info.version
    node.followJob=info.jobId
    setInputs(node,[splitter.id])
    y+=240
  }
  dirty=true;draw();fitView();syncTabs()
  toast(`已自动创建并分配 ${missing.length} 个节点`)
}
function splitCard(card,n){
  card.append(el('small',{class:'splitHint'},'文本模型 / 总稿 → 自动拆分到下游节点'))
  card.append(el('div',{class:'splitChips'}))
  const ops=el('div',{class:'row splitOps'})
  btn(ops,'立即分配并同步时长',()=>{
    const r=applySplitDispatch(n,true)
    renderOutputs()
    const durMsg=r.videosSynced?`，并同步 ${r.videosSynced} 个视频节点时长`:''
    toast(r.matched?`已分配 ${r.matched} 个分块${durMsg}`:r.videosSynced?`已同步 ${r.videosSynced} 个视频节点时长`:'没有匹配到下游节点，请先连线或点自动补建')
  },'go sm splitApply')
  const addBtn=btn(ops,'＋ 自动补建下游节点',()=>createMissingSplitNodes(n),'sm splitCreate')
  addBtn.hidden=true
  card.append(ops)
}
function syncTextResults(){
  for(const sp of nodes.filter(v=>v.kind==='split'))applySplitDispatch(sp,false)
  for(const n of nodes.filter(plainText)){
    const src=inputs(n).map(find).map(relaySource).find(a=>a&&isTextSource(a))
    if(!src)continue
    if(src.kind==='split'){
      const button=cardOf(n)?.querySelector('.followText')
      const info=splitSourceInfo(src)
      const sec=matchSplitSection(n,parseStoryboardSections(info.text))
      if(button&&!sec){
        button.disabled=true
        button.textContent=info.text?'未匹配到对应分块（检查标题）':'等待分镜分配节点输出'
      }
      continue
    }
    const writer=src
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
  ta.placeholder='输入文本，支持 @图片1、图片1、#01 等自动匹配素材节点'
  const src=inputs(n).map(find).map(relaySource).find(a=>a&&isTextSource(a))
  if(src){
    const follow=btn(card,src.kind==='split'?'等待分镜分配':'等待文字模型生成',async()=>{
      if(src.kind==='split'){
        const info=splitSourceInfo(src)
        const sec=matchSplitSection(n,parseStoryboardSections(info.text))
        if(sec&&(!n.text||n.text===sec.content||await uiConfirm('用最新分块替换当前编辑内容？',{title:'替换内容',okText:'确认替换'}))){
          n.text=sec.content;n.followSplit=info.version;n.followJob=info.jobId;dirty=true
          cardOf(n).querySelector('textarea').value=n.text
          clearBlockedAutoAssets(n);autoMatchTextAssets(n,{live:true})
          syncTextResults();renderOutputs();syncTabs()
        }
        return
      }
      const j=latestText(src)
      if(j&&(!n.text||await uiConfirm('用最新提示词替换当前编辑内容？',{title:'替换内容',okText:'确认替换'}))){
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
    n.text=value;dirty=true;n.followJob=0;n.followSplit=''
    ta.value=value;list.hidden=true
    clearBlockedAutoAssets(n)
    if(!inputs(n).some(k=>relaySource(find(k))===a)){
      checkConnection(a,n,signalOf(a))
      setInputs(n,[...inputs(n),a.id])
      scheduleLines();syncRefsButton(n,card)
    }
    autoMatchTextAssets(n,{live:true})
    renderOutputs();syncTextResults();syncTabs()
    ta.focus();ta.setSelectionRange(pos,pos)
  }
  renderTextAssetTags(n,card)
  function suggest(){
    const before=normalizeAssetText(ta.value.slice(0,ta.selectionStart))
    const mAt=before.match(/(?<![a-zA-Z0-9._+-])@([^\s@，。；：、！？,.!?;:()（）\[\]【】]{0,24})$/)
    const mHash=!mAt&&before.match(/(?<![#a-zA-Z0-9])#([0-9]{0,6})$/)
    const mMedia=!mAt&&!mHash&&before.match(/(?:参考图|素材图|首帧图|底图|原图|图片|尾帧|视频|音频|配音|(?<![构地蓝意试企宏版贪妄])图)\s*#?([0-9一二三四五六七八九十两]{1,4})$/)
    const m=mAt||mHash||mMedia
    list.replaceChildren();list.hidden=!m
    if(!m)return
    const rawTrigger=m[0]
    start=ta.selectionStart-rawTrigger.length;active=0
    const choicesForText=nodes.filter(a=>fileKinds[a.kind])
    const scored=choicesForText
      .map(a=>({a,score:scoreAssetSuggestion(a,rawTrigger)}))
      .filter(x=>x.score>0)
      .sort((x,y)=>y.score-x.score||(nodes.indexOf(x.a)-nodes.indexOf(y.a)))
    if(!scored.length){
      if(mAt)list.textContent=choicesForText.length?'没有匹配的素材节点':'请先添加对应的加载节点'
      else list.hidden=true
      return
    }
    for(const {a} of scored){
      const detail=a.filename||(a.title&&a.title!==labels[a.kind]?a.title:'未加载文件')
      const option=btn(list,`${assetTag(a)} · ${detail}`,()=>insert(a,start))
      option.onpointerdown=e=>e.preventDefault()
    }
    if(list.firstChild)list.firstChild.classList.add('active')
  }
  list.hidden=true
  const onTextChange=e=>{
    if(e?.isComposing)return
    n.text=ta.value
    clearBlockedAutoAssets(n)
    autoMatchTextAssets(n,{live:true})
    suggest()
    syncTextResults()
  }
  ta.addEventListener('input',onTextChange)
  ta.addEventListener('compositionend',()=>onTextChange({isComposing:false}))
  ta.onblur=()=>{list.hidden=true;autoMatchTextAssets(n,{live:true})}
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

// --- Auto-Match Asset Library Files to Load Nodes (loadImage / loadVideo / loadAudio) ---
const loadNodeKindToMedia={loadImage:'image',loadVideo:'video',loadAudio:'audio'}
function extractNameNumbers(raw){
  const norm=normalizeAssetText(raw||'').trim()
  if(!norm)return []
  const nums=new Set()
  const bare=norm.match(/^[@#]?\s*0*([1-9][0-9]*)$/)
  if(bare){const v=parseAssetNum(bare[1]);if(v>=1)nums.add(v)}
  const lead=norm.match(/^#?\s*0*([1-9][0-9]*)(?:$|[\s_\-.\u4e00-\u9fa5a-zA-Z])/)
  if(lead){const v=parseAssetNum(lead[1]);if(v>=1)nums.add(v)}
  for(const r of extractAssetRefs(norm))if(r.num>=1)nums.add(r.num)
  const tail=norm.match(/(?:^|[^0-9])0*([1-9][0-9]*)$/)
  if(tail){const v=parseAssetNum(tail[1]);if(v>=1)nums.add(v)}
  return [...nums]
}
function stripAssetPrefix(raw){
  return normalizeAssetText(raw||'').trim().toLowerCase()
    .replace(/^(?:[@#]?\s*(?:图片|图|尾帧|视频|音频|配音|素材|资产|节点|加载图片|加载视频|加载音频|img|image|video|audio)?\s*#?\s*0*[1-9][0-9]*[\s_\-·:：]*)/i,'')
    .replace(/\s+/g,'')
}
function assetDisplayName(item){
  const custom=String(item?.asset_name||'').trim()
  if(custom)return custom
  const ext=item?.local_media&&item.local_media.includes('.')?('.'+item.local_media.split('.').pop()):(item?.kind==='video'?'.mp4':item?.kind==='audio'?'.mp3':'.png')
  return item?.local_media||('muse_'+item?.id+ext)
}
function scoreAssetForLoadNode(item,node){
  const mediaKind=loadNodeKindToMedia[node.kind]
  if(!mediaKind||item.kind!==mediaKind)return {score:0,reason:''}
  const word=assetWords[node.kind]||''
  const nodeNo=Number.isSafeInteger(node.assetNo)?node.assetNo:0
  if(nodeNo<1)return {score:0,reason:''}

  const itemName=normalizeAssetText(item.asset_name||'').trim()
  if(!itemName)return {score:0,reason:''}
  const itemRefs=extractAssetRefs(itemName)
  const itemNums=extractNameNumbers(itemName)
  if(!itemNums.includes(nodeNo))return {score:0,reason:''}

  const itemMeta={title:itemName,filename:''}
  const bareMatch=itemName.match(/^[@#]?\s*0*([1-9][0-9]*)$/)
  if(bareMatch&&parseAssetNum(bareMatch[1])===nodeNo){
    return {score:1100,reason:itemName}
  }
  if(itemRefs.some(r=>r.word===word&&r.num===nodeNo)){
    return {score:1050,reason:`${word}${nodeNo}`}
  }
  if(assetMetaMatchesHash(itemMeta,nodeNo)){
    return {score:1000,reason:`#${String(nodeNo).padStart(2,'0')}`}
  }
  return {score:950,reason:String(nodeNo)}
}
function buildLibraryByKind(kind){
  const list=(typeof assetItems!=='undefined'&&Array.isArray(assetItems))
    ?assetItems.filter(a=>a&&a.kind===kind&&Number(a.id)>0).slice().sort((a,b)=>Number(a.id)-Number(b.id))
    :[]
  let uploadOrd=0,kindOrd=0
  return list.map(item=>{
    kindOrd++
    const isUp=item.source==='upload'
    if(isUp)uploadOrd++
    return {item,kindOrd,uploadOrd:isUp?uploadOrd:0}
  })
}
function autoMatchSingleLoadNode(n,notify=true){
  const mediaKind=loadNodeKindToMedia[n?.kind]
  if(!mediaKind)return null
  numberAssets()
  const lib=buildLibraryByKind(mediaKind)
  if(!lib.length){
    if(notify)toast(`资产库暂无${assetWords[n.kind]}素材，请先在左侧「资产」上传`)
    return null
  }
  const usedByOthers=new Set(nodes.filter(v=>v!==n&&v.kind===n.kind&&Number(v.assetId)>0).map(v=>Number(v.assetId)))
  const scored=lib.map(({item,kindOrd,uploadOrd})=>{
    const r=scoreAssetForLoadNode(item,n,kindOrd,uploadOrd)
    return {item,score:r.score,reason:r.reason,used:usedByOthers.has(Number(item.id))}
  }).filter(x=>x.score>0)
  scored.sort((a,b)=>(b.score-a.score)||((a.used?1:0)-(b.used?1:0))||(Number(a.item.id)-Number(b.item.id)))
  const pick=scored.find(x=>!x.used)||scored[0]
  if(!pick){
    if(notify)toast(`未找到与 ${assetTag(n)} 匹配的${assetWords[n.kind]}资产（可在左侧「资产」改名为 ${assetWords[n.kind]}${n.assetNo} 或 #${String(n.assetNo).padStart(2,'0')}）`)
    return null
  }
  n.assetId=Number(pick.item.id)
  n.filename=assetDisplayName(pick.item)
  dirty=true;draw();syncTabs()
  if(notify)toast(`已为 ${assetTag(n)} 自动匹配：${n.filename} (#${n.assetId})`)
  return pick.item
}
function autoMatchAssetsToLoadNodes(opts={}){
  numberAssets()
  const loadNodes=nodes.filter(n=>Boolean(loadNodeKindToMedia[n.kind])&&(!opts.onlyEmpty||!n.assetId))
  if(!loadNodes.length){
    if(opts.notify!==false)toast(opts.onlyEmpty?'当前没有待匹配的空加载节点':'画布上暂无加载图片/视频/音频节点')
    return {matched:0,total:0}
  }
  let matchedCount=0
  for(const [nodeKind,mediaKind] of Object.entries(loadNodeKindToMedia)){
    const targets=loadNodes.filter(n=>n.kind===nodeKind)
    if(!targets.length)continue
    const lib=buildLibraryByKind(mediaKind)
    if(!lib.length)continue
    const pairs=[]
    for(const n of targets){
      for(const {item,kindOrd,uploadOrd} of lib){
        const r=scoreAssetForLoadNode(item,n,kindOrd,uploadOrd)
        if(r.score>0)pairs.push({n,item,score:r.score,reason:r.reason})
      }
    }
    pairs.sort((a,b)=>b.score-a.score||(a.n.assetNo-b.n.assetNo)||(Number(a.item.id)-Number(b.item.id)))
    const assignedNodes=new Set()
    const assignedAssets=new Set()
    for(const p of pairs){
      if(assignedNodes.has(p.n)||assignedAssets.has(Number(p.item.id)))continue
      p.n.assetId=Number(p.item.id)
      p.n.filename=assetDisplayName(p.item)
      assignedNodes.add(p.n)
      assignedAssets.add(Number(p.item.id))
      matchedCount++
    }
  }
  if(matchedCount>0){
    dirty=true;draw();syncTabs()
  }
  if(opts.notify!==false){
    toast(matchedCount>0
      ?`已自动匹配 ${matchedCount}/${loadNodes.length} 个加载节点`
      :'未找到可匹配的资产，请检查左侧「资产」名称（如 图片1、#01）')
  }
  return {matched:matchedCount,total:loadNodes.length}
}
