const assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {spawn}=require('node:child_process');
(async()=>{
 const base=process.env.NEXO_TEST_BASE_URL,login=process.env.NEXO_TEST_LOGIN,password=process.env.NEXO_TEST_PASSWORD;
 assert.ok(base&&login&&password,'Use php test/konta-entry.php.');
 const profile=fs.mkdtempSync(path.join(os.tmpdir(),'konta-entry-'));
 const chrome=spawn(process.env.NEXO_CHROME||'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',['--headless=new','--disable-gpu','--no-sandbox','--remote-debugging-port=0','--no-first-run','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:'ignore'});
 let ws;
 try{
  const file=path.join(profile,'DevToolsActivePort');for(let i=0;!fs.existsSync(file)&&i<100;i++)await new Promise(r=>setTimeout(r,100));
  const port=fs.readFileSync(file,'utf8').split('\n')[0],target=await(await fetch('http://127.0.0.1:'+port+'/json/new?about:blank',{method:'PUT'})).json();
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
  for(const step of ['', 'empresa','monedas','contactos','inventario','tesoreria','ventas','compras','restaurante','venta_directa','compra_directa','accesos']){
    await call('Page.navigate',{url:base+'/configurar-demo.php?request='+id+(step?'&step='+step:'')});await until('document.readyState==="complete"&&!!document.querySelector(".demo-onboarding")');
    for(const width of [1440,768,390,320]){await size(width,900);await ev('document.fonts.ready');assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Setup overflow '+step+' '+width);if(['','inventario','monedas'].includes(step))await shot('demo-setup-'+(step||'overview')+'-'+width+'.png');}
    await require('./demo-visual-review')({call,ev},'setup-'+(step||'overview'));
    if(step==='inventario'){await ev('document.querySelector(".setup-existing summary").click()');assert.equal(await ev('document.querySelector(".setup-existing").open'),true,'Existing catalog cannot expand.');await ev('document.querySelector(".setup-existing summary").click()');}
    if(step==='tesoreria'){
      await ev('document.querySelector("[data-setup-add]").click();document.querySelector("[data-setup-add]").click();document.querySelector("[data-setup-remove]").click()');
      await require('./demo-visual-review')({call,ev},'setup-account-line');
      await ev('document.querySelector("[data-field=name]").value="Caja desde navegador";document.querySelector(".setup-step-form").requestSubmit()');
      await until('document.readyState==="complete"&&location.search.includes("saved=1")');
      await call('Page.navigate',{url:base+'/configurar-demo.php?request='+id+'&step=tesoreria'});await until('document.readyState==="complete"&&document.body.textContent.includes("Caja desde navegador")');
    }
  }
  await call('Page.navigate',{url:base+'/configurar-demo.php?request='+id});await until('document.readyState==="complete"&&!!document.querySelector("[name=mode]")');
  await ev('document.querySelector(".setup-mode summary").click()');assert.equal(await ev('document.querySelector(".setup-mode").open'),true,'Mode chooser cannot expand.');
  await ev('document.querySelector("[name=mode][value=manual]").checked=true;document.querySelector(".setup-mode form").requestSubmit()');await until('document.readyState==="complete"&&location.search.includes("saved=1")');
  assert.equal(await ev('document.body.innerText.includes("Manual")'),true,'Mode change did not persist.');
  await call('Page.navigate',{url:base+'/solicitudes-demo.php?request='+id+'&tab=preparacion'});await until('document.readyState==="complete"&&!!document.querySelector(".request-environment-content")');
  assert.equal(await ev('document.querySelector("[data-request-panel=preparacion]").hidden'),false,'Preparation tab is not selected.');
  assert.equal(await ev('!!document.querySelector(".request-preparation-action")'),false,'Old preparation button remains above request.');
  await ev('document.querySelector("[data-request-tab=datos]").click();document.querySelector("[data-request-tab=preparacion]").click()');
  for(const width of [1440,768,390,320]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Embedded setup overflow '+width);await shot('request-preparation-tab-'+width+'.png');}
  await ev('document.querySelector(".setup-mode summary").click();document.querySelector("[name=mode][value=guided]").checked=true;document.querySelector(".setup-mode form").requestSubmit()');
  await until('document.readyState==="complete"&&location.pathname.endsWith("/solicitudes-demo.php")&&location.search.includes("saved=1")');
  await call('Page.navigate',{url:base+'/solicitudes-demo.php?request='+id+'&tab=preparacion&setup_step=inventario'});await until('document.readyState==="complete"&&!!document.querySelector("[data-setup-lines=warehouses]")');
  await ev('document.querySelector("[data-setup-lines=warehouses] [data-setup-add]").click();document.querySelector("[data-setup-lines=warehouses] [data-field=name]").value="Almacen ficha integrada";document.querySelector("[data-setup-lines=warehouses] [data-field=location]").value="Existencias";document.querySelector(".setup-step-form").requestSubmit()');
  await until('document.readyState==="complete"&&location.pathname.endsWith("/solicitudes-demo.php")&&location.search.includes("setup_step=final")&&!!document.querySelector(".setup-final")');
  assert.equal(await ev('document.querySelector("[data-request-panel=preparacion]").hidden'),false,'Saving step left preparation tab.');
  for(const width of [1440,390,320]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Embedded validation overflow '+width);await shot('request-validation-tab-'+width+'.png');}
  assert.deepEqual(errors,[]);console.log('PASS: all setup steps at desktop/mobile sizes, dynamic rows, row removal, real catalog POST and switching mode.');
 }finally{
  if(ws)ws.close();chrome.kill();await new Promise(r=>chrome.once('exit',r));
  const resolved=path.resolve(profile);if(path.dirname(resolved)!==path.resolve(os.tmpdir())||!path.basename(resolved).startsWith('konta-entry-'))throw Error('Invalid profile cleanup path');fs.rmSync(resolved,{recursive:true,force:true,maxRetries:8,retryDelay:200});
 }
})().catch(e=>{console.error(e);process.exitCode=1;});
