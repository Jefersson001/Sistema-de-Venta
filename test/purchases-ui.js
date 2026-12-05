const fs=require('node:fs'),os=require('node:os'),path=require('node:path'),assert=require('node:assert/strict'),{spawn}=require('node:child_process');
(async()=>{
 const base=process.env.NEXO_TEST_BASE_URL;assert.ok(base,'Use isolated ticket runner.');
 const profile=fs.mkdtempSync(path.join(os.tmpdir(),'konta-purchase-ui-')),out=path.resolve('work/purchases-review');fs.mkdirSync(out,{recursive:true});
 const child=spawn(process.env.NEXO_CHROME||'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',['--headless=new','--disable-gpu','--no-sandbox','--remote-debugging-port=0','--no-first-run','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:'ignore'});let ws;
 try{
  const portFile=path.join(profile,'DevToolsActivePort');for(let n=0;!fs.existsSync(portFile)&&n<100;n++)await new Promise(r=>setTimeout(r,100));
  const port=fs.readFileSync(portFile,'utf8').split('\n')[0],target=await(await fetch('http://127.0.0.1:'+port+'/json/new?about:blank',{method:'PUT'})).json();ws=new WebSocket(target.webSocketDebuggerUrl);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  let id=0;const pending=new Map(),errors=[];ws.onmessage=e=>{const m=JSON.parse(e.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);const p=pending.get(m.id);if(p){clearTimeout(p.timer);pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
  const call=(method,params={})=>new Promise((resolve,reject)=>{const key=++id,timer=setTimeout(()=>reject(Error('CDP timeout '+method)),20000);pending.set(key,{resolve,reject,timer});ws.send(JSON.stringify({id:key,method,params}));});
  const ev=async expression=>{const r=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  const until=async expression=>{for(let n=0;n<150;n++){try{if(await ev(expression))return;}catch{}await new Promise(r=>setTimeout(r,100));}throw Error('Timed out '+expression+' '+errors.join('; ')+' '+await ev('location.href+" "+document.body.textContent.slice(0,700)'));};
  const navigate=async route=>{await call('Page.navigate',{url:base+route});await until('document.readyState==="complete"');};
  await call('Page.enable');await call('Runtime.enable');await navigate('/login.php');await ev('document.querySelector("[name=login]").value='+JSON.stringify(process.env.NEXO_TEST_LOGIN)+';document.querySelector("[name=password]").value='+JSON.stringify(process.env.NEXO_TEST_PASSWORD)+';document.querySelector("form").requestSubmit()');await until('!!document.querySelector(".konta-module-card")');
  await ev(`(()=>{const f=document.querySelector('[data-company-selector]');document.body.dataset.pendingSwitch='1';for(const c of f.querySelectorAll('[name="companies[]"]'))c.checked=c.value==='1';f.querySelector('[name=active_company]').value='1';f.requestSubmit();})()`);
  await until('document.readyState==="complete"&&!document.body.dataset.pendingSwitch&&document.querySelector("[name=active_company]")?.value==="1"');

  const checks=[];
  for(const width of [390,1440]){
   await call('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<600});
   await navigate('/modules/compras/index.php?id='+process.env.NEXO_PURCHASE_ID);await until('!!document.querySelector("[data-order-form]")');
   const formCapture=await call('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(out,'purchase-form-'+width+'.png'),Buffer.from(formCapture.data,'base64'));
   assert.equal(await ev('document.querySelector("[data-order-total]").textContent'),'23.20');
   await ev('document.querySelector("[data-order-quantity]").value="4";document.querySelector("[data-order-quantity]").dispatchEvent(new Event("input",{bubbles:true}))');
   assert.equal(await ev('document.querySelector("[data-order-total]").textContent'),'46.40');assert.equal(await ev('document.querySelector("[data-order-tax-group] dd").textContent'),'6.40');
   assert.equal(await ev('document.documentElement.scrollWidth>innerWidth+1'),false);
   await ev('document.querySelector("[data-unregistered-customer]").click();document.querySelector("[data-create-sales-customer]").click()');
   await until('document.querySelector("[data-sales-customer-frame]").contentDocument?.querySelector("[name=type_id]")');
   assert.equal(await ev('document.querySelector("[data-sales-customer-frame]").src.includes("wizard_role=supplier")'),true);
   assert.equal(await ev('document.querySelector("[data-sales-customer-frame]").contentDocument.querySelector("[name=type_id]").selectedOptions[0].textContent.toLowerCase().includes("proveedor")'),true);
   if(width===390){
    await ev('(()=>{const d=document.querySelector("[data-sales-customer-frame]").contentDocument;d.querySelector("[name=name]").value="Proveedor desde modal QA";d.querySelector("[name=name]").form.requestSubmit()})()');
    await until('!document.querySelector("[data-sales-customer-dialog]").open&&document.querySelector("[data-purchase-supplier]").selectedOptions[0].textContent.includes("Proveedor desde modal QA")');
   }else await ev('document.querySelector("[data-close-sales-customer]").click()');
   for(const channel of ['email','share']){
    await ev('document.querySelector('+JSON.stringify(channel==='email'?'[data-open-invoice-email]':'[data-open-document-share]')+').click()');
    const sel=channel==='email'?'[data-invoice-email-dialog]':'[data-document-share-dialog]';
    await until('document.querySelector('+JSON.stringify(sel+' iframe')+').contentDocument?.querySelector("[name=recipient],[name=phone]")');
    assert.equal(await ev('document.querySelector('+JSON.stringify(sel+' iframe')+').contentDocument.querySelector('+JSON.stringify('[value="message:purchase"]')+').checked'),true);
    assert.equal(await ev('(()=>{const d=document.querySelector('+JSON.stringify(sel+' iframe')+').contentDocument;return d.documentElement.scrollWidth>d.documentElement.clientWidth+1})()'),false);
    await ev('document.querySelector('+JSON.stringify(sel)+').close()');
   }
   await navigate('/modules/compras/index.php?q='+encodeURIComponent('Proveedor mejoras QA'));await until('!!document.querySelector("[data-record-products-url]")');
   await ev('document.querySelector("[data-record-products-url]").click()');await until('document.querySelector("[data-record-products-content]").textContent.includes("Producto compras QA")');
   assert.equal(await ev('document.documentElement.scrollWidth>innerWidth+1'),false);
   const capture=await call('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(out,'purchase-details-'+width+'.png'),Buffer.from(capture.data,'base64'));
   checks.push({width,totals:true,supplierWizard:true,email:true,whatsapp:true,productDetails:true});
  }
  assert.deepEqual(errors,[]);fs.writeFileSync(path.join(out,'report.json'),JSON.stringify({checks,errors},null,2));console.log('PASS: purchase form totals, supplier modal, mail/WhatsApp dialogs and product details at 390/1440 px without horizontal overflow.');await call('Browser.close');
 }finally{ws?.close();child.kill();await new Promise(r=>setTimeout(r,1500));if(path.dirname(profile)===path.resolve(os.tmpdir())&&path.basename(profile).startsWith('konta-purchase-ui-'))fs.rmSync(profile,{recursive:true,force:true,maxRetries:12,retryDelay:250});}
})().catch(e=>{console.error(e);process.exitCode=1;});
