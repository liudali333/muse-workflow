class CineFilm extends HTMLElement {
 static data=[
 'Parisian Dawn F8F2EC D6A4A8 5E758E 171C24',
 'Nordic Winter EFF4F6 9CB8C6 335B5E 0D171C',
 'Tokyo Midnight F4E6D2 E59654 1F6E6A 0A1114',
 'California Haze FCE3C4 E08266 6A587B 181722',
 'Hong Kong 1992 F7DFC2 B23532 265952 120A0A',
 'Arrakis Gold FAF0DC E2AF6F 9E5B34 1A130F',
 'Ocean Solitude EAF3F5 78B0BE 244A73 07111F',
 'Silver Gelatin F4F3EE BAB8B1 545558 0D0E10',
 'Roman Afternoon FAF1E1 D97B54 5E6B47 1C1612',
 'Seoul Afterglow F2EDF6 D47B9E 3A589E 0C1020'
 ].map(s=>{let a=s.split(' '),colors=a.splice(-4).map(x=>'#'+x);return {name:a.join(' '),colors}})
 static frames=[181,145,143,111,137,185,105,184,141,108]
 constructor(){
 super()
 this.attachShadow({mode:'open'}).innerHTML='<style>:host{display:block;overflow:hidden;pointer-events:none}canvas{display:block;width:100%;height:100%}</style><canvas></canvas>'
 this.canvas=this.shadowRoot.querySelector('canvas')
 this.g=this.canvas.getContext('2d',{alpha:false})
 this.t=0;this.elapsed=0;this.speed=1
 this.paused=matchMedia('(prefers-reduced-motion: reduce)').matches
 this.auto=false
 let noise=document.createElement('canvas');noise.width=noise.height=180
 let g=noise.getContext('2d'),im=g.createImageData(180,180)
 for(let i=0;i<im.data.length;i+=4){let v=Math.random()*255;im.data.set([v,v,v,15],i)}
 g.putImageData(im,0,0);this.grain=this.g.createPattern(noise,'repeat')
 }
 connectedCallback(){
 this.auto=this.hasAttribute('auto')
 this.select(Number(this.getAttribute('theme'))||0)
 if(this.auto&&this.index===0)this.offset=.9;this.ro=new ResizeObserver(()=>{let r=Math.min(devicePixelRatio,2,1920/Math.max(this.clientWidth,this.clientHeight,1));this.canvas.width=Math.max(1,this.clientWidth*r);this.canvas.height=Math.max(1,this.clientHeight*r);this.draw()})
 this.ro.observe(this)
 let tick=now=>{
 let dt=Math.min(.25,(now-(this.last||now))/1000);this.last=now
 if(!this.paused){this.t+=dt*this.speed;this.elapsed+=dt;if(this.auto&&this.elapsed+(this.offset||0)>=CineFilm.frames[this.index]/60)this.select(this.index+1)}
 if(!this.paused||this.mix<1){this.mix=Math.min(1,this.mix+dt*1.65);this.draw()}
 this.id=requestAnimationFrame(tick)}
 this.id=requestAnimationFrame(tick)
 }
 disconnectedCallback(){cancelAnimationFrame(this.id);this.ro.disconnect()}
 select(i){
 this.offset=0;this.index=((Math.trunc(i)%10)+10)%10;this.elapsed=0
 let data=CineFilm.data[this.index]
 this.from=this.current;this.to=data.colors.map(x=>x.slice(1).match(/../g).map(v=>parseInt(v,16)))
 this.mix=this.from&&!this.paused?0:1;this.draw()
 this.dispatchEvent(new CustomEvent('filmchange',{detail:{...data,index:this.index}}))
 }
 draw(){
 let g=this.g,w=this.canvas.width,h=this.canvas.height,t=this.t,m=this.mix**2*(3-2*this.mix)
 this.current=this.to.map((a,i)=>a.map((v,j)=>Math.round(v*m+(this.from?.[i][j]??v)*(1-m))))
 let col=(i,a=1)=>'rgba('+this.current[i].join(',')+','+a+')'
 g.setTransform(w,0,0,h,0,0)
 let bg=g.createLinearGradient(0,.25,1,.5)
 ;[0,.38,.78,1].forEach((v,i)=>bg.addColorStop(v,col(i)))
 g.fillStyle=bg;g.fillRect(0,0,1,1)
 let sin=Math.sin,phase=t*1.45,center=.69+.16*sin(phase),bend=.15*sin(phase*.77)
 // Each ribbon follows a cubic spine with varying width and a luminous edge.
 for(let j=0;j<17;j++){
 let u=j/16,k=phase+u*2.6,x=center+(u-.5)*(.29+.17*sin(phase+.5)),b=bend+.09*sin(k)
 let a=x+b+.05*sin(k),z=x-b+.07*sin(k+1),p=x+.14*sin(k+.7),q=x+.12*sin(k+2)
 function line(d){
 g.beginPath();g.moveTo(a+d,-.1);g.bezierCurveTo(p+d,.32,q+d,.69,z+d,1.1)
 }
 line(0);g.lineTo(1.8,1.1);g.lineTo(1.8,-.1);g.closePath()
 g.fillStyle=col(3,.043+.036*sin(k));g.fill()
 let light=g.createLinearGradient(0,0,0,1)
 light.addColorStop(0,col(0,.02));light.addColorStop(.5+.42*sin(k*1.3),col(0,.3));light.addColorStop(1,col(0,.04))
 for(let [width,opacity] of [[.075,.065],[.032,.10],[.009,.14],[.001,.85]]){
 line(0);g.strokeStyle=light;g.globalAlpha=opacity;g.lineWidth=width;g.stroke()}
 g.globalAlpha=1
 }
 let fog=g.createRadialGradient(.32,.1,0,.32,.1,.97)
 fog.addColorStop(0,col(0,.29));fog.addColorStop(.55,col(1,.04));fog.addColorStop(1,col(3,.53))
 g.fillStyle=fog;g.fillRect(0,0,1,1)
 g.setTransform(1,0,0,1,-Math.floor(t*29)%180,-Math.floor(t*47)%180)
 g.fillStyle=this.grain;g.fillRect(0,0,w+180,h+180)
 }
}
customElements.define('cine-film',CineFilm)
