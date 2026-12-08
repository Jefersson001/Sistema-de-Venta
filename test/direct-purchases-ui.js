const fs=require('node:fs'),os=require('node:os'),path=require('node:path'),assert=require('node:assert/strict'),{spawn}=require('node:child_process');
(async()=>{
 const base=process.env.NEXO_TEST_BASE_URL;assert.ok(base,'Use isolated PHP runner.');
 const profile=fs.mkdtempSync(path.join(os.tmpdir(),'konta-purchase-ui-')),out=path.resolve('work/direct-purchases-review');fs.mkdirSync(out,{recursive:true});
 const child=spawn(process.env.NEXO_CHROME||'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',['--headless=new','--disable-gpu','--no-sandbox','--remote-debugging-port=0','--no-first-run','--user-data-dir='+profile,'about:blank'],{windowsHide:true,stdio:'ignore'});let ws;
 try{
  const portFile=path.join(profile,'DevToolsActivePort');for(let n=0;!fs.existsSync(portFile)&&n<100;n++)await new Promise(r=>setTimeout(r,100));
  const port=fs.readFileSync(portFile,'utf8').split('\n')[0],target=await(await fetch('http://127.0.0.1:'+port+'/json/new?about:blank',{method:'PUT'})).json();ws=new WebSocket(target.webSocketDebuggerUrl);await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  let id=0;const pending=new Map(),errors=[];ws.onmessage=e=>{const m=JSON.parse(e.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);const p=pending.get(m.id);if(p){clearTimeout(p.timer);pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
  const call=(method,params={})=>new Promise((resolve,reject)=>{const key=++id,timer=setTimeout(()=>reject(Error('CDP timeout '+method)),20000);pending.set(key,{resolve,reject,timer});ws.send(JSON.stringify({id:key,method,params}));});
  const ev=async expression=>{const r=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
  const until=async expression=>{for(let n=0;n<150;n++){try{if(await ev(expression))return;}catch{}await new Promise(r=>setTimeout(r,100));}throw Error('Timed out '+expression+' '+errors.join('; '));};
  const navigate=async route=>{await call('Page.navigate',{url:base+route});await until('document.readyState==="complete"');};
  await call('Page.enable');await call('Runtime.enable');await navigate('/login.php');await ev('document.querySelector("[name=login]").value='+JSON.stringify(process.env.NEXO_TEST_LOGIN)+';document.querySelector("[name=password]").value='+JSON.stringify(process.env.NEXO_TEST_PASSWORD)+';document.querySelector("form").requestSubmit()');await until('!!document.querySelector(".konta-module-card")');
  await navigate('/modules/compra_directa/index.php');await until('!!document.querySelector(".purchase-product")');
  assert.equal(await ev('document.querySelectorAll(".purchase-product").length'),12);
  const firstProduct=await ev('document.querySelector(".purchase-product h3").textContent');
  await ev('document.querySelector("[data-purchase-more]").click()');assert.notEqual(await ev('document.querySelector(".purchase-product h3").textContent'),firstProduct);
  await ev('document.querySelector("[data-purchase-prev]").click()');assert.equal(await ev('document.querySelector(".purchase-product h3").textContent'),firstProduct);
  await ev(`(()=>{const f=document.querySelector('[data-purchase-checkout]');for(const [name,value] of Object.entries(${JSON.stringify({supplier_id:process.env.NEXO_PURCHASE_SUPPLIER,destination_location_id:process.env.NEXO_PURCHASE_LOCATION,payment_term_id:process.env.NEXO_PURCHASE_TERM})})){f.elements[name].value=value;f.elements[name].dispatchEvent(new Event('change',{bubbles:true}));}})()`);
  assert.equal(await ev('document.querySelector("[data-partner-phone]").value'),'04121234567');
  await ev(`document.querySelector('[data-purchase-search]').value='Producto compra rápida';document.querySelector('[data-purchase-search]').dispatchEvent(new Event('input'));document.querySelector('.purchase-product button').click()`);
  assert.equal(await ev('document.querySelectorAll(".purchase-cart-line").length'),1);
  await ev('document.querySelector(".purchase-cart-line .direct-quantity button:nth-of-type(2)").click()');
  assert.equal(await ev('document.querySelector(".purchase-cart-line .direct-quantity input").value'),'2.00');
  await ev('document.querySelector(".purchase-cart-line .direct-quantity button:first-of-type").click()');
  assert.equal(await ev('document.querySelector(".purchase-cart-line .direct-quantity input").value'),'1.00');
  assert.equal(await ev('document.querySelector(".purchase-line-details").open'),false);
  await ev('document.querySelector(".purchase-line-details").open=true');
  await ev(`(()=>{const inputs=document.querySelectorAll('.purchase-cart-line input');inputs[0].value='2';inputs[1].value='8.50';for(const input of inputs)input.dispatchEvent(new Event('input',{bubbles:true}));})()`);
  await ev(`(()=>{const t=document.querySelector('.purchase-cart-line select');t.value=${JSON.stringify(process.env.NEXO_PURCHASE_TAX)};t.dispatchEvent(new Event('change',{bubbles:true}));})()`);
  assert.match(await ev('document.querySelector("[data-purchase-total]").textContent'),/19.72 USD/);
  assert.equal(await ev('document.querySelector("[data-purchase-line-total]").textContent'),'19.72 USD');
  assert.equal(await ev('document.querySelector("[data-purchase-tax-total]").textContent'),'2.72 USD');
  for(const [name,mode] of [['Lote compra rápida','lot'],['Serie compra rápida','serial']]){
   await ev('document.querySelector("[data-purchase-search]").value='+JSON.stringify(name)+';document.querySelector("[data-purchase-search]").dispatchEvent(new Event("input"));document.querySelector(".purchase-product button").click()');
   await ev('(()=>{const row=[...document.querySelectorAll(".purchase-cart-line")].at(-1);window.purchaseTrackingRow=row.dataset.cartProduct})()');
   assert.equal(await ev('document.querySelectorAll(".purchase-line-details")[1].open'),true);
   if(mode==='lot')await ev('(()=>{const row=[...document.querySelectorAll(".purchase-cart-line")].at(-1),name=row.querySelector("input[type=text][required]"),date=row.querySelector("input[type=date]");name.value="LOTE-UI";name.dispatchEvent(new Event("input"));date.value="2030-01-02";date.dispatchEvent(new Event("input"));row.querySelector(".direct-quantity button:nth-of-type(2)").click()})()');
   else await ev('(()=>{const row=[...document.querySelectorAll(".purchase-cart-line")].at(-1),area=row.querySelector("textarea");area.value="SERIE-UI";area.dispatchEvent(new Event("input"));row.querySelector(".direct-quantity button:nth-of-type(2)").click()})()');
   const track=await ev('(()=>{const line=JSON.parse(document.querySelector("[data-purchase-lines]").value).find(l=>String(l.product_id)===window.purchaseTrackingRow);return {quantity:line.quantity,name:line.tracking[0].name,expiration:line.tracking[0].expiration_date}})()');
   assert.equal(track.quantity,'2.00');assert.equal(track.name,mode==='lot'?'LOTE-UI':'SERIE-UI');if(mode==='lot')assert.equal(track.expiration,'2030-01-02');
   await ev('[...document.querySelectorAll(".purchase-cart-line")].at(-1).querySelector(".direct-remove").click()');
  }
  await ev('document.querySelector("[data-unregistered-customer]").click();document.querySelector("[data-create-sales-customer]").click()');
  await until('document.querySelector("[data-sales-customer-frame]").contentDocument?.querySelector("[name=name]")');
  assert.equal(await ev('document.querySelector("[data-sales-customer-frame]").contentDocument.querySelector("[name=type_id]").selectedOptions[0].dataset.contactKind'),'supplier');
  await ev('(()=>{const d=document.querySelector("[data-sales-customer-frame]").contentDocument;d.querySelector("[name=name]").value="Proveedor modal directo QA";d.querySelector("[name=name]").form.requestSubmit()})()');
  await until('!document.querySelector("[data-sales-customer-dialog]").open&&document.querySelector("[name=supplier_id]").selectedOptions[0].textContent.includes("Proveedor modal directo QA")');
  await ev('document.querySelector("[name=supplier_id]").value='+JSON.stringify(process.env.NEXO_PURCHASE_SUPPLIER)+';document.querySelector("[name=supplier_id]").dispatchEvent(new Event("change",{bubbles:true}))');
  await navigate('/modules/compra_directa/index.php');await until('document.querySelectorAll(".purchase-cart-line").length===1');
  assert.equal(await ev(`JSON.parse(document.querySelector('[data-purchase-lines]').value)[0].unit_price`),'8.50');
  const checks=[];
  for(const theme of ['light','dark'])for(const width of [320,390,768,1440]){
   await call('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<600});await ev('document.documentElement.dataset.kontaTheme='+JSON.stringify(theme));
   await ev('document.querySelector(".purchase-line-details").open=true;document.querySelector(".purchase-workspace").scrollIntoView()');
   const result=await ev(`(()=>{const fields=[...document.querySelectorAll('.purchase-cart input,.purchase-cart select')];return {overflow:document.documentElement.scrollWidth>innerWidth+1,small:innerWidth<600?fields.filter(e=>parseFloat(getComputedStyle(e).fontSize)<16).length:0};})()`);assert.equal(result.overflow,false,theme+' '+width+' overflow');assert.equal(result.small,0,'Small inputs');checks.push({theme,width,...result});
   if(width===390||width===1440){const capture=await call('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(out,'purchase-'+width+'-'+theme+'.png'),Buffer.from(capture.data,'base64'));}
  }
  const historyBeforeCheckout=await call('Page.getNavigationHistory'),checkoutEntry=historyBeforeCheckout.entries[historyBeforeCheckout.currentIndex].id;
  await ev('document.querySelector("[data-purchase-checkout]").requestSubmit()');await until('!!document.querySelector("[data-purchase-completed]")?.dataset.purchaseCompleted');
  assert.match(await ev('document.querySelector("main").textContent'),/19.72 USD/);assert.equal(await ev('!!document.querySelector(\'a[href*="type=receipt"]\')'),true);
  const completedKey=await ev('document.querySelector("main").dataset.purchaseCompleted');
  for(const width of [390,1440]){
   await call('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<600});
   for(const panel of ['purchase-payment','purchase-return']){await ev('document.querySelector('+JSON.stringify('[data-purchase-panel="'+panel+'"]')+').click()');assert.equal(await ev('document.getElementById('+JSON.stringify(panel)+').open'),true);assert.equal(await ev('document.documentElement.scrollWidth>innerWidth+1'),false);await ev('document.querySelector('+JSON.stringify('[data-purchase-close="'+panel+'"]')+').click()');}
   for(const channel of ['email','share']){const selector=channel==='email'?'[data-invoice-email-dialog]':'[data-document-share-dialog]';await ev('document.querySelector('+JSON.stringify(channel==='email'?'[data-open-invoice-email]':'[data-open-document-share]')+').click()');await until('document.querySelector('+JSON.stringify(selector+' iframe')+').contentDocument?.querySelector("[name=recipient],[name=phone]")');assert.equal(await ev('document.querySelector('+JSON.stringify(selector+' iframe')+').contentDocument.querySelector('+JSON.stringify('[value="message:invoice"]')+').checked'),true);await ev('document.querySelector('+JSON.stringify(selector)+').close()');}
   const capture=await call('Page.captureScreenshot',{format:'png'});fs.writeFileSync(path.join(out,'purchase-detail-'+width+'.png'),Buffer.from(capture.data,'base64'));
  }
  await call('Page.navigateToHistoryEntry',{entryId:checkoutEntry});await until('!!document.querySelector("[data-purchase-checkout]")&&document.querySelectorAll(".purchase-cart-line").length===0');
  assert.notEqual(await ev('document.querySelector("[name=request_key]").value'),completedKey);
  await navigate('/modules/compra_directa/index.php');await until('!!document.querySelector("[data-purchase-checkout]")');assert.equal(await ev('document.querySelectorAll(".purchase-cart-line").length'),0);
  assert.deepEqual(errors,[]);fs.writeFileSync(path.join(out,'report.json'),JSON.stringify({checks,errors},null,2));console.log('PASS: compra en navegador, teléfono, búsqueda, carrito, borrador conservado, recepción/factura, borrador limpiado y 8 tamaños/temas sin desbordamiento.');await call('Browser.close');
 }finally{ws?.close();child.kill();await new Promise(r=>setTimeout(r,1500));if(path.dirname(profile)===path.resolve(os.tmpdir())&&path.basename(profile).startsWith('konta-purchase-ui-'))fs.rmSync(profile,{recursive:true,force:true,maxRetries:12,retryDelay:250});}
})().catch(e=>{console.error(e);process.exitCode=1;});
