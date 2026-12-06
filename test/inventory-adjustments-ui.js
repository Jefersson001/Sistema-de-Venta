const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawn} = require('node:child_process');
(async () => {
    const base = process.env.NEXO_TEST_BASE_URL, login = process.env.NEXO_TEST_LOGIN, password = process.env.NEXO_TEST_PASSWORD;
    assert.ok(base && login && password, 'Use the isolated inventory-tracking.php test runner.');
    const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'vent-as-adjust-'));
    const child = spawn(process.env.NEXO_CHROME || 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', ['--headless=new', '--disable-gpu', '--no-sandbox', '--remote-debugging-port=0', '--no-first-run', '--user-data-dir=' + profile, 'about:blank'], {windowsHide:true, stdio:'ignore'});
    let ws;
    try {
        const portFile = path.join(profile, 'DevToolsActivePort');
        for(let i=0; !fs.existsSync(portFile)&&i<100; i++) await new Promise(resolve=>setTimeout(resolve,100));
        const port=fs.readFileSync(portFile,'utf8').split('\n')[0];
        const target=await(await fetch('http://127.0.0.1:'+port+'/json/new?about:blank',{method:'PUT'})).json();
        ws=new WebSocket(target.webSocketDebuggerUrl);
        await new Promise((resolve,reject)=>{ws.onopen=resolve;ws.onerror=reject;});
        let next=0; const pending=new Map(), errors=[];
        ws.onmessage=event=>{const m=JSON.parse(event.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);if(pending.has(m.id)){const p=pending.get(m.id);clearTimeout(p.timer);pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}};
        const call=(method,params={})=>new Promise((resolve,reject)=>{const id=++next;const timer=setTimeout(()=>reject(Error('CDP timeout '+method)),10000);pending.set(id,{resolve,reject,timer});ws.send(JSON.stringify({id,method,params}));});
        const evaluate=async expression=>{const r=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
        const until=async expression=>{for(let i=0;i<100;i++){try{if(await evaluate(expression))return;}catch{}await new Promise(resolve=>setTimeout(resolve,100));}throw Error('Timed out: '+expression+'; errors: '+errors.join('; '));};
        await call('Runtime.enable'); await call('Page.enable');
        await call('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});



        await call('Network.enable');await call('Network.setBlockedURLs',{urls:['*fonts.googleapis.com*','*fonts.gstatic.com*']});
        async function signIn(username){
            await call('Page.navigate',{url:base+'/login.php'});await until('document.readyState==="complete"&&!!document.querySelector("[name=login]")');
            await evaluate('document.querySelector("[name=login]").value='+JSON.stringify(username)+';document.querySelector("[name=password]").value='+JSON.stringify(password)+';document.querySelector("form").requestSubmit()');
            await until('!location.pathname.endsWith("/login.php")');
            await call('Page.navigate',{url:base+'/index.php'});await until('document.readyState==="complete"&&!!document.querySelector("[data-navigation-search]")');
            // The fixtures live in company 1. Login picks the first company by name, and the
            // PHP test adds a foreign company that may sort first, so select company 1 explicitly.
            await evaluate('(async()=>{const f=document.querySelector("[data-company-selector]");if(!f)return;const d=new FormData();d.append("csrf",f.elements.csrf.value);d.append("next",f.elements.next.value);d.append("active_company","1");d.append("companies[]","1");try{await fetch(f.action,{method:"POST",body:d,credentials:"same-origin"});}catch(_){/* multi-company.js reports the scope change; the selection is already saved */}})()');
            await call('Page.navigate',{url:base+'/index.php'});await until('document.readyState==="complete"&&!!document.querySelector("[data-navigation-search]")');
        }
        const search=query=>evaluate('(()=>{const i=document.querySelector("[data-module-search]");i.focus();i.value='+JSON.stringify(query)+';i.dispatchEvent(new Event("input",{bubbles:true}));})()');
        const paths=()=>evaluate('[...document.querySelectorAll(".navigation-search-result small")].map(e=>e.textContent)');
        const key=name=>evaluate('document.querySelector("[data-module-search]").dispatchEvent(new KeyboardEvent("keydown",{key:'+JSON.stringify(name)+',bubbles:true,cancelable:true}))');
        await signIn(login);
        await call('Page.addScriptToEvaluateOnNewDocument',{source:'window.confirm=()=>true'});
        for(const route of ['ajustes.php','ajustes.php?new=1','ajustes.php?id='+process.env.NEXO_ADJUST_DRAFT,'ajustes.php?id='+process.env.NEXO_ADJUST_DONE]){
            await call('Page.navigate',{url:base+'/modules/inventario/'+route});
            await until('document.readyState==="complete"&&!!document.querySelector(".module-context")');
            for(const width of [1366,390]){
                await call('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
                await evaluate('new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))');
                assert.equal(await evaluate('document.documentElement.scrollWidth>innerWidth'),false,route+' at '+width);
            }
        }
        await call('Emulation.setDeviceMetricsOverride',{width:1366,height:900,deviceScaleFactor:1,mobile:false});
        await call('Page.navigate',{url:base+'/modules/inventario/ajustes.php?id='+process.env.NEXO_ADJUST_DRAFT});
        await until('document.readyState==="complete"&&!!document.querySelector("[data-adjustment-form]")');
        assert.equal(await evaluate('document.querySelector("[data-adjustment-apply] button").disabled'),false);
        const plain=process.env.NEXO_ADJUST_PLAIN, lot=process.env.NEXO_ADJUST_LOT;
        await evaluate('document.querySelector("[data-adjustment-add]").click()');
        await evaluate('(()=>{const row=[...document.querySelectorAll("[data-adjustment-line]")].at(-1);const s=row.querySelector("[data-adjustment-product]");s.value='+JSON.stringify(plain)+';s.dispatchEvent(new Event("change",{bubbles:true}));const c=row.querySelector("[data-adjustment-counted]");c.value="1";c.dispatchEvent(new Event("input",{bubbles:true}));})()');
        const plainRow=await evaluate('(()=>{const row=[...document.querySelectorAll("[data-adjustment-line]")].at(-1);return {theoretical:row.querySelector("[data-adjustment-theoretical]").textContent,difference:row.querySelector("[data-adjustment-difference]").textContent,lot:row.querySelector("[data-adjustment-lot]").disabled,loss:row.querySelector("[data-adjustment-difference]").classList.contains("adjustment-loss")};})()');
        assert.deepEqual(plainRow,{theoretical:process.env.NEXO_ADJUST_PLAIN_STOCK,difference:process.env.NEXO_ADJUST_PLAIN_DIFF,lot:true,loss:true});
        assert.equal(await evaluate('document.querySelector("[data-adjustment-apply] button").disabled'),true,'Apply stays enabled with unsaved changes.');
        await evaluate('document.querySelector("[data-adjustment-add]").click()');
        await evaluate('(()=>{const row=[...document.querySelectorAll("[data-adjustment-line]")].at(-1);const s=row.querySelector("[data-adjustment-product]");s.value='+JSON.stringify(lot)+';s.dispatchEvent(new Event("change",{bubbles:true}));const l=row.querySelector("[data-adjustment-lot]");l.value="LOT-1";l.dispatchEvent(new Event("input",{bubbles:true}));const c=row.querySelector("[data-adjustment-counted]");c.value="9";c.dispatchEvent(new Event("input",{bubbles:true}));})()');
        const lotRow=await evaluate('(()=>{const row=[...document.querySelectorAll("[data-adjustment-line]")].at(-1);return {enabled:!row.querySelector("[data-adjustment-lot]").disabled,list:!!document.getElementById(row.querySelector("[data-adjustment-lot]").getAttribute("list"))?.options.length,expiry:row.querySelector("[data-adjustment-expiration]").readOnly,theoretical:row.querySelector("[data-adjustment-theoretical]").textContent};})()');
        assert.deepEqual(lotRow,{enabled:true,list:true,expiry:true,theoretical:process.env.NEXO_ADJUST_LOT_STOCK});
        for(const width of [1366,390]){
            await call('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
            await evaluate('new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))');
            assert.equal(await evaluate('document.documentElement.scrollWidth>innerWidth'),false,'edited form at '+width);
        }
        await evaluate('[...document.querySelectorAll("[data-adjustment-line]")].at(-1).querySelector("[data-adjustment-remove]").click()');
        await evaluate('[...document.querySelectorAll("[data-adjustment-form] button[name=action]")].find(b=>b.value==="save_adjustment").click()');
        await until('document.readyState==="complete"&&document.querySelector(".notice-success")?.textContent.includes("guardado")');
        await evaluate('document.querySelector("[data-adjustment-apply] button").click()');
        await until('document.readyState==="complete"&&document.querySelector(".notice-success")?.textContent.includes("aplicado")');
        if(process.env.NEXO_ADJUST_SCREENSHOT)fs.writeFileSync(process.env.NEXO_ADJUST_SCREENSHOT,Buffer.from((await call('Page.captureScreenshot',{format:'png'})).data,'base64'));
        assert.deepEqual(errors,[]);console.log('PASS: adjustment list, forms, live differences, lot suggestions, dirty guard, save and apply; desktop/mobile bounds.');
        await call('Browser.close');
    } finally {
        ws?.close();child.kill();await new Promise(resolve=>setTimeout(resolve,500));
        if(path.dirname(profile)===path.resolve(os.tmpdir())&&path.basename(profile).startsWith('vent-as-adjust-'))fs.rmSync(profile,{recursive:true,force:true,maxRetries:5,retryDelay:200});
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
