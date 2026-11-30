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


  await size(1440,1000);await call('Page.navigate',{url:base+'/portal-demo.php'});await until('document.readyState==="complete"&&!!document.querySelector("[name=email]")');
  await ev('document.querySelector("[name=email]").value='+JSON.stringify(login)+';document.querySelector("[name=password]").value='+JSON.stringify(password)+';document.querySelector("form").requestSubmit()');
  await until('document.readyState==="complete"&&!!document.querySelector(".community-shell")');
  const id=process.env.NEXO_TEST_REQUEST;
  await call('Page.navigate',{url:base+'/portal-demo.php?request='+id+'&tab=licencia'});await until('document.readyState==="complete"&&!!document.querySelector("[data-request-panel=licencia]")');
  assert.equal(await ev('document.querySelector("[data-request-panel=licencia]").hidden'),false,'Approved license details are not visible.');
  assert.equal(await ev('document.querySelector("[data-request-tab=datos]").compareDocumentPosition(document.querySelector("[data-request-tab=licencia]"))&Node.DOCUMENT_POSITION_FOLLOWING'),4,'License preparation tab does not follow request data.');
  assert.equal(await ev('!!document.querySelector("[data-request-panel=licencia] a,[data-request-panel=licencia] button,[data-request-panel=licencia] form")'),false,'License information tab contains actions.');
  for(const width of [1440,390]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'License details overflow '+width);await shot('client-license-'+width+'.png');}
  await call('Page.navigate',{url:base+'/portal-demo.php?request='+id+'&tab=preparacion&setup_step=tesoreria'});await until('document.readyState==="complete"&&!!document.querySelector(".setup-step-form")');
  assert.equal(await ev('!!document.querySelector("[name=configured_by],.setup-activation-form,a[href*=modules]")'),false,'Client has administrative controls.');
  for(const width of [1440,768,390,320]){
    await size(width,900);await ev('document.fonts.ready');
    assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Client setup overflow '+width);
    await shot('client-setup-'+width+'.png');
  }
  await ev('document.querySelector("[data-request-tab=datos]").click();document.querySelector("[data-request-tab=preparacion]").click()');
  assert.equal(await ev('document.querySelector("[data-request-panel=preparacion]").hidden'),false,'Client preparation tab not interactive.');
  await ev('document.querySelector("[data-chat-text]").value="Tengo una consulta sobre mi negocio.";document.querySelector("[data-chat-text]").dispatchEvent(new Event("input",{bubbles:true}))');
  const beforeHelp=await ev('fetch(document.querySelector("[data-demo-chat]").dataset.url).then(r=>r.json()).then(d=>d.messages.length)');
  await ev('document.querySelector("[data-demo-help]").click()');
  assert.equal(await ev('document.querySelector("[data-request-panel=seguimiento]").hidden'),false,'Help did not open the request conversation.');
  assert.equal(await ev('document.querySelector("[data-chat-text]").value.includes("Cajas y bancos")&&document.querySelector("[data-chat-text]").value.includes("Tengo una consulta")'),true,'Help lost context or an existing draft.');
  assert.equal(await ev('fetch(document.querySelector("[data-demo-chat]").dataset.url).then(r=>r.json()).then(d=>d.messages.length)'),beforeHelp,'Opening help sent a message without user action.');
  await ev('document.querySelector("[data-chat-send]").click()');await until('document.querySelector("[data-chat-text]").value===""&&!document.querySelector("[data-chat-send]").disabled');
  assert.equal(await ev('fetch(document.querySelector("[data-demo-chat]").dataset.url).then(r=>r.json()).then(d=>d.messages.at(-1).body.includes("Cajas y bancos"))'),true,'Help message lost its step when sent.');
  await ev('document.querySelector("[data-request-tab=preparacion]").click()');
  await ev('document.querySelector("[data-setup-add]").click();document.querySelector("[data-field=name]").value="Caja desde portal cliente";document.querySelector(".setup-step-form").requestSubmit()');
  await until('document.readyState==="complete"&&location.search.includes("saved=1")&&location.pathname.endsWith("/portal-demo.php")');
  assert.equal(await ev('location.search.includes("tab=preparacion")'),true,'Client save left preparation tab.');
  await call('Page.navigate',{url:base+'/portal-demo.php?request='+id+'&tab=preparacion&setup_step=tesoreria'});await until('document.readyState==="complete"&&document.body.textContent.includes("Caja desde portal cliente")');
  await call('Page.navigate',{url:base+'/portal-demo.php?request='+id+'&tab=preparacion&setup_step=final'});await until('document.readyState==="complete"&&!!document.querySelector(".setup-final")');
  assert.equal(await ev('!!document.querySelector(".setup-activation-form,[name=duration_days]")'),false,'Client can activate demo.');
  for(const width of [1440,390,320]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true);await shot('client-setup-final-'+width+'.png');}
  assert.deepEqual(errors,[]);console.log('PASS: client wizard at desktop/mobile widths, tabs, dynamic bank creation, saved progress and restricted final review.');
 }finally{
  if(ws)ws.close();chrome.kill();await new Promise(r=>chrome.once('exit',r));
  const resolved=path.resolve(profile);if(path.dirname(resolved)!==path.resolve(os.tmpdir())||!path.basename(resolved).startsWith('konta-entry-'))throw Error('Invalid profile cleanup path');fs.rmSync(resolved,{recursive:true,force:true,maxRetries:8,retryDelay:200});
 }
})().catch(e=>{console.error(e);process.exitCode=1;});
