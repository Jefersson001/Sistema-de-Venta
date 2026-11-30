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
  await until('document.readyState==="complete"&&!!document.querySelector(".community-shell")');
  assert.equal(await ev('!!document.querySelector(".community-navigation a[href*=tutoriales]")'),true,'Admin Mi espacio has no tutorial library.');
  await call('Page.navigate',{url:base+'/tutoriales.php?side=admin&form=section'});await until('document.readyState==="complete"&&!!document.querySelector("[data-tutorial-form]")');
  for(const width of [1440,768,390,320]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Tutorial form overflow '+width);await shot('tutorial-section-form-'+width+'.png');}
  await ev('document.querySelector("[name=title]").value="Ventas desde navegador";document.querySelector("[name=description]").value="Ayuda para vendedores";document.querySelector("[data-tutorial-form]").requestSubmit()');
  await until('document.readyState==="complete"&&location.search.includes("saved=1")&&!!document.querySelector(".tutorial-section-heading")');
  const section=await ev('new URL(location.href).searchParams.get("section")');
  await call('Page.navigate',{url:base+'/tutoriales.php?side=admin&form=video&section='+section});await until('document.readyState==="complete"&&!!document.querySelector("[data-tutorial-source]")');
  await ev('document.querySelector("[data-tutorial-source]").value="link";document.querySelector("[data-tutorial-source]").dispatchEvent(new Event("change"))');assert.equal(await ev('document.querySelector("[data-tutorial-link]").hidden'),false,'Video source selector does not work.');
  await ev('document.querySelector("[data-tutorial-source]").value="upload";document.querySelector("[data-tutorial-source]").dispatchEvent(new Event("change"))');
  for(const width of [1440,390,320]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true);await shot('tutorial-video-form-'+width+'.png');}
  const webm=await ev('new Promise((resolve,reject)=>{const c=document.createElement("canvas");c.width=64;c.height=64;const ctx=c.getContext("2d");ctx.fillStyle="green";ctx.fillRect(0,0,64,64);const stream=c.captureStream(5);const r=new MediaRecorder(stream,{mimeType:"video/webm"});const chunks=[];r.ondataavailable=e=>chunks.push(e.data);r.onerror=e=>reject(Error("recording"));r.onstop=()=>{stream.getTracks().forEach(t=>t.stop());const f=new FileReader();f.onload=()=>resolve(f.result.split(",")[1]);f.readAsDataURL(new Blob(chunks,{type:"video/webm"}));};r.start();let n=0;const timer=setInterval(()=>{ctx.fillStyle=n++%2?"green":"blue";ctx.fillRect(0,0,64,64);},150);setTimeout(()=>{clearInterval(timer);r.stop();},750);})');
  fs.writeFileSync(process.env.NEXO_TEST_TUTORIAL_FILE,Buffer.from(webm,'base64'));
  const {root}=await call('DOM.getDocument'),{nodeId}=await call('DOM.querySelector',{nodeId:root.nodeId,selector:'[name=video_file]'});await call('DOM.setFileInputFiles',{nodeId,files:[process.env.NEXO_TEST_TUTORIAL_FILE]});
  await ev('document.querySelector("[name=title]").value="Tutorial grabado en navegador";document.querySelector("[data-tutorial-form]").requestSubmit()');
  await until('document.readyState==="complete"&&location.search.includes("saved=1")&&!!document.querySelector(".tutorial-table")');
  await ev('document.querySelector(".tutorial-row-actions a:last-child").click()');await until('document.readyState==="complete"&&!!document.querySelector("video")');const video=await ev('new URL(location.href).searchParams.get("video")');
  await call('Page.navigate',{url:base+'/portal-demo.php'});await until('document.readyState==="complete"&&!!document.querySelector("[name=email]")');
  await ev('document.querySelector("[name=email]").value='+JSON.stringify(process.env.NEXO_TEST_CLIENT_LOGIN)+';document.querySelector("[name=password]").value='+JSON.stringify(password)+';document.querySelector(".demo-form").requestSubmit()');
  await until('document.readyState==="complete"&&!!document.querySelector(".community-shell")');
  await size(390,900);assert.equal(await ev('(()=>{const a=[...document.querySelectorAll(".community-mobile-nav a")].map(a=>a.getBoundingClientRect().top);return Math.max(...a)-Math.min(...a)<2;})()'),true,'Mobile navigation wrapped into two rows.');
  await call('Page.navigate',{url:base+'/tutoriales.php?video='+video});await until('document.readyState==="complete"&&!!document.querySelector("video")&&document.querySelector("video").readyState>=1');
  assert.equal(await ev('document.querySelector("video").videoWidth'),64,'Uploaded WebM cannot decode.');
  await ev('document.querySelector("video").muted=true;document.querySelector("video").play()');await until('document.querySelector("video").currentTime>0');await ev('document.querySelector("video").pause()');
  for(const width of [1440,768,390,320]){await size(width,900);assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Tutorial player overflow '+width);await shot('tutorial-player-'+width+'.png');}
  await call('Page.navigate',{url:base+'/tutoriales.php?section='+section});await until('document.readyState==="complete"&&!!document.querySelector(".tutorial-grid")');
  assert.equal(await ev('!!document.querySelector("[name=requires_demo],[data-tutorial-form]")'),false,'Client sees tutorial editing controls.');
  assert.deepEqual(errors,[]);console.log('PASS: admin section creation, source controls, real WebM upload and client playback, responsive forms/player and mobile navigation.');
 }finally{
  if(ws)ws.close();chrome.kill();await new Promise(r=>chrome.once('exit',r));
  const resolved=path.resolve(profile);if(path.dirname(resolved)!==path.resolve(os.tmpdir())||!path.basename(resolved).startsWith('konta-entry-'))throw Error('Invalid profile cleanup path');fs.rmSync(resolved,{recursive:true,force:true,maxRetries:8,retryDelay:200});
 }
})().catch(e=>{console.error(e);process.exitCode=1;});
