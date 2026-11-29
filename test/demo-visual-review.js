const fs=require('node:fs'),os=require('node:os'),path=require('node:path'),assert=require('node:assert/strict');
module.exports=async function review({call,ev},name){
 if(process.env.NEXO_VISUAL_REVIEW!=='1')return;
 const out=path.join(os.tmpdir(),'konta-demo-visual-review');fs.mkdirSync(out,{recursive:true});
 for(const width of [1440,768,390,320]){
  await call('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<600});
  await ev('document.fonts.ready');await ev('window.scrollTo(0,0)');
  const metrics=await ev(`(()=>{const visible=e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden';return {width:innerWidth,scrollWidth:document.documentElement.scrollWidth,height:document.documentElement.scrollHeight,controls:[...document.querySelectorAll('main .site-button,main input:not([type=hidden]),main select,main textarea')].filter(visible).map(e=>{const r=e.getBoundingClientRect();return {tag:e.tagName,type:e.type,name:e.name,text:(e.textContent||'').trim().slice(0,60),x:r.x,width:r.width,height:r.height};})};})()`);
  assert.ok(metrics.scrollWidth<=width+1,name+' horizontal overflow '+width);
  for(const control of metrics.controls){assert.ok(control.x>=-1&&control.x+control.width<=width+1,name+' clipped control '+JSON.stringify(control));if(control.tag==='BUTTON'||control.tag==='A')assert.ok(control.height>=40,name+' short touch control '+JSON.stringify(control));}
  const aligned=await ev(`([...document.querySelectorAll('.demo-preparation footer.admin-request-actions,.setup-step-form footer.admin-request-actions')].every(footer=>{const buttons=[...footer.querySelectorAll('.site-button')].filter(e=>e.getClientRects().length);return buttons.length<2||buttons.every(button=>{const r=button.getBoundingClientRect(),first=buttons[0].getBoundingClientRect();return Math.abs(r.top-first.top)<=1&&Math.abs(r.bottom-first.bottom)<=1;});}))`);
  assert.ok(aligned,name+' footer actions are not aligned '+width);
  fs.writeFileSync(path.join(out,name+'-'+width+'.json'),JSON.stringify(metrics,null,2));
  for(const position of ['top','bottom']){
   await ev(position==='top'?'window.scrollTo(0,0)':'window.scrollTo(0,document.documentElement.scrollHeight)');
   const shot=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(out,name+'-'+width+'-'+position+'.png'),Buffer.from(shot.data,'base64'));
  }
 }
 await ev('window.scrollTo(0,0)');
};
