(() => {
    'use strict';
    const root=document.querySelector('[data-direct-root]');if(!root)return;
    const paymentPanel=root.querySelector('#registrar-cobro'),paymentTrigger=root.querySelector('[data-open-direct-payment]');
    paymentTrigger?.addEventListener('click',()=>{if(!paymentPanel)return;paymentPanel.open=true;paymentPanel.scrollIntoView({block:'start',behavior:'smooth'});paymentPanel.querySelector('[name=amount]')?.focus({preventScroll:true});});
    paymentPanel?.addEventListener('toggle',()=>paymentTrigger?.setAttribute('aria-expanded',String(paymentPanel.open)));
    root.querySelector('[data-close-direct-payment]')?.addEventListener('click',()=>{paymentPanel.open=false;paymentTrigger?.focus();});
    root.querySelector('.direct-history-filters select[name="status"]')?.addEventListener('change',event=>event.target.form.requestSubmit());
    root.querySelector('[data-direct-payment]')?.addEventListener('submit',event=>{event.target.querySelector('button[type="submit"]').disabled=true;});
    window.addEventListener('pageshow',()=>{const button=root.querySelector('[data-direct-payment] button[type="submit"]');if(button)button.disabled=false;});
    const scope=root.dataset.storageScope;
    const completedKey='konta-direct-completed-'+scope;
    function completedKeys(){try{const keys=JSON.parse(localStorage.getItem(completedKey)||'[]');return Array.isArray(keys)?keys.filter(key=>typeof key==='string'&&/^[a-f0-9]{64}$/.test(key)):[];}catch{return [];}}
    const completed=root.querySelector('[data-direct-completed]');
    if(completed){
        try{localStorage.setItem(completedKey,JSON.stringify([...new Set([...completedKeys(),completed.dataset.directCompleted])].slice(-100)));}catch{}
        try{for(let i=localStorage.length-1;i>=0;i--){const key=localStorage.key(i);if(key?.startsWith('vent-direct-'+scope+'-')){const value=JSON.parse(localStorage.getItem(key));if(value.request_key===completed.dataset.directCompleted)localStorage.removeItem(key);}}}catch{}
    }
    const dataNode=root.querySelector('[data-direct-data]');if(!dataNode)return;
    const data=JSON.parse(dataNode.textContent),products=new Map(data.products.map(p=>[String(p.id),p]));
    const grid=root.querySelector('[data-direct-products]'),search=root.querySelector('[data-direct-search]'),form=root.querySelector('[data-direct-form]');
    const request=form?.dataset.requestMode==='1',cart=new Map();let gpsPending=false,gpsGeneration=0,cartTotal=0n,credit=null,creditGeneration=0;
    const cartPanel=form?.querySelector('[data-direct-cart]')||form;
    const pageSize=12;let catalogPage=0;
    const storageKey=form?'vent-direct-'+scope+'-'+form.elements.seller_id.value:null;
    const hundredths=value=>{const s=String(value??'').replace(',','.');if(!/^\d{1,12}(?:\.\d{1,2})?$/.test(s))return null;const [a,b='']=s.split('.');return BigInt(a)*100n+BigInt(b.padEnd(2,'0'));};
    const decimal=value=>(value/100n).toString()+'.'+(value%100n).toString().padStart(2,'0');
    function node(tag,cls,text){const el=document.createElement(tag);if(cls)el.className=cls;if(text!==undefined)el.textContent=text;return el;}
    function lineAmount(product,quantity){const base=(quantity*hundredths(product.unit_price)+50n)/100n;return base+(base*hundredths(product.tax_rate)+5000n)/10000n;}
    function rows(){return [...cart].map(([id,quantity])=>({product_id:Number(id),quantity:decimal(quantity)}));}
    function cartState(){
        const state={lines:rows()};
        for(const key of ['request_key','customer_id','payment_mode','payment_term_id','sale_latitude','sale_longitude','sale_location_source','notes','request_kind'])if(form.elements[key])state[key]=form.elements[key].value;
        return state;
    }
    function signature(state){const {request_key,...payload}=state;return JSON.stringify({...payload,lines:[...payload.lines].sort((a,b)=>a.product_id-b.product_id)});}
    function newRequestKey(){const bytes=new Uint8Array(32);crypto.getRandomValues(bytes);return Array.from(bytes,value=>value.toString(16).padStart(2,'0')).join('');}
    let boundSignature=null;
    function persist(){
        if(!form)return;const state=cartState(),current=signature(state);
        if(completedKeys().includes(state.request_key)&&current===boundSignature){
            cart.clear();form.elements.request_key.value=newRequestKey();boundSignature=signature(cartState());
            try{localStorage.removeItem(storageKey);}catch{}
            renderCart();renderProducts();if(message)message.textContent='Esta venta o solicitud ya se registró. Puedes comenzar una nueva.';
            return false;
        }
        // Retries of unchanged data keep their key. Editing a cart starts a new request.
        if((boundSignature!==null&&current!==boundSignature)||completedKeys().includes(state.request_key)){
            state.request_key=newRequestKey();form.elements.request_key.value=state.request_key;
        }
        boundSignature=current;
        try{localStorage.setItem(storageKey,JSON.stringify(state));}catch{}
    }
    let initial=data.initial||{};
    if(form){
        try{if(!initial.lines){const saved=JSON.parse(localStorage.getItem(storageKey)||'null');if(saved)initial=saved;}}catch{}
        for(const row of Array.isArray(initial.lines)?initial.lines:[]){if(!row||typeof row!=='object')continue;const id=String(row.product_id),qty=hundredths(row.quantity);if(products.has(id)&&qty>0n)cart.set(id,qty);}
        for(const key of ['request_key','customer_id','payment_mode','payment_term_id','sale_latitude','sale_longitude','sale_location_source','notes','request_kind']){
            const input=form.elements[key];if(input&&typeof initial[key]==='string'&&(key!=='request_key'||/^[a-f0-9]{64}$/.test(initial[key])))input.value=initial[key];
        }
        boundSignature=signature(cartState());
        // A completed cart may still be present in another tab or the browser back cache.
        if(completedKeys().includes(form.elements.request_key.value)){
            cart.clear();form.elements.request_key.value=newRequestKey();boundSignature=signature(cartState());
            try{localStorage.removeItem(storageKey);}catch{}
        }
    }
    const message=root.querySelector('[data-direct-message]');
    const SCAN_GAP=50,SCAN_MIN_LENGTH=6,scanStatus=root.querySelector('[data-direct-scan]');
    function codeKey(value){return String(value??'').trim().replace(/\s+/g,'');}
    const byCode=new Map();for(const [id,p] of products)if(p.barcode)byCode.set(codeKey(p.barcode),id);
    let scanTimer,audio=null;
    function beep(ok){
        try{audio??=new (window.AudioContext||window.webkitAudioContext)();const tone=audio.createOscillator(),gain=audio.createGain();
            tone.frequency.value=ok?1250:320;gain.gain.value=.06;tone.connect(gain).connect(audio.destination);tone.start();tone.stop(audio.currentTime+(ok?.07:.25));}catch{}
    }
    function scanFeedback(text,ok){
        if(!scanStatus)return;scanStatus.textContent=text;scanStatus.classList.toggle('direct-scan-error',!ok);scanStatus.classList.toggle('direct-scan-ok',ok);beep(ok);
        clearTimeout(scanTimer);scanTimer=setTimeout(()=>{scanStatus.textContent='';scanStatus.classList.remove('direct-scan-error','direct-scan-ok');},ok?3500:6000);
    }
    // UPC-A (12 digits) and its EAN-13 form (leading zero) are the same product code.
    function findCode(code){
        if(byCode.has(code))return code;
        if(/^\d{12}$/.test(code)&&byCode.has('0'+code))return '0'+code;
        if(/^0\d{12}$/.test(code)&&byCode.has(code.slice(1)))return code.slice(1);
        return code;
    }
    function scanCode(raw){
        const code=findCode(codeKey(raw));if(!code)return;const id=byCode.get(code);
        if(!id){const name=data.barcodes&&Object.hasOwn(data.barcodes,code)?data.barcodes[code]:null;scanFeedback(name?name+': sin existencias disponibles en esta ubicación.':'El código '+code+' no está registrado en ningún producto.',false);return;}
        const p=products.get(id);
        if(!form){if(search){search.value=p.name;catalogPage=0;renderProducts();}scanFeedback('Encontrado: '+p.name,true);return;}
        const before=cart.get(id)||0n;setQuantity(id,before+100n);const after=cart.get(id)||0n;
        if(after<=before){scanFeedback(message?.textContent||'No se pudo agregar '+p.name+'.',false);return;}
        scanFeedback('Agregado: '+p.name+' · '+(p.tracking_mode==='serial'?(after/100n).toString():decimal(after))+(request?' uds. en la solicitud':' en el carrito'),true);
        const line=form.querySelector('.direct-cart-line[data-product-id="'+id+'"]');
        if(line){line.classList.remove('direct-cart-line-scanned');void line.offsetWidth;line.classList.add('direct-cart-line-scanned');}
    }
    function setQuantity(id,qty){
        const p=products.get(id);if(!p||qty===null)return;
        if(p.tracking_mode==='serial'&&qty%100n!==0n){if(message)message.textContent='Los productos por serie requieren cantidades enteras.';return;}
        if(!request&&qty>hundredths(p.available)){if(message)message.textContent='La cantidad supera lo disponible de '+p.name+'.';return;}
        if(qty<=0n)cart.delete(id);else cart.set(id,qty);
        if(message)message.textContent='';renderCart();renderProducts();persist();
    }
    const pager=node('nav','direct-pagination');pager.setAttribute('aria-label','Páginas de productos');
    const previous=node('button','','← Anterior'),next=node('button','','Siguiente →'),pageStatus=node('span');
    previous.type=next.type='button';previous.setAttribute('data-direct-previous','');next.setAttribute('data-direct-next','');pageStatus.setAttribute('aria-live','polite');
    pager.append(previous,pageStatus,next);grid.after(pager);
    function changePage(delta){catalogPage+=delta;renderProducts();grid.closest('.direct-catalog').scrollIntoView({behavior:'smooth',block:'start'});}
    previous.addEventListener('click',()=>changePage(-1));next.addEventListener('click',()=>changePage(1));
    function renderProducts(){
        const term=(search?.value||'').toLocaleLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'');
        const selected=[...products].filter(([,p])=>p.name.toLocaleLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').includes(term)||(term.length>2&&p.barcode&&codeKey(p.barcode).toLocaleLowerCase().includes(term)));
        const pages=Math.max(1,Math.ceil(selected.length/pageSize));catalogPage=Math.max(0,Math.min(catalogPage,pages-1));
        const first=catalogPage*pageSize,last=Math.min(first+pageSize,selected.length);
        const cards=selected.slice(first,last).map(([id,p])=>{
            const card=node('article','direct-product');card.dataset.productId=id;
            card.append(node('span','direct-product-mark',p.name.slice(0,2).toUpperCase()),node('h3','',p.name),node('small','',p.tracking_mode==='none'?'Artículo':p.tracking_mode==='serial'?'Número de serie':'Lotes'));
            if(!request)card.append(node('strong','',p.unit_total+' '+data.currency));
            const bottom=node('div','direct-product-bottom');bottom.append(node('small','',p.available+' disponibles'));
            if(form){const add=node('button','direct-add','+');add.type='button';add.setAttribute('aria-label','Agregar '+p.name);add.addEventListener('click',()=>setQuantity(id,(cart.get(id)||0n)+100n));bottom.append(add);}
            card.append(bottom);return card;
        });grid.replaceChildren(...cards);const empty=root.querySelector('[data-direct-empty]');if(empty)empty.hidden=cards.length>0;
        pager.hidden=pages<=1;previous.disabled=catalogPage===0;next.disabled=catalogPage===pages-1;
        const label=(selected.length?first+1:0)+'–'+last+' de '+selected.length;if(pageStatus.textContent!==label)pageStatus.textContent=label;
    }
    let jump,cartVisible=false;
    if(form){jump=node('button','direct-cart-jump','Ver carrito');jump.type='button';jump.addEventListener('click',()=>cartPanel.scrollIntoView({behavior:'smooth',block:'start'}));root.append(jump);}
    if(cartPanel&&'IntersectionObserver' in window)new IntersectionObserver(entries=>{cartVisible=entries[0].isIntersecting;if(jump)jump.hidden=!cart.size||cartVisible;}).observe(cartPanel);
    function renderCart(){
        if(!form)return;let total=0n,count=0n;
        const list=[...cart].map(([id,quantity])=>{
            const p=products.get(id);count+=quantity;const amount=request?quantity:lineAmount(p,quantity);total+=amount;
            const line=node('div','direct-cart-line'),heading=node('div');line.dataset.productId=id;heading.append(node('strong','',p.name),node('span','',decimal(amount)+(request?' uds.':'')));line.append(heading);
            const controls=node('div','direct-quantity');
            const minus=node('button','','−');minus.type='button';minus.setAttribute('aria-label','Reducir '+p.name);minus.addEventListener('click',()=>setQuantity(id,quantity-100n));
            const serial=p.tracking_mode==='serial',formatQuantity=value=>serial?(value/100n).toString():decimal(value);
            const input=node('input');input.type='number';input.inputMode=serial?'numeric':'decimal';input.min=serial?'1':'0.01';input.step=serial?'1':'0.01';input.value=formatQuantity(quantity);input.setAttribute('aria-label','Cantidad de '+p.name);input.addEventListener('change',()=>{const value=hundredths(input.value);if(value===null){input.value=formatQuantity(quantity);return;}setQuantity(id,value);});
            const plus=node('button','','+');plus.type='button';plus.setAttribute('aria-label','Aumentar '+p.name);plus.addEventListener('click',()=>setQuantity(id,quantity+100n));
            const remove=node('button','direct-remove','×');remove.type='button';remove.setAttribute('aria-label','Quitar '+p.name);remove.addEventListener('click',()=>setQuantity(id,0n));
            controls.append(minus,input,plus,remove);line.append(controls);return line;
        });
        form.querySelector('[data-direct-cart-lines]').replaceChildren(...list);
        form.querySelector('[data-direct-lines]').value=JSON.stringify(rows());
        form.querySelector('[data-direct-total]').textContent=decimal(total)+(request?' uds.':' '+data.currency);
        form.querySelector('[data-direct-submit]').disabled=!cart.size||gpsPending||!navigator.onLine;
        form.querySelector('.direct-cart-hint').hidden=cart.size>0;
        jump.textContent=(request?'Solicitud':'Carrito')+' · '+cart.size+' artículos · '+decimal(total)+(request?' uds.':' '+data.currency);jump.hidden=!cart.size||cartVisible;
        cartTotal=total;showCredit();
    }
    function paymentMode(){
        if(!form||request)return;
        const summary=form.querySelector('[data-direct-cart-customer]'),edit=form.querySelector('[data-direct-edit-customer]');
        if(summary)summary.textContent=form.elements.customer_id.value?form.elements.customer_id.selectedOptions[0].textContent:'Sin cliente seleccionado';
        if(edit)edit.textContent=form.elements.customer_id.value?'Cambiar cliente':'Elegir cliente';
        const option=form.elements.payment_term_id.selectedOptions[0],due=form.querySelector('[data-direct-due]');due.textContent='';
        if(option?.dataset.days){const date=new Date(data.today+'T12:00:00Z');date.setUTCDate(date.getUTCDate()+Number(option.dataset.days));due.textContent='Vencimiento: '+date.toLocaleDateString('es-VE',{timeZone:'UTC'});}
        showCredit();
    }
    function showCredit(){
        const panel=form?.querySelector('[data-direct-credit]');if(!panel)return;
        panel.hidden=!credit||Number(form.elements.payment_term_id.selectedOptions[0]?.dataset.days||0)===0;if(panel.hidden)return;
        const warnings=[];if(hundredths(credit.overdue)>0n)warnings.push('Tiene '+credit.overdue+' '+credit.currency+' vencidos.');
        if(credit.limit!==null&&hundredths(credit.debt)+cartTotal>hundredths(credit.limit))warnings.push('La venta supera el límite de '+credit.limit+' '+credit.currency+'.');
        panel.hidden=!warnings.length;panel.textContent=warnings.join(' ')+(warnings.length?(credit.policy==='block'?' El control bloqueará esta venta a crédito.':' Puedes continuar con la venta.'):'');
    }
    async function loadCredit(strict=false){
        if(!form||request)return;const generation=++creditGeneration;credit=null;form.customerDebtData=null;form.dispatchEvent(new CustomEvent('customer-debt-updated',{detail:null}));showCredit();const id=form.elements.customer_id.value;if(!id)return;
        const url=new URL(location.href);url.searchParams.set('credit_customer_id',id);
        try{const response=await fetch(url,{headers:{Accept:'application/json','X-Nexo-Company-Scope':window.nexoCompanyScope||''}});if(!response.ok)throw Error();const result=await response.json();if(generation!==creditGeneration)return;credit=result;form.customerDebtData=result;form.dispatchEvent(new CustomEvent('customer-debt-updated',{detail:result}));showCredit();return result;}catch{if(generation===creditGeneration){const panel=form.querySelector('[data-direct-credit]');panel.hidden=false;panel.textContent='No se pudo consultar el saldo. Vuelve a seleccionar el cliente o reintenta la confirmación.';}if(strict===true)throw Error('No se pudo consultar el saldo del cliente. Reintenta antes de confirmar.');}
    }
    search?.addEventListener('input',()=>{catalogPage=0;renderProducts();});
    search?.addEventListener('keydown',event=>{
        if(event.key!=='Enter')return;event.preventDefault();
        // A code typed by hand and confirmed with Enter is treated like a scan.
        const typed=codeKey(search.value);
        if(byCode.has(typed)||(data.barcodes&&Object.hasOwn(data.barcodes,typed))){scanCode(typed);search.value='';catalogPage=0;renderProducts();}
    });
    // Barcode scanners type the code like a very fast keyboard and finish with Enter.
    let scanBuffer='',scanLast=0;
    document.addEventListener('keydown',event=>{
        if(event.ctrlKey||event.altKey||event.metaKey||event.isComposing)return;
        const target=event.target,editable=target instanceof HTMLElement&&(target.isContentEditable||['INPUT','TEXTAREA','SELECT'].includes(target.tagName));
        const now=performance.now();if(now-scanLast>SCAN_GAP)scanBuffer='';scanLast=now;
        if(event.key==='Enter'){
            const code=scanBuffer;scanBuffer='';
            if(code.length<SCAN_MIN_LENGTH||target.tagName==='TEXTAREA')return;
            event.preventDefault();event.stopPropagation();
            // Remove what the scanner typed into the focused field, so it does not become a quantity or a search.
            if(editable&&typeof target.value==='string'&&target.value.endsWith(code)){target.value=target.value.slice(0,-code.length);if(target===search){catalogPage=0;renderProducts();}}
            scanCode(code);return;
        }
        if(event.key.length===1)scanBuffer+=event.key;else if(event.key!=='Shift')scanBuffer='';
    },true);
    if(form){
        form.querySelector('[data-direct-edit-customer]')?.addEventListener('click',()=>{
            const customer=form.elements.customer_id;form.querySelector('.direct-sale-details').scrollIntoView({behavior:'smooth',block:'start'});
            (customer.closest('label').querySelector('.searchable-select-input')||customer).focus({preventScroll:true});
        });
        form.addEventListener('change',()=>{paymentMode();persist();});
        form.elements.customer_id?.addEventListener('change',loadCredit);
        form.addEventListener('input',persist);
        let submitting=false;
        window.addEventListener('pageshow',()=>{submitting=false;});
        form.addEventListener('submit',async event=>{
            if(!cart.size||gpsPending||!navigator.onLine){event.preventDefault();message.textContent=!navigator.onLine?'Necesitas conexión para confirmar. Tu carrito se conserva en este navegador.':gpsPending?'Espera a que termine la captura de ubicación.':'Agrega productos antes de continuar.';return;}
            form.querySelector('[data-direct-lines]').value=JSON.stringify(rows());if(persist()===false){event.preventDefault();return;}
            if(request){form.querySelector('[data-direct-submit]').disabled=true;message.textContent='Enviando solicitud…';return;}
            event.preventDefault();if(submitting)return;submitting=true;let sent=false;const before=signature(cartState());form.querySelector('[data-direct-submit]').disabled=true;message.textContent='Consultando saldo del cliente…';
            try{
                const current=await loadCredit(true);
                if(!current||gpsPending||!navigator.onLine||before!==signature(cartState()))throw Error('Los datos o la conexión cambiaron. Revísalos y vuelve a confirmar.');
                if(!window.KontaCustomerDebt)throw Error('No se pudo cargar la confirmación. Recarga la página y reintenta.');
                const accepted=await window.KontaCustomerDebt.confirm(form,current);
                if(!accepted){message.textContent='Venta sin confirmar. Puedes revisar la deuda o continuar editando.';return;}
                if(gpsPending||!navigator.onLine||before!==signature(cartState()))throw Error('Los datos o la conexión cambiaron. Vuelve a confirmar.');
                if(!form.reportValidity())return;
                message.textContent='Confirmando venta…';sent=true;HTMLFormElement.prototype.submit.call(form);
            }catch(error){message.textContent=error.message||'No se pudo confirmar la venta. Reintenta.';}
            finally{if(!sent){submitting=false;form.querySelector('[data-direct-submit]').disabled=!cart.size||gpsPending||!navigator.onLine;}}
        });
        const status=form.querySelector('[data-direct-gps-status]');
        form.querySelector('[data-direct-gps]')?.addEventListener('click',()=>{
            if(!navigator.geolocation){status.textContent='Este navegador no permite capturar la ubicación.';return;}
            const generation=++gpsGeneration;gpsPending=true;status.textContent='Capturando ubicación…';renderCart();
            navigator.geolocation.getCurrentPosition(position=>{
                if(generation!==gpsGeneration)return;gpsPending=false;form.elements.sale_latitude.value=position.coords.latitude.toFixed(6);form.elements.sale_longitude.value=position.coords.longitude.toFixed(6);status.textContent='Ubicación capturada: '+form.elements.sale_latitude.value+', '+form.elements.sale_longitude.value;persist();renderCart();
            },()=>{if(generation!==gpsGeneration)return;gpsPending=false;status.textContent='No se pudo capturar la ubicación. Puedes continuar sin ella.';renderCart();},{enableHighAccuracy:true,timeout:15000,maximumAge:0});
        });
        form.querySelector('[data-direct-clear-gps]')?.addEventListener('click',()=>{gpsGeneration++;gpsPending=false;form.elements.sale_latitude.value='';form.elements.sale_longitude.value='';status.textContent='Ubicación retirada.';persist();renderCart();});
        if(status&&form.elements.sale_latitude.value)status.textContent='Ubicación guardada en el carrito.';
    }
    window.addEventListener('pageshow',event=>{if(event.persisted){
        if(completedKeys().includes(form?.elements.request_key.value)){
            cart.clear();form.elements.request_key.value=newRequestKey();boundSignature=signature(cartState());persist();
        }
        renderCart();if(message)message.textContent='';
    }});
    for(const name of ['online','offline'])window.addEventListener(name,()=>{renderCart();if(message)message.textContent=navigator.onLine?'Conexión recuperada. Revisa y confirma tu carrito.':'Sin conexión. El carrito se conserva, pero no reserva existencias.';});
    // Phone camera as a scanner, with the barcode reader built into the browser (Chrome on Android).
    const cameraButton=root.querySelector('[data-direct-camera]'),cameraDialog=root.querySelector('[data-direct-camera-dialog]');
    if(cameraButton&&cameraDialog&&navigator.mediaDevices?.getUserMedia){
        const video=cameraDialog.querySelector('[data-direct-camera-video]'),cameraStatus=cameraDialog.querySelector('[data-direct-camera-status]'),torch=cameraDialog.querySelector('[data-direct-camera-torch]');
        let stream=null,detector=null,timer=null,lastCode='',lastAt=0,torchOn=false,session=0;
        cameraButton.hidden=false;
        function stopCamera(){
            session++;clearTimeout(timer);timer=null;
            if(stream)for(const track of stream.getTracks())track.stop();
            stream=null;video.srcObject=null;torchOn=false;torch.hidden=true;torch.textContent='Encender linterna';
        }
        async function readFrame(current){
            if(current!==session)return;
            try{
                if(video.readyState>=2){
                    const found=await detector.detect(video);if(current!==session)return;
                    const raw=found.find(item=>item.rawValue)?.rawValue;
                    // The same code stays in view for a while: count it once until it leaves or 1.5 s pass.
                    if(raw&&(raw!==lastCode||performance.now()-lastAt>1500)){scanCode(raw);cameraStatus.textContent=scanStatus?.textContent||raw;cameraStatus.className='direct-camera-status '+(scanStatus?.classList.contains('direct-scan-error')?'direct-scan-error':'direct-scan-ok');navigator.vibrate?.(60);}
                    if(raw){lastCode=raw;lastAt=performance.now();}
                }
            }catch{}
            if(current===session)timer=setTimeout(()=>readFrame(current),180);
        }
        cameraButton.addEventListener('click',async()=>{
            if(!('BarcodeDetector' in window)){scanFeedback('Este navegador no lee códigos con la cámara. Usa Chrome en Android o un lector Bluetooth.',false);return;}
            stopCamera();const current=session;lastCode='';cameraStatus.className='direct-camera-status';cameraStatus.textContent='Abriendo la cámara…';cameraDialog.showModal();
            try{
                const wanted=['ean_13','ean_8','upc_a','upc_e','code_128','code_39','itf','qr_code'],supported=await BarcodeDetector.getSupportedFormats();
                const formats=wanted.filter(format=>supported.includes(format));if(!formats.length)throw Error('formats');
                detector=new BarcodeDetector({formats});
                const opened=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'},width:{ideal:1280},height:{ideal:720}},audio:false});
                if(current!==session){for(const track of opened.getTracks())track.stop();return;}
                stream=opened;video.srcObject=stream;await video.play().catch(()=>{});
                const track=stream.getVideoTracks()[0];torch.hidden=!track?.getCapabilities?.().torch;
                cameraStatus.textContent='Apunta al código de barras del producto.';readFrame(current);
            }catch(error){
                stopCamera();cameraStatus.className='direct-camera-status direct-scan-error';
                cameraStatus.textContent=error?.name==='NotAllowedError'?'No se permitió usar la cámara. Actívala en los permisos del navegador para este sitio.':error?.message==='formats'?'Este teléfono no reconoce códigos de barras de productos.':'No se pudo abrir la cámara. Comprueba que ninguna otra aplicación la esté usando.';
            }
        });
        torch.addEventListener('click',async()=>{const track=stream?.getVideoTracks()[0];if(!track)return;try{torchOn=!torchOn;await track.applyConstraints({advanced:[{torch:torchOn}]});torch.textContent=torchOn?'Apagar linterna':'Encender linterna';}catch{torchOn=false;torch.hidden=true;}});
        cameraDialog.querySelector('[data-direct-camera-close]').addEventListener('click',()=>{stopCamera();cameraDialog.close();});
        cameraDialog.addEventListener('close',stopCamera);
        window.addEventListener('pagehide',()=>{if(cameraDialog.open)cameraDialog.close();stopCamera();});
        document.addEventListener('visibilitychange',()=>{if(document.hidden&&cameraDialog.open)cameraDialog.close();});
    }
    renderProducts();paymentMode();renderCart();loadCredit();
})();
