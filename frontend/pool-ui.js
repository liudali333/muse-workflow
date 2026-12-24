'use strict'
// --- Muse Account Pool Dashboard (Shared by Admin Panel & Personal User Pool) ---
async function renderPool(){
  const isAdmin=(typeof state==='undefined')?true:!!state?.user?.admin
  const data=await api('pool_list')
  const st=data.stats
  poolBody.replaceChildren()

  const banner=el('div',{style:'margin:4px 0 12px;padding:10px 12px;border-radius:10px;background:rgba(108,182,255,.10);border:1px solid rgba(108,182,255,.24);font-size:12px;color:#cfe4ff;line-height:1.6'})
  banner.textContent=isAdmin
    ?'每个账号均记录归属者：标记为「公共号池」的账号供所有用户扣积分使用；用户自行添加的账号归属本人，仅本人免费使用（0 积分）。'
    :'您添加的 Muse Cookie 仅归您本人使用，可添加多个账号并发轮询，使用自己的号生成完全免费（0 积分）；当您没有可用个人账号时，将自动使用公共号池并扣积分。'
  poolBody.append(banner)

  const statsEl=el('div',{class:'stats'})
  for(const [label,val] of [
    [isAdmin?'总账号':'我的账号',st.total],
    ['活跃可用',st.active],
    ['冷却中',st.cooldown],
    ['检测未通过',st.invalid],
    ['已停用',st.disabled],
    ['并发占用',`${st.active_jobs} / ${st.capacity}`],
  ]){
    const box=el('div',{class:'stat'})
    box.append(el('small',{},label),el('b',{},String(val)))
    statsEl.append(box)
  }
  poolBody.append(statsEl)

  const tabs=el('div',{class:'tabs'})
  btn(tabs,'账号列表',()=>{poolTab='list';editingAcc=null;return renderPool()},poolTab==='list'?'go':'')
  btn(tabs,editingAcc?'编辑账号':'＋ 添加账号',()=>{poolTab='form';return renderPool()},poolTab==='form'?'go':'')
  btn(tabs,'批量导入',()=>{poolTab='import';editingAcc=null;return renderPool()},poolTab==='import'?'go':'')
  btn(tabs,'独立登录导号',()=>{poolTab='login';editingAcc=null;return renderPool()},poolTab==='login'?'go':'')
  poolBody.append(tabs)

  if(poolTab==='login'){
    const box=el('div',{class:'pool-form'})
    box.append(el('small',{},'为什么退出登录会失效？点击 muse.ai 的「退出登录」会直接吊销服务端 hatch_sess。使用下方独立隔离登录工具，每个账号都在全新独立浏览器环境中登录，登录成功自动抓取 Cookie 并直接关闭窗口（不点退出），所有账号 Cookie 互不影响、长期有效！'))
    const scopeSel=el('select')
    scopeSel.add(new Option('导入到公共号池（扣积分共用）','shared'))
    scopeSel.add(new Option('导入为我的专属（免费不扣分）','mine'))
    scopeSel.value=isAdmin?'shared':'mine'
    const out=el('div',{style:'display:grid;gap:10px'})
    const genRow=el('div',{class:'row'})
    if(isAdmin)genRow.append(scopeSel)
    btn(genRow,'生成 30 分钟导号口令',async()=>{
      const res=await api('pool_token',{scope:isAdmin?scopeSel.value:'mine'})
      const origin=(typeof API_BASE==='string'&&API_BASE)?API_BASE:location.origin
      const cmd=`node tools/muse-login.mjs --server ${origin} --token ${res.token} --loop`
      out.replaceChildren()
      out.append(el('small',{},'方式一（推荐）：在本机终端运行下方命令，自动弹出全新隔离浏览器，登录后自动保存为 muse001/muse002 并关闭窗口，按回车可连续导下一个号：'))
      const cmdBox=el('textarea',{rows:'3',readonly:''})
      cmdBox.value=cmd
      const copyRow=el('div',{class:'row'})
      btn(copyRow,'复制隔离登录命令',async()=>{
        await navigator.clipboard.writeText(cmd)
        toast('已复制命令，在项目目录终端粘贴运行即可')
      },'go sm')
      btn(copyRow,'仅复制导号口令（用于浏览器插件）',async()=>{
        await navigator.clipboard.writeText(res.token)
        toast('已复制 30 分钟导号口令')
      },'sm')
      out.append(cmdBox,copyRow)
      out.append(el('small',{},'方式二（浏览器插件）：在 Chrome/Edge 扩展管理加载项目中的 tools/muse-extension 文件夹（勾选「允许在无痕模式下运行」），每次打开无痕窗口登录 muse.ai 后点击插件一键同步，同步完直接关掉无痕窗口即可。'))
    },'go')
    box.append(genRow,out)
    poolBody.append(box)
    return
  }

  if(poolTab==='form'){
    const a=editingAcc||{id:0,name:'',mode:'muse_cookie',base_url:'https://muse.ai',proxy:'',max_concurrency:1,owner_id:isAdmin?0:1}
    const form=el('div',{class:'pool-form'})
    const grid=el('div',{class:'pool-grid'})
    const nameIn=el('input',{placeholder:'留空自动按 muse001 顺延命名',value:a.name||''})
    const modeSel=el('select')
    modeSel.add(new Option('Muse Cookie 直连 (muse.ai)','muse_cookie'))
    if(isAdmin)modeSel.add(new Option('HTTP API 节点 (OpenAI/muse2api)','muse_api'))
    modeSel.value=isAdmin?(a.mode||'muse_cookie'):'muse_cookie'
    const scopeSel=el('select')
    scopeSel.add(new Option('公共号池（扣积分共用）','shared'))
    scopeSel.add(new Option('我的专属（免费不扣分）','mine'))
    scopeSel.value=Number(a.owner_id)>0?'mine':'shared'
    const urlIn=el('input',{placeholder:'接口地址',value:a.base_url||'https://muse.ai'})
    const proxyIn=el('input',{placeholder:'代理(可选) http:// 或 socks5://',value:a.proxy||''})
    const concIn=el('input',{type:'number',min:'1',max:isAdmin?'10':'5',value:String(a.max_concurrency||1),placeholder:'单号最大并发'})

    const fields=[['账号名称',nameIn]]
    if(isAdmin){
      fields.push(['归属范围',scopeSel],['接入方式',modeSel],['服务地址',urlIn])
    }
    fields.push(['代理（可选）',proxyIn],['单账号最大并发',concIn])
    for(const [caption,input] of fields){
      const field=el('label',{},caption);field.append(input);grid.append(field)
    }

    const cookieIn=el('textarea',{rows:'4',placeholder:a.id?'留空则保持原 Cookie；粘贴 hatch_sess=...; hatch_vml=... 可更新':'粘贴 Muse 登录态 Cookie（包含 hatch_sess=...; hatch_vml=...）'})
    const keyIn=el('input',{type:'password',autocomplete:'new-password',placeholder:a.id?'留空则保持原 API Key':'输入 API Bearer Key'})
    const syncFields=()=>{
      const isCookie=!isAdmin||modeSel.value==='muse_cookie'
      cookieIn.hidden=!isCookie
      keyIn.hidden=isCookie
      if(!a.id&&isAdmin) urlIn.value=isCookie?'https://muse.ai':'http://127.0.0.1:18610'
    }
    modeSel.onchange=syncFields
    syncFields()

    const actions=el('div',{class:'row'})
    btn(actions,a.id?'保存修改':'添加到号池',async()=>{
      await api('pool_save',{
        id:a.id||0,
        name:nameIn.value,
        mode:isAdmin?modeSel.value:'muse_cookie',
        scope:isAdmin?scopeSel.value:'mine',
        base_url:isAdmin?urlIn.value:'https://muse.ai',
        cookie:cookieIn.value,
        api_key:isAdmin?keyIn.value:'',
        proxy:proxyIn.value,
        max_concurrency:Number(concIn.value||1),
      })
      toast(a.id?'号池账号已更新':'已添加到号池')
      editingAcc=null;poolTab='list'
      await renderPool();await refresh()
    },'go')
    if(a.id) btn(actions,'取消编辑',()=>{editingAcc=null;poolTab='list';return renderPool()})
    form.append(grid,cookieIn,keyIn,actions)
    poolBody.append(form)
    return
  }

  if(poolTab==='import'){
    const box=el('div',{class:'pool-form'})
    const row=el('div',{class:'pool-grid'})
    const modeSel=el('select')
    modeSel.add(new Option('Muse Cookie 批量导入','muse_cookie'))
    if(isAdmin)modeSel.add(new Option('HTTP API 节点批量导入','muse_api'))
    const scopeSel=el('select')
    scopeSel.add(new Option('导入到公共号池（扣积分）','shared'))
    scopeSel.add(new Option('导入为我的专属（免费）','mine'))
    const urlIn=el('input',{placeholder:'默认 Base URL',value:'https://muse.ai'})
    const concIn=el('input',{type:'number',min:'1',max:isAdmin?'10':'5',value:'1'})
    modeSel.onchange=()=>{urlIn.value=modeSel.value==='muse_cookie'?'https://muse.ai':'http://127.0.0.1:18610'}
    if(isAdmin){
      row.append(scopeSel,modeSel,urlIn,concIn)
    }else{
      const fConc=el('label',{},'单号最大并发');fConc.append(concIn)
      row.append(fConc)
    }
    const tip=el('small',{},isAdmin
      ?'每行一条（# 开头忽略）。Cookie 模式支持：名称 | hatch_sess=...; hatch_vml=... | 代理(可选)，或直接每行一条 Cookie。API 模式支持：名称 | URL | Key | 代理(可选)。'
      :'每行一条（# 开头忽略），支持直接每行粘贴一条 Muse Cookie，或写为：名称 | hatch_sess=...; hatch_vml=... | 代理(可选)。')
    const ta=el('textarea',{rows:'7',placeholder:'acc-01 | hatch_sess=xxx; hatch_vml=yyy\nacc-02 | hatch_sess=aaa; hatch_vml=bbb | http://127.0.0.1:7890'})
    const actions=el('div',{class:'row'})
    btn(actions,'开始批量导入',async()=>{
      const res=await api('pool_import',{
        text:ta.value,
        mode:isAdmin?modeSel.value:'muse_cookie',
        scope:isAdmin?scopeSel.value:'mine',
        base_url:isAdmin?urlIn.value:'https://muse.ai',
        max_concurrency:Number(concIn.value||1),
      })
      let msg=`导入完成：新增 ${res.imported}，更新 ${res.updated}`
      if(res.errors?.length) msg+=`，失败 ${res.errors.length}（${res.errors[0]}）`
      toast(msg)
      poolTab='list'
      await renderPool();await refresh()
    },'go')
    box.append(row,tip,ta,actions)
    poolBody.append(box)
    return
  }

  if(!data.accounts.length){
    poolBody.append(el('small',{},isAdmin
      ?'号池为空，请点击「＋ 添加账号」或「批量导入」录入 Muse 账号 Cookie。'
      :'您尚未添加自己的 Muse Cookie，点击「＋ 添加账号」或「批量导入」后即可免费生成，不扣积分。'))
    return
  }
  const table=el('table',{class:'pool-table'})
  table.innerHTML='<thead><tr><th>账号 / 归属</th><th>状态</th><th>凭据与代理</th><th>并发</th><th>成功/失败</th><th>最近错误 / 测活</th><th>操作</th></tr></thead><tbody></tbody>'
  const tbody=table.querySelector('tbody')
  for(const a of data.accounts){
    const tr=document.createElement('tr')
    const tdName=document.createElement('td')
    tdName.append(el('b',{},a.name))
    const tagsRow=el('div')
    tagsRow.append(el('span',{class:'tag'},a.mode==='muse_cookie'?'Cookie直连':a.mode.startsWith('model_')?'在线模型':'HTTP API'))
    if(!a.mode.startsWith('model_')){
      const ownerTag=Number(a.owner_id)>0
        ?(isAdmin?(a.owner_name?`专属: ${a.owner_name}`:`专属 #${a.owner_id}`):'我的专属 · 免费')
        :'公共号池'
      tagsRow.append(el('span',{class:'tag',style:Number(a.owner_id)>0?'background:rgba(74,222,128,.16);color:#86efac':''},ownerTag))
    }
    tdName.append(tagsRow)

    const tdStatus=document.createElement('td')
    tdStatus.append(el('span',{class:'badge b-'+a.status},a.status==='invalid'?'检测未通过':statusText[a.status]||a.status))
    if(a.cooldown_until) tdStatus.append(el('div',{},'至 '+a.cooldown_until))

    const tdCred=document.createElement('td')
    if(a.mode==='muse_cookie'){
      const tags=el('div')
      if(a.has_hatch_sess) tags.append(el('span',{class:'tag'},'hatch_sess'))
      if(a.has_hatch_vml) tags.append(el('span',{class:'tag'},'hatch_vml'))
      tdCred.append(tags,el('small',{},a.cookie_preview||'-'))
    } else {
      tdCred.append(el('div',{},a.base_url),el('small',{},a.api_key_preview||'-'))
    }
    if(a.proxy) tdCred.append(el('div',{},'代理: '+a.proxy))

    const tdConc=el('td',{},`${a.active_jobs} / ${a.max_concurrency}`)
    const tdStat=el('td',{},`${a.total_ok} / ${a.total_fail}`)

    const tdErr=document.createElement('td')
    if(a.last_error) tdErr.append(el('div',{style:'color:#ff9dad;max-width:200px;word-break:break-word'},a.last_error))
    if(a.last_check_at) tdErr.append(el('small',{},'测活: '+a.last_check_at))

    const tdOps=document.createElement('td')
    const opRow=el('div',{class:'row'})
    if(!a.mode.startsWith('model_'))btn(opRow,'测活',async()=>{
      const r=await api('pool_check',{id:a.id})
      toast(a.name+': '+(r.message||(r.ok?'检测通过':'检测未通过')))
      await renderPool();await refresh()
    },'sm')
    if(!a.mode.startsWith('model_'))btn(opRow,'编辑',()=>{editingAcc=a;poolTab='form';return renderPool()},'sm')
    btn(opRow,a.status==='disabled'?'启用':'停用',async()=>{
      await api('pool_toggle',{id:a.id,enable:a.status==='disabled'})
      await renderPool();await refresh()
    },'sm')
    if(a.status==='cooldown'||a.status==='invalid'){
      btn(opRow,'重置',async()=>{
        await api('pool_reset',{id:a.id})
        toast('已重置账号状态')
        await renderPool();await refresh()
      },'sm')
    }
    if(!a.mode.startsWith('model_'))btn(opRow,'删除',async()=>{
      if(!confirm('确定删除号池账号 '+a.name+'？'))return
      await api('pool_delete',{id:a.id})
      await renderPool();await refresh()
    },'sm danger')
    tdOps.append(opRow)

    tr.append(tdName,tdStatus,tdCred,tdConc,tdStat,tdErr,tdOps)
    tbody.append(tr)
  }
  const wrap=el('div',{class:'tableWrap'})
  wrap.append(table)
  poolBody.append(wrap)
}
