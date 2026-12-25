'use strict'
const $=s=>document.querySelector(s),poolBody=$('#poolBody')
const money=cents=>'¥'+(Number(cents)/100).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2})
const num=n=>Number(n).toLocaleString('zh-CN')
let poolTab='list',editingAcc=null,section='home',page=1,epoch=0,toastTimer,creditUser,creditToken
const statusText={active:'活跃',cooldown:'冷却',invalid:'失效',disabled:'停用'}
const titles={home:'运营概览',users:'用户与充值',orders:'微信订单',pricing:'充值套餐',history:'积分调整记录',pool:'Muse 账号池',jobs:'生成任务',mail:'发件邮箱'}
const icons={
  mail:'M2 4h20v16H2z M2 5l10 8L22 5',
  home:'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
  users:'M14 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M3 21v-2a7 5 0 0 1 14 0v2 M20 9v6 M17 12h6',
  orders:'M5 3h14v18l-3-2-4 2-4-2-3 2z M9 8h6 M9 12h4',
  pricing:'M12 2v20 M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6',
  history:'M3 12a9 9 0 1 0 3-6.7L3 8 M3 3v5h5 M12 7v5l4 2',
  pool:'M3 6a9 3 0 1 0 18 0 9 3 0 1 0-18 0 M3 6v12a9 3 0 0 0 18 0V6 M3 12a9 3 0 0 0 18 0',
  jobs:'M3 4h18v16H3z M10 8l6 4-6 4z'
}
const filters={orders:{paid:'已支付',pending:'未到账'},jobs:{review:'待核对',active:'进行中',done:'已完成',failed:'已失败'}}
const states={queued:'排队中',running:'生成中',poll:'渲染中',review:'待核对',done:'已完成',failed:'已失败'}
function el(tag,attrs={},value){
  const item=document.createElement(tag)
  for(const [key,v] of Object.entries(attrs))item.setAttribute(key,v)
  if(value!=null)item.textContent=value
  return item
}
function toast(message){
  clearTimeout(toastTimer);$('#toast').textContent=message
  toastTimer=setTimeout(()=>$('#toast').textContent='',4500)
}
function uiConfirm(message,opts={}){
  const dlg=$('#confirmModal')
  if(!dlg)return Promise.resolve(window.confirm(message))
  $('#confirmTitle').textContent=opts.title||'确认操作'
  $('#confirmMsg').textContent=String(message||'')
  const okBtn=$('#confirmOk'),cancelBtn=$('#confirmCancel')
  okBtn.textContent=opts.okText||'确认'
  cancelBtn.textContent=opts.cancelText||'取消'
  okBtn.className=opts.danger?'danger':'go'
  return new Promise(resolve=>{
    const done=val=>{
      okBtn.onclick=null;cancelBtn.onclick=null;dlg.oncancel=null
      if(dlg.open)dlg.close()
      resolve(val)
    }
    okBtn.onclick=()=>done(true)
    cancelBtn.onclick=()=>done(false)
    dlg.oncancel=e=>{e.preventDefault();done(false)}
    if(!dlg.open)dlg.showModal()
    okBtn.focus({preventScroll:true})
  })
}
function lockScreen(message=''){
  $('#mailConfig').reset();$('#mailTest').reset();epoch++;$('#shell').hidden=true;$('#gate').hidden=false
  $('#credit').close();$('#loginError').textContent=message
  $('#login').reset();poolBody.replaceChildren();$('#data').replaceChildren();$('#dashboard').replaceChildren()
  editingAcc=null;creditUser=null
}
async function api(op,data={}){
  const r=await fetch('../api.php',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'X-Muse':'1','Content-Type':'application/json'},body:JSON.stringify({op,...data})})
  if(!r.headers.get('content-type')?.includes('application/json'))throw Error('后台服务不可用，请检查 PHP 站点配置')
  const value=await r.json()
  if(!r.ok){
    if(['请登录','仅管理员可操作'].includes(value.error))lockScreen('请使用管理员账号重新登录')
    throw Error(value.error||'操作失败')
  }
  return value
}
function safe(fn){
  return async e=>{
    e?.preventDefault()
    const b=e?.currentTarget
    if(b instanceof HTMLButtonElement)b.disabled=true
    try{await fn(e)}
    catch(err){$($('#gate').hidden?'#notice':'#loginError').textContent=err.message}
    finally{if(b instanceof HTMLButtonElement)b.disabled=false}
  }
}
function btn(parent,title,action,cls=''){
  const b=el('button',{type:'button',class:cls},title)
  b.onclick=safe(action);parent.append(b);return b
}
function badge(label,style=''){return el('span',{class:'badge b-'+style},label)}
function table(parent,headers,rows,empty='没有符合条件的记录'){
  const wrap=el('div',{class:'tableWrap'}),t=el('table'),tr=t.createTHead().insertRow()
  for(const h of headers)tr.append(el('th',{},h))
  const body=t.createTBody()
  for(const cells of rows){
    const row=body.insertRow()
    for(const val of cells){
      const td=row.insertCell()
      if(val instanceof Node)td.append(val)
      else {td.textContent=val??'—';if(String(val).length>27)td.className='wrap'}
    }
  }
  wrap.append(t);parent.append(wrap)
  if(!rows.length)parent.append(el('div',{class:'empty'},empty))
}
function overview(d){
  const dest=$('#dashboard'),cards=el('div',{class:'metrics'})
  dest.replaceChildren(cards)
  const kpis=[
    ['注册用户',num(d.users.total),'剩余积分 '+num(d.users.balance),'users',''],
    ['累计微信实收',money(d.paid.amount),'已支付 '+num(d.paid.total)+' 笔','orders',''],
    ['可用 Muse 账号',d.pool.available+' / '+d.pool.total,'不含独立在线模型','pool',''],
    ['进行中任务',num(d.jobs.active),'待人工核对 '+num(d.jobs.review)+' 笔 · Worker '+(d.worker?.alive?'在线':'离线'),'jobs','span-12']
  ]
  for(const [label,value,info,where,span] of kpis){
    const b=btn(cards,'',()=>navigate(where,where==='jobs'&&Number(d.jobs.review)?'review':''),'metric'+(span?' '+span:''))
    b.append(el('span',{},label),el('b',{},value),el('small',{},info+'   ↗'))
  }
  const px=d.proxy||{}
  const pxState=!px.configured?'直连':(px.ok?'在线':'离线')
  const pxColor=!px.configured?'#9aa8b8':(px.ok?'#6ee7b7':'#fb7185')
  const pxInfo=!px.configured
    ?(px.account_proxies?`单号代理 ${px.account_proxies} 个 · 点击测网关`:'未配全局代理 · 点击测网关')
    :`${px.proxy}${px.ms!=null?' · '+px.ms+'ms':''}${px.account_proxies?' · 单号 '+px.account_proxies:''} · 点击测网关`
  const pxCard=btn(cards,'',async()=>{
    toast('正在测试代理到 hatch.metaaivm.com 的连通性…')
    const r=await api('admin_proxy_test')
    toast(`网关连通正常（${r.proxy} · HTTP ${r.code} · ${r.ms}ms）`)
    await refresh()
  },'metric span-12')
  const pxVal=el('b',{},pxState)
  pxVal.style.color=pxColor
  pxCard.append(el('span',{},'出站代理状态'),pxVal,el('small',{},pxInfo))

  // Mihomo proxy node switcher panel
  const mhPanel=el('div',{class:'panel',style:'padding:16px 18px;margin-bottom:16px'})
  const mhHead=el('div',{class:'sectionTop'})
  mhHead.append(el('h2',{},'代理节点切换（Mihomo）'))
  const mhBody=el('div',{style:'display:grid;gap:10px;margin-top:8px'})
  const loadMihomo=async()=>{
    mhBody.replaceChildren(el('small',{},'正在读取 Mihomo 节点列表…'))
    try{
      const m=await api('admin_mihomo_list')
      mhBody.replaceChildren()
      if(!m.groups?.length){
        mhBody.append(el('small',{},'未检测到可切换的代理分组（请检查 mihomo config.yaml 中的 external-controller）'))
        return
      }
      const ctrlRow=el('div',{class:'row'})
      const grpSel=el('select',{'aria-label':'代理分组'})
      for(const g of m.groups) grpSel.add(new Option(`${g.name}（当前：${g.now||'-'}）`,g.name))
      const nodeSel=el('select',{'aria-label':'目标节点',style:'min-width:260px;flex:1'})
      const fillNodes=()=>{
        const g=m.groups.find(x=>x.name===grpSel.value)||m.groups[0]
        nodeSel.replaceChildren()
        for(const n of (g?.nodes||[])){
          const dTxt=n.delay>0?` (${n.delay}ms)`:(n.delay===0?' (超时)':'')
          nodeSel.add(new Option(n.name+dTxt,n.name))
        }
        if(g?.now)nodeSel.value=g.now
      }
      grpSel.onchange=fillNodes
      fillNodes()
      ctrlRow.append(grpSel,nodeSel)
      btn(ctrlRow,'切换节点',async()=>{
        const g=grpSel.value,n=nodeSel.value
        await api('admin_mihomo_select',{group:g,node:n})
        toast(`已切换「${g}」→ ${n}，正在测通 Hatch 网关…`)
        try{
          const r=await api('admin_proxy_test')
          toast(`切换成功！网关连通正常（HTTP ${r.code} · ${r.ms}ms）`)
        }catch(err){
          toast(`已切换至 ${n}，但网关测试失败：${err.message}`)
        }
        await loadMihomo()
      },'go sm')
      btn(ctrlRow,'分组测速',async()=>{
        toast('正在测速，请稍候…')
        await api('admin_mihomo_test',{group:grpSel.value})
        toast('测速完成，已更新延迟')
        await loadMihomo()
      },'sm')
      mhBody.append(ctrlRow,el('small',{},`控制接口：${m.api} · 切换节点即时生效，无需重启 Mihomo`))
    }catch(err){
      mhBody.replaceChildren(el('small',{class:'error'},err.message))
    }
  }
  btn(mhHead,'刷新节点',loadMihomo,'sm')
  mhPanel.append(mhHead,mhBody)
  dest.append(mhPanel)
  loadMihomo()

  // 24-column lower grid: 16 (Recent Paid) + 8 (System Health & Quick Actions)
  const lower=el('div',{class:'overview-grid'})
  const recent=el('div',{class:'panel cf-main'}),head=el('div',{class:'sectionTop'})
  head.append(el('h2',{},'最近到账'))
  btn(head,'为用户充值',()=>navigate('users'),'go sm')
  recent.append(head)
  table(recent,['用户','实收金额','到账积分','到账时间'],d.recent.map(o=>[o.name,money(o.amount),'+'+num(o.points),o.paid]),'暂无微信支付到账记录')

  const health=el('div',{class:'panel cf-side'})
  health.append(el('h2',{},'运行状态与快捷入口'))
  const list=el('div',{class:'health-list'})
  const addHealth=(title,desc,stateLabel,style)=>{
    const item=el('div',{class:'health-item'})
    const left=el('div')
    left.append(el('b',{},title),el('small',{},desc))
    item.append(left,badge(stateLabel,style))
    list.append(item)
  }
  addHealth('后台 Worker',d.worker?.alive?`PID ${d.worker.pid} · 运行中 ${d.worker.running} 项`:'未检测到心跳，请确认 worker.php 运行',d.worker?.alive?'在线':'离线',d.worker?.alive?'active':'invalid')
  addHealth('Muse 号池容量',`活跃 ${d.pool.available} / 总计 ${d.pool.total} 个账号`,Number(d.pool.available)>0?'正常':'需补充',Number(d.pool.available)>0?'active':'cooldown')
  addHealth('出站网络网关',px.detail||'直连模式',pxState,!px.configured?'':(px.ok?'active':'invalid'))
  const quick=el('div',{class:'quick-links'})
  btn(quick,'管理 Muse Cookie 号池 →',()=>navigate('pool'),'sm')
  btn(quick,'查看生成任务队列 →',()=>navigate('jobs',Number(d.jobs.review)?'review':''),'sm')
  btn(quick,'配置微信充值档位 →',()=>navigate('pricing'),'sm')
  health.append(list,quick)

  lower.append(recent,health)
  dest.append(lower)
}
function renderList(d){
  const dest=$('#data');dest.replaceChildren()
  const person=r=>r.name+' · #'+r.uid
  if(section==='users')table(dest,['用户 ID','账号','身份','积分余额','操作'],d.rows.map(u=>{
    const actions=el('div',{class:'row'})
    btn(actions,'充值 / 扣减',()=>openCredit(u),'sm go')
    btn(actions,'调整记录',()=>navigate('history','','#'+u.id),'sm')
    btn(actions,'订单',()=>navigate('orders','','#'+u.id),'sm')
    return [u.id,u.name,Number(u.admin)?badge('管理员','active'):badge('用户'),num(u.balance),actions]
  }))
  if(section==='orders')table(dest,['用户','订单号','金额','积分','状态','微信交易号','到账时间','操作'],d.rows.map(o=>{
    const op=el('div',{class:'row'})
    if(!o.paid)btn(op,'查单补单',async()=>{
      const st=await api('admin_order_sync',{order:o.id})
      toast(st.paid?'订单已补单入账 '+st.points+' 积分':'微信侧状态：'+st.trade_state)
      await refresh()
    },'sm go')
    return [person(o),o.id,money(o.amount),num(o.points),o.paid?badge('已支付','active'):badge('未到账','cooldown'),o.trade,o.paid,op]
  }))
  if(section==='history')table(dest,['操作时间','用户','变动积分','调整前','调整后','操作人','说明'],d.rows.map(l=>[l.created_at,person(l),el('b',{class:l.delta>0?'plus':'minus'},(l.delta>0?'+':'')+num(l.delta)),num(l.old_balance),num(l.new_balance),l.operator_name,l.reason]))
  if(section==='jobs')table(dest,['任务','用户','类型','进度','积分','账号','提交时间','详情'],d.rows.map(j=>{
    const details=el('div',{class:'row',style:'min-width:160px;white-space:normal;overflow-wrap:anywhere'})
    if(j.remote)details.append(el('span',{class:'tag',title:'上游任务 ID'},'上游 '+j.remote))
    if(Number(j.attempts)>1)details.append(el('span',{class:'tag'},'尝试 '+j.attempts+' 次'))
    if(j.prompt)details.append(el('small',{title:j.prompt},j.prompt.length>60?j.prompt.slice(0,60)+'…':j.prompt))
    if(j.error)details.append(el('small',{class:'error'},j.error))
    if(j.state==='queued'){
      btn(details,'取消退分',async()=>{
        if(!await uiConfirm('确定取消 '+person(j)+' 的排队任务 #'+j.id+' 并退还 '+j.cost+' 积分？',{title:'取消排队任务',okText:'确认取消',danger:true}))return
        await api('job_cancel',{id:j.id});toast('已取消并退分');await refresh()
      },'sm danger')
    }
    if(j.state==='running'||j.state==='poll'){
      btn(details,'中断转核对',async()=>{
        if(!await uiConfirm('将 '+person(j)+' 的进行中任务 #'+j.id+' 中断并转为待核对？转入后可释放节点锁定，再决定重试或退分。',{title:'中断任务',okText:'确认中断',danger:true}))return
        await api('job_force_review',{id:j.id});toast('已转为待核对');await refresh()
      },'sm')
    }
    if(j.state==='review'){
      for(const [name,op] of [['重试','job_retry'],['退积分','refund']])btn(details,name,async()=>{
        const ref=j.remote?'（上游 ID: '+j.remote+'）':''
        if(!await uiConfirm('请先核实上游结果'+ref+'。确定对 '+person(j)+' 的任务 #'+j.id+' 执行'+name+'？涉及 '+j.cost+' 积分。',{title:name,okText:'确认'+name,danger:op==='refund'}))return
        await api(op,{id:j.id});toast('操作完成');await refresh()
      },'sm')
    }
    return ['#'+j.id,person(j),({image:'图片',text:'文字',video:'视频'})[j.kind]||j.kind,badge(states[j.state]||j.state,({review:'cooldown',done:'active',failed:'invalid'})[j.state]),j.cost,j.account,j.created_at,details]
  }))
  page=d.page
  $('#total').textContent='共 '+num(d.total)+' 条 · 第 '+page+' / '+Math.max(1,Math.ceil(d.total/20))+' 页'
  $('#prev').disabled=page===1;$('#next').disabled=page*20>=d.total
}
async function refresh(){
  const ticket=++epoch
  $('#notice').textContent=''
  if(section==='mail'){
    const data=await api('admin_mail')
    if(ticket===epoch)fillMail(data)
    return
  }
  if(section==='pricing'){
    const data=await api('admin_pay_tiers')
    if(ticket===epoch)renderPricing(data.tiers||[])
    return
  }
  if(section==='pool')return
  const dashboard=section==='home'
  if(dashboard&&!$('#dashboard').children.length)$('#dashboard').replaceChildren(el('div',{class:'loading'},'正在加载运营概览…'))
  if(!dashboard&&!$('#data').children.length)$('#data').replaceChildren(el('div',{class:'loading'},'正在加载列表数据…'))
  const d=dashboard?await api('admin_dashboard'):await api('admin_page',{section,page,search:$('#search').value.trim(),filter:$('#filter').value})
  if(ticket!==epoch)return
  if(dashboard)overview(d);else renderList(d)
}
async function navigate(to,filter='',search='',requestedPage=1){
  section=to;page=requestedPage;epoch++
  $('#heading').textContent=titles[to];$('#notice').textContent=''
  for(const b of document.querySelectorAll('nav button'))b.setAttribute('aria-current',b.dataset.id===to?'page':'false')
  $('#listing').hidden=['home','pool','mail','pricing'].includes(to)
  $('#mailer').hidden=to!=='mail'
  $('#pricing').hidden=to!=='pricing'
  $('#dashboard').hidden=to!=='home';$('#pool').hidden=to!=='pool'
  $('#search').placeholder=to==='orders'?'用户、订单号或微信交易号':to==='jobs'?'用户、任务 ID 或上游 ID':'用户名或用户 ID'
  $('#search').value=search;$('#data').replaceChildren();$('#total').textContent=''
  const select=$('#filter')
  select.hidden=!filters[to];select.replaceChildren(new Option('全部状态',''))
  for(const [v,text] of Object.entries(filters[to]||{}))select.add(new Option(text,v))
  select.value=filter
  if(to==='pool'){editingAcc=null;poolTab='list';poolBody.replaceChildren();return renderPool()}
  await refresh()
}
function showMailHelp(){
  $('#qqHelp').hidden=$('#mailConfig').elements.host.value.trim().toLowerCase()!=='smtp.qq.com'
}
$('#mailConfig').oninput=()=>{
  showMailHelp()
  $('#mailConfig').dataset.changed='1'
  $('#mailState').textContent='设置已修改，请先保存再测试。'
}
function fillMail({config,configured}){
  const f=$('#mailConfig')
  f.reset()
  for(const key of ['host','port','sender','username','security'])if(config[key])f.elements[key].value=config[key]
  f.elements.secret.placeholder=configured?'留空保留当前授权码':'请输入 SMTP 授权码'
  delete f.dataset.changed
  showMailHelp()
  $('#mailState').textContent=configured?'已保存配置，请发送测试邮件确认可用。':'尚未配置，用户暂时无法获取注册验证码。'
}
$('#mailConfig').elements.security.onchange=e=>$('#mailConfig').elements.port.value=e.target.value==='ssl'?465:587
for(const form of [$('#mailConfig'),$('#mailTest')])form.onsubmit=safe(async()=>{
  const b=form.querySelector('button')
  if(b.disabled)return
  b.disabled=true;$('#notice').textContent=''
  const save=form.id==='mailConfig'
  try{
    if(!save&&$('#mailConfig').dataset.changed)throw Error('请先保存发件设置，再发送测试邮件。')
    const data=await api(save?'admin_mail_save':'admin_mail_test',Object.fromEntries(new FormData(form)))
    if(save)fillMail(data)
    toast(save?'发件配置已保存':'测试邮件已提交，请检查收件箱')
  }finally{b.disabled=false}
})
function addTierRow(t={yuan:'',points:'',label:''}){
  const row=el('div',{class:'row tier-row'})
  const yuan=el('input',{type:'number',step:'0.01',min:'0.01',max:'100000',placeholder:'金额（元）',value:t.yuan!==''?String(t.yuan):'',required:''})
  yuan.style.width='130px'
  const pts=el('input',{type:'number',step:'1',min:'1',max:'100000000',placeholder:'到账积分',value:t.points!==''?String(t.points):'',required:''})
  pts.style.width='140px'
  const lbl=el('input',{type:'text',maxlength:'20',placeholder:'备注标签（可选，如 热门/测试）',value:t.label||''})
  lbl.style.flex='1'
  const del=el('button',{type:'button',class:'sm danger'},'删除')
  del.onclick=()=>row.remove()
  row.append(yuan,pts,lbl,del)
  $('#tierRows').append(row)
}
function renderPricing(tiers){
  $('#tierRows').replaceChildren()
  if(!tiers.length)addTierRow({yuan:10,points:100,label:''})
  else for(const t of tiers)addTierRow(t)
}
$('#addTier').onclick=()=>addTierRow()
$('#pricingForm').onsubmit=safe(async()=>{
  const rows=[...document.querySelectorAll('#tierRows .tier-row')]
  const tiers=rows.map(r=>{
    const [y,p,l]=r.querySelectorAll('input')
    return {yuan:Number(y.value),points:Number(p.value),label:l.value.trim()}
  })
  const data=await api('admin_pay_tiers_save',{tiers})
  renderPricing(data.tiers||[])
  toast('充值套餐已保存，用户端立即生效')
})
function token(){return Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('')}
function openCredit(u){
  creditUser=u;creditToken=token()
  $('#creditForm').reset();$('#creditError').textContent=''
  $('#target').textContent=u.name+' · 用户 #'+u.id+' · 当前 '+num(u.balance)+' 积分'
  previewCredit();$('#credit').showModal()
}
function previewCredit(){
  const delta=Number($('#direction').value)*Number($('#points').value)
  $('#calc').textContent='调整后余额   '+num(Number(creditUser.balance)+delta)+' 积分'
}
$('#creditForm').oninput=previewCredit
$('#cancel').onclick=()=>$('#credit').close()
$('#creditForm').onsubmit=async e=>{
  e.preventDefault()
  const delta=Number($('#direction').value)*Number($('#points').value),reason=$('#reason').value.trim(),u=creditUser
  const after=Number(u.balance)+delta
  if(!reason||!Number.isSafeInteger(delta)||delta===0||after<0){$('#creditError').textContent='请核对积分和说明，余额不能为负';return}
  if(!await uiConfirm('确认给 '+u.name+'（#'+u.id+'）'+(delta>0?'增加':'扣减')+num(Math.abs(delta))+' 积分？调整后余额为 '+num(after)+'。',{title:'确认调整积分',okText:'确认调整',danger:delta<0}))return
  $('#submitCredit').disabled=true;$('#cancel').disabled=true
  try{
    const result=await api('admin_credit',{userId:Number(u.id),balance:Number(u.balance),delta,reason,token:creditToken})
    $('#credit').close();toast(result.duplicate?'已处理，本次未重复调整':'积分调整成功，余额 '+num(result.balance))
    await refresh().catch(err=>$('#notice').textContent=err.message)
  }catch(err){$('#creditError').textContent=err.message}
  finally{$('#submitCredit').disabled=false;$('#cancel').disabled=false}
}
$('#credit').oncancel=e=>{if($('#submitCredit').disabled)e.preventDefault()}
for(const [key,title] of Object.entries(titles)){
  const b=btn($('nav'),title,()=>navigate(key));b.dataset.id=key
  const icon=document.createElementNS('http://www.w3.org/2000/svg','svg')
  icon.setAttribute('viewBox','0 0 24 24')
  const path=document.createElementNS(icon.namespaceURI,'path')
  for(const [k,v] of Object.entries({d:icons[key],stroke:'currentColor',fill:'none','stroke-width':1.65,'stroke-linecap':'round','stroke-linejoin':'round'}))path.setAttribute(k,v)
  icon.append(path);b.prepend(icon)
}
$('#searchForm').onsubmit=safe(()=>{page=1;return refresh()})
$('#filter').onchange=safe(()=>{page=1;return refresh()})
$('#resetSearch').onclick=safe(()=>navigate(section))
$('#prev').onclick=safe(async()=>{if(page>1){page--;await refresh()}})
$('#next').onclick=safe(async()=>{page++;await refresh()})
$('#reload').onclick=safe(()=>section==='pool'?renderPool():refresh())
$('#checkAll').onclick=safe(async()=>{
  const result=await api('pool_check_all')
  toast('有效 '+result.ok+' 个，异常 '+result.failed+' 个');await renderPool()
})
const adminViewKey=()=>'muse.admin.view.'+encodeURIComponent($('#who').textContent)
window.addEventListener('pagehide',()=>{
  if($('#shell').hidden)return
  try{
    sessionStorage.setItem(adminViewKey(),JSON.stringify({
      section,page,filter:$('#filter').value,search:$('#search').value
    }))
  }catch{}
})
$('#logout').onclick=safe(async()=>{
  await api('logout')
  try{sessionStorage.removeItem(adminViewKey())}catch{}
  lockScreen()
})
async function start(){
  const admin=await api('admin_session')
  if(!admin)return lockScreen()
  $('#who').textContent=admin.name;$('#gate').hidden=true;$('#shell').hidden=false
  let view
  try{view=JSON.parse(sessionStorage.getItem(adminViewKey()))}catch{}
  if(view&&Object.hasOwn(titles,view.section)){
    await navigate(view.section,view.filter,view.search,Number.isSafeInteger(view.page)&&view.page>0?view.page:1)
  }else await navigate('home')
}
$('#login').onsubmit=safe(async()=>{
  $('#loginError').textContent=''
  await api('admin_login',Object.fromEntries(new FormData($('#login'))))
  $('#login').reset();await start()
})
safe(start)()
