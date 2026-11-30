const assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {spawn}=require('node:child_process');
(async()=>{
 const base=process.env.NEXO_TEST_BASE_URL,login=process.env.NEXO_TEST_LOGIN,password=process.env.NEXO_TEST_PASSWORD;
 assert.ok(base&&login&&password,'Use php test/konta-entry.php.');
 const profile=fs.mkdtempSync(path.join(os.tmpdir(),'konta-entry-'));
 const chrome=spawn(process.env.NEXO_CHROME||'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',['--headless=new','--disable-gpu','--no-sandbox','--remote-debugging-port=0','--no-first-run','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:'ignore'});
 let ws;
 try{
  const file=path.join(profile,'DevToolsActivePort');let port='';
  for(let i=0;!port&&i<100;i++){try{port=fs.readFileSync(file,'utf8').split('\n')[0].trim();}catch(error){if(error.code!=='EBUSY'&&error.code!=='ENOENT')throw error;}if(!port)await new Promise(r=>setTimeout(r,100));}
  if(!port)throw Error('Chrome did not publish its DevTools port.');const target=await(await fetch('http://127.0.0.1:'+port+'/json/new?about:blank',{method:'PUT'})).json();
  ws=new WebSocket(target.webSocketDebuggerUrl);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  let next=0;const pending=new Map(),errors=[];
  ws.onmessage=e=>{const m=JSON.parse(e.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);if(pending.has(m.id)){const p=pending.get(m.id);clearTimeout(p.timer);pending.delete(m.id);m.error?p.j(Error(m.error.message)):p.r(m.result);}};
  const call=(method,params={})=>new Promise((r,j)=>{const id=++next,timer=setTimeout(()=>j(Error('CDP timeout '+method)),15000);pending.set(id,{r,j,timer});ws.send(JSON.stringify({id,method,params}));});
  const ev=async expression=>{const r=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  const until=async expression=>{for(let i=0;i<150;i++){try{if(await ev(expression))return;}catch{}await new Promise(r=>setTimeout(r,100));}throw Error('Timeout '+expression+' '+errors.join('; '));};
  await call('Runtime.enable');await call('Page.enable');
  const size=(width,height)=>call('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<600});
  const shot=async name=>{const r=await call('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(os.tmpdir(),name),Buffer.from(r.data,'base64'));};


  await size(1440,1000);await call('Page.navigate',{url:base+'/admin-comercial.php'});await until('document.readyState==="complete"&&!!document.querySelector("[name=email]")');
  await ev('document.querySelector("[name=email]").value='+JSON.stringify(login)+';document.querySelector("[name=password]").value='+JSON.stringify(password)+';document.querySelector("form").requestSubmit()');
  await until('location.pathname.endsWith("/solicitudes-demo.php")&&document.readyState==="complete"');

  const id=process.env.NEXO_TEST_REQUEST;
  await call('Page.navigate',{url:base+'/solicitudes-demo.php?request='+id+'&tab=configuracion&setup_step=final'});await until('document.readyState==="complete"&&!!document.querySelector(".setup-final")');
  for(const width of [1440,768,390,320]){await size(width,900);await ev('document.fonts.ready');assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Final review overflow '+width);await shot('demo-final-review-'+width+'.png');}
  await require('./demo-visual-review')({call,ev},'activation-review');
  assert.equal(await ev('!document.querySelector("[name=duration_days]")&&document.querySelector(".setup-final").textContent.includes("Duración aprobada: 12 días")'),true,'Activation does not display the approved duration.');
  await ev('document.querySelector("[name=confirm_activation]").checked=true;const warning=document.querySelector("[name=accept_warnings]");if(warning)warning.checked=true;document.querySelector(".setup-activation-form").requestSubmit()');
  await until('document.readyState==="complete"&&location.search.includes("activated=1")&&!document.querySelector(".setup-activation-form")');
  for(const width of [1440,390]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true);await shot('demo-final-activated-'+width+'.png');}
  await require('./demo-visual-review')({call,ev},'activation-result');
  assert.equal(await ev('location.pathname.endsWith("/solicitudes-demo.php")&&location.search.includes("tab=configuracion")'),true,'Activation left the request tab');
  await call('Page.navigate',{url:base+'/portal-demo.php'});await until('document.readyState==="complete"&&!!document.querySelector("[name=email]")');
  await ev('document.querySelector("[name=email]").value='+JSON.stringify(process.env.NEXO_TEST_CLIENT_LOGIN)+';document.querySelector("[name=password]").value='+JSON.stringify(password)+';document.querySelector(".demo-form").requestSubmit()');
  await until('document.readyState==="complete"&&!!document.querySelector(".community-shell")');
  await call('Page.navigate',{url:base+'/portal-demo.php?request='+id});await until('document.readyState==="complete"&&!!document.querySelector("[data-system-access]")');
  assert.equal(await ev('document.querySelector("[data-demo-first-access]").open'),false,'First-login instructions must start compact.');
  await ev('document.querySelector("[data-demo-first-access] summary").click()');
  assert.equal(await ev('document.getElementById("demo-login-password").type'), 'password','Temporary password starts exposed.');
  await ev('document.querySelector("[data-demo-secret]").click()');assert.equal(await ev('document.getElementById("demo-login-password").type'),'text');
  await ev('document.querySelector("[data-demo-secret]").click()');assert.equal(await ev('document.getElementById("demo-login-password").type'),'password');
  for(const width of [1440,390,320]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'First-login guidance overflow '+width);await shot('demo-first-login-'+width+'.png');}
  assert.deepEqual(errors,[]);console.log('PASS: final review, real activation, compact first-login instructions and password visibility at desktop/mobile widths.');
 }finally{
  if(ws)ws.close();chrome.kill();await new Promise(r=>chrome.once('exit',r));
  const resolved=path.resolve(profile);if(path.dirname(resolved)!==path.resolve(os.tmpdir())||!path.basename(resolved).startsWith('konta-entry-'))throw Error('Invalid profile cleanup path');fs.rmSync(resolved,{recursive:true,force:true,maxRetries:8,retryDelay:200});
 }
})().catch(e=>{console.error(e);process.exitCode=1;});
