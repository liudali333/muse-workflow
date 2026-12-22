'use strict'
;(()=>{
  const form=$('#auth form'),fields=form.elements,submit=$('#authSubmit'),send=$('#sendCode'),msg=$('#error')
  const modes=[...form.querySelectorAll('#authModes button')]
  let signup=false,pending=false,seconds=0
  function controls(){
    for(const b of [...modes,submit])b.disabled=pending
    send.disabled=pending||seconds>0
    send.textContent=seconds?seconds+' 秒':'获取验证码'
  }
  modes.forEach((b,i)=>b.onclick=()=>{
    signup=!!i;msg.textContent=''
    modes.forEach(m=>m.setAttribute('aria-pressed',String(m===b)))
    fields.namedItem('name').placeholder=signup?'邮箱地址':'邮箱或原用户名'
    fields.password.autocomplete=signup?'new-password':'current-password'
    fields.password.value=fields.repeat.value=fields.code.value=''
    $('#signupFields').hidden=!signup
    submit.textContent=signup?'注册并登录':'登录'
  })
  function address(){
    const name=fields.namedItem('name').value.trim()
    if(!name)throw Error(signup?'请输入邮箱':'请输入邮箱或原用户名')
    if(signup&&!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(name))throw Error('请填写有效的邮箱地址')
    return name
  }
  send.onclick=safe(async()=>{
    const name=address()
    pending=true;controls();msg.textContent='正在发送验证码…'
    try{
      await api('send_code',{name})
      msg.textContent='验证码已发送，请查看邮箱和垃圾邮件文件夹'
      seconds=60
      const timer=setInterval(()=>{seconds--;controls();if(!seconds)clearInterval(timer)},1000)
    }finally{pending=false;controls()}
  })
  form.onsubmit=safe(async e=>{
    e.preventDefault()
    if(pending)return
    const name=address(),password=fields.password.value,code=fields.code.value.trim()
    if(!password)throw Error('请输入密码')
    if(signup){
      const len=new TextEncoder().encode(password).length
      if(len<8||len>72)throw Error('密码需 8–72 字节')
      if(password!==fields.repeat.value)throw Error('两次输入的密码不一致')
      if(!/^\d{6}$/.test(code))throw Error('请输入 6 位邮箱验证码')
    }
    pending=true;controls();msg.textContent=signup?'正在注册…':'正在登录…'
    try{
      await api(signup?'register':'login',{name,password,...(signup?{repeat:fields.repeat.value,code}:{})})
      location.replace(location.pathname)
    }finally{pending=false;controls()}
  })
  controls();msg.textContent=''
})()
