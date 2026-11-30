// A genuinely isolated browser context: this client does not share the admin cookie jar.
const assert=require('node:assert/strict');
module.exports=async({port,base,requestId})=>{
    const sockets=[];
    const rpc=async url=>{
        const socket=new WebSocket(url);sockets.push(socket);await new Promise((resolve,reject)=>{socket.onopen=resolve;socket.onerror=reject;});let id=0;const pending=new Map();
        socket.onmessage=event=>{const message=JSON.parse(event.data),entry=pending.get(message.id);if(!entry)return;clearTimeout(entry.timer);pending.delete(message.id);message.error?entry.reject(Error(message.error.message)):entry.resolve(message.result);};
        return(method,params={})=>new Promise((resolve,reject)=>{const key=++id,timer=setTimeout(()=>{pending.delete(key);reject(Error('Second session timeout '+method));},20000);pending.set(key,{resolve,reject,timer});socket.send(JSON.stringify({id:key,method,params}));});
    };
    const version=await(await fetch('http://127.0.0.1:'+port+'/json/version')).json(),browser=await rpc(version.webSocketDebuggerUrl);
    const {browserContextId}=await browser('Target.createBrowserContext'),{targetId}=await browser('Target.createTarget',{url:'about:blank',browserContextId});
    const targets=await(await fetch('http://127.0.0.1:'+port+'/json/list')).json(),target=targets.find(target=>target.id===targetId);const call=await rpc(target.webSocketDebuggerUrl);
    const ev=async expression=>{const result=await call('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(result.exceptionDetails)throw Error(result.exceptionDetails.text);return result.result.value;};
    const until=async expression=>{for(let n=0;n<200;n++){try{if(await ev(expression))return;}catch{}await new Promise(resolve=>setTimeout(resolve,100));}throw Error('Isolated client did not update: '+expression);};
    await call('Page.enable');await call('Runtime.enable');await call('Emulation.setDeviceMetricsOverride',{width:390,height:1000,mobile:true,deviceScaleFactor:1});await call('Page.navigate',{url:base+'/portal-demo.php'});
    await until('document.readyState==="complete"&&!!document.querySelector("[name=email]")');
    await ev('document.querySelector("[name=email]").value="demo-ui@example.test";document.querySelector("[name=password]").value="Browser-Only-QA-7291";document.querySelector(".demo-form").requestSubmit()');await until('document.readyState==="complete"&&!!document.querySelector(".request-tree-link")');
    await call('Page.navigate',{url:base+'/portal-demo.php?request='+requestId});await until('document.readyState==="complete"&&!!document.querySelector("[data-demo-state]")');
    assert.equal(await ev('!!document.querySelector("[data-system-access]")'),false,'Pending isolated client has ERP link');
    const original=await ev('location.href');
    return {
        async expectState(state){
            await call('Page.bringToFront');await until('document.querySelector(".request-phases [aria-current=step]").textContent.includes('+JSON.stringify(state==='approved'?'Preparación de ambiente':'Rechazada')+')');
            assert.equal(await ev('!!document.querySelector("[data-system-access]")'),false,'Approval alone exposed ERP access before preparing/activating the environment');
            assert.equal(await ev('document.querySelector("[data-next-title]").textContent'),state==='approved'?'Preparación del ambiente':'Solicitud rechazada','Client next step did not follow approval/rejection');
            assert.equal(await ev('location.href'),original,'Live update navigated away from client page');
            assert.equal(await ev('document.documentElement.scrollWidth<=innerWidth+1'),true,'Live state overflowed mobile');
        },
        async close(){await browser('Target.disposeBrowserContext',{browserContextId});sockets.forEach(socket=>socket.close());console.log('PASS: isolated client/admin browser sessions update approval, rejection and ERP access without reloading.');}
    };
};
