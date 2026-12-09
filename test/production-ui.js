const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawn} = require('node:child_process');
(async () => {
    const base = process.env.NEXO_TEST_BASE_URL, login = process.env.NEXO_TEST_LOGIN, password = process.env.NEXO_TEST_PASSWORD;
    assert.ok(base && login && password, 'Use the isolated production.php test runner.');
    const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'vent-as-production-'));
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
        await signIn(login);
        const data=JSON.parse(process.env.NEXO_PRODUCTION_UI||'{}');
        const open=async route=>{await call('Page.navigate',{url:base+route});await until('document.readyState==="complete"&&!!document.querySelector("[data-production-form]")');};
        const select=(selector,value)=>evaluate('(()=>{const s=document.querySelector('+JSON.stringify(selector)+');s.value='+JSON.stringify(String(value))+';s.dispatchEvent(new Event("change",{bubbles:true}));})()');

        // List form: add, fill and remove component rows.
        await open('/modules/produccion/listas.php?new=1');
        assert.equal(await evaluate('document.querySelector("[data-production-add]").hidden'),false,'Add button stays hidden.');
        assert.equal(await evaluate('document.querySelectorAll("[data-production-line]").length'),1);
        await evaluate('document.querySelector("[data-production-add]").click()');
        assert.equal(await evaluate('document.querySelectorAll("[data-production-line]").length'),2,'Add component did not add a row.');
        assert.equal(await evaluate('document.querySelectorAll("[data-production-line]")[1].querySelector("select").name'),'lines[1][product_id]','New row uses a fresh index.');
        await select('[data-production-line]:nth-child(2) [data-production-component]',data.flour);
        assert.equal(await evaluate('document.querySelectorAll("[data-production-line]")[1].querySelector("[data-production-uom]").textContent'),'Unidades','Unit does not follow the component.');
        await evaluate('document.querySelectorAll("[data-production-remove]")[0].click();document.querySelectorAll("[data-production-remove]")[0].click()');
        assert.equal(await evaluate('document.querySelectorAll("[data-production-line]").length'),1,'Removing the last row must leave an empty row.');

        // List type: a kit takes consumable products and has no byproducts; «Fabricar» the opposite.
        assert.equal(await evaluate('document.querySelector("[data-production-byproducts-section]").hidden'),false,'Byproducts hidden for a normal list.');
        assert.equal(await evaluate('document.querySelector("[data-production-product] option[value=\\"'+data.dish+'\\"]").disabled'),true,'A consumable product is offered to manufacture.');
        await evaluate('document.querySelector("[data-production-byproduct-add]").click()');
        assert.equal(await evaluate('document.querySelector("[data-production-byproduct] select").name'),'byproducts[0][product_id]','Add byproduct did not add a row.');
        await evaluate('document.querySelector("[data-production-byproduct] [data-production-remove]").click()');
        assert.equal(await evaluate('document.querySelectorAll("[data-production-byproduct]").length'),0,'Remove byproduct left the row.');
        await select('[data-production-product]',data.cheese);
        await select('[data-production-type]','kit');
        assert.equal(await evaluate('document.querySelector("[data-production-byproducts-section]").hidden&&!document.querySelector("[data-production-type-help=kit]").hidden&&document.querySelector("[data-production-type-help=normal]").hidden'),true,'The kit type does not switch the form.');
        assert.equal(await evaluate('document.querySelector("[data-production-product]").value'),'','A storable product stays selected for a kit.');
        assert.equal(await evaluate('(()=>{const s=document.querySelector("[data-production-product]");return !s.querySelector("option[value=\\"'+data.dish+'\\"]").disabled&&s.querySelector("option[value=\\"'+data.cheese+'\\"]").disabled;})()'),true,'The kit type does not offer consumable products.');

        // Confirmed order: the produced quantity scales the proposed consumption; a backorder only when producing less.
        await open('/modules/produccion/index.php?id='+data.confirmed);
        assert.equal(await evaluate('!!document.querySelector("[data-production-finish]")&&document.querySelector("[data-production-backorder]").hidden'),true,'Registrar producción is missing or offers a backorder by default.');
        await evaluate('(()=>{const i=document.querySelector("[data-production-produced]");i.value="1";i.dispatchEvent(new Event("input",{bubbles:true}));})()');
        assert.deepEqual(await evaluate('[...document.querySelectorAll("[data-production-scaled]")].map(i=>i.placeholder)'),['10.00','5.00'],'The proposed quantities do not follow the produced quantity.');
        assert.equal(await evaluate('document.querySelector("[data-production-backorder]").hidden'),false,'Producing less does not offer the backorder.');

        // Order form: the list sets product and quantity; another product clears the list; lots follow tracking.
        await open('/modules/produccion/index.php?new=1');
        assert.equal(await evaluate('[...document.querySelectorAll("[data-production-lot-field]")].every(f=>f.hidden)'),true,'Lot fields visible without product.');
        await select('[data-production-bom]',data.bom);
        assert.equal(await evaluate('document.querySelector("[data-production-product]").value'),String(data.cake),'The list did not select its product.');
        assert.equal(await evaluate('document.querySelector("[name=quantity]").value'),'2.00','The list did not propose its yield.');
        assert.equal(await evaluate('[...document.querySelectorAll("[data-production-lot-field]")].every(f=>!f.hidden&&!f.querySelector("input").disabled)'),true,'Lot fields hidden for a tracked product.');
        await select('[data-production-product]',data.bread);
        assert.equal(await evaluate('document.querySelector("[data-production-bom]").value'),'','Another product must clear the list.');
        assert.equal(await evaluate('[...document.querySelectorAll("[data-production-lot-field]")].every(f=>f.hidden&&f.querySelector("input").disabled)'),true,'Lot fields stay for an untracked product.');

        // Draft order: editing blocks the actions until saved.
        await open('/modules/produccion/index.php?id='+data.draft);
        assert.equal(await evaluate('document.querySelector("[data-production-dirty]").hidden'),true);
        await evaluate('(()=>{const i=document.querySelector("[name=notes]");i.value="Cambio";i.dispatchEvent(new Event("input",{bubbles:true}));})()');
        assert.equal(await evaluate('!document.querySelector("[data-production-dirty]").hidden&&[...document.querySelectorAll("[data-production-action] button")].every(b=>b.disabled)'),true,'Unsaved changes do not block confirm or cancel.');

        // Pages fit a phone width.
        await call('Emulation.setDeviceMetricsOverride',{width:500,height:900,deviceScaleFactor:1,mobile:true});
        for(const route of ['/modules/produccion/index.php','/modules/produccion/listas.php','/modules/produccion/index.php?id='+data.draft,'/modules/produccion/listas.php?id='+data.bom,'/modules/produccion/index.php?id='+data.confirmed,'/modules/produccion/faltantes.php?resolved=1','/modules/produccion/listas.php?new=1&type=kit']){
            await call('Page.navigate',{url:base+route});await until('document.readyState==="complete"');
            assert.ok(await evaluate('document.documentElement.scrollWidth<=501'),'Horizontal overflow on '+route);
        }
        assert.deepEqual(errors,[]);console.log('PASS: production UI: component and byproduct rows, kit type, list selects product and yield, lot fields by tracking, produced quantity scaling, dirty guard and phone width.');
        await call('Browser.close');
    } finally {
        ws?.close();child.kill();await new Promise(resolve=>setTimeout(resolve,500));
        if(path.dirname(profile)===path.resolve(os.tmpdir())&&path.basename(profile).startsWith('vent-as-production-'))fs.rmSync(profile,{recursive:true,force:true,maxRetries:5,retryDelay:200});
    }
})().catch(error=>{console.error(error);process.exitCode=1;});
