(() => {
    document.querySelectorAll('[data-purchase-panel]').forEach(button=>button.addEventListener('click',()=>{const panel=document.getElementById(button.dataset.purchasePanel);panel.open=true;panel.scrollIntoView({behavior:'smooth',block:'start'});}));
    document.querySelectorAll('[data-purchase-close]').forEach(button=>button.addEventListener('click',()=>{document.getElementById(button.dataset.purchaseClose).open=false;document.querySelector('[data-purchase-panel="'+button.dataset.purchaseClose+'"]').focus();}));
    const returnMode=document.querySelector('[data-purchase-return-mode]');
    if(returnMode){const update=()=>document.querySelector('[data-purchase-return-lines]').hidden=returnMode.value==='total';returnMode.addEventListener('change',update);update();}
    const history=document.querySelector('.purchase-history-filters');
    if(history){let timer;history.addEventListener('change',()=>history.requestSubmit());history.querySelector('[name=q]').addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>history.requestSubmit(),450);});}
    const root=document.querySelector('[data-purchase-scope]');
    if(!root)return;
    const storageKey='konta-direct-purchase-'+root.dataset.purchaseScope;
    const completedKey=storageKey+'-completed';
    const completed=()=>{try{return JSON.parse(localStorage.getItem(completedKey)||'[]');}catch{return [];}};
    if(root.dataset.purchaseCompleted){try{const key=root.dataset.purchaseCompleted;localStorage.setItem(completedKey,JSON.stringify([...new Set([...completed(),key])].slice(-30)));const draft=JSON.parse(sessionStorage.getItem(storageKey));if(draft?.request_key===key)sessionStorage.removeItem(storageKey);}catch{}return;}
    const form=document.querySelector('[data-purchase-checkout]');
    if(!form)return;
    const data=JSON.parse(document.querySelector('[data-purchase-data]').textContent);
    const products=new Map(data.products.map(p=>[String(p.id),p]));
    const catalog=form.querySelector('[data-purchase-catalog]'),cart=form.querySelector('[data-purchase-cart]'),field=form.querySelector('[data-purchase-lines]');
    const supplier=form.querySelector('[name=supplier_id]'),currency=form.querySelector('[name=currency_code]');
    const draftFields=['request_key','supplier_id','destination_location_id','payment_term_id','currency_code','order_date','lines_json'];
    if(!document.querySelector('.notice-error'))try{const draft=JSON.parse(sessionStorage.getItem(storageKey));if(draft)for(const name of draftFields)if(typeof draft[name]==='string')form.elements[name].value=draft[name];}catch{}
    supplier.dispatchEvent(new Event('change',{bubbles:true}));
    let lines=[];try{lines=JSON.parse(field.value).filter(l=>products.has(String(l.product_id)));}catch{}
    let catalogPage=0;const pageSize=12;
    const newKey=()=>{const bytes=new Uint8Array(32);crypto.getRandomValues(bytes);return [...bytes].map(b=>b.toString(16).padStart(2,'0')).join('');};
    let boundSignature=null;
    const scaled=(value)=>{const text=String(value).trim().replace(',','.');if(!/^\d+(\.\d{1,2})?$/.test(text))return null;const [whole,fraction='']=text.split('.');return BigInt(whole)*100n+BigInt(fraction.padEnd(2,'0'));};
    const fixed=value=>(value/100n).toString()+'.'+(value%100n).toString().padStart(2,'0');
    const node=(tag,text,className)=>{const el=document.createElement(tag);if(text!==undefined)el.textContent=text;if(className)el.className=className;return el;};
    const money=n=>Number(n).toLocaleString('es-VE',{minimumFractionDigits:2,maximumFractionDigits:2});
    function price(product){
        const match=data.supplierPrices.find(p=>String(p.product_id)===String(product.id)&&String(p.supplier_id)===supplier.value);
        let value=Number(match?.price??product.price),from=product.currency_code,to=currency.value;
        const settings=data.settings,rate=Number(settings.exchange_rate);
        if(from!==to&&rate>0){if(from===settings.primary_code&&to===settings.alternate_code)value*=rate;else if(from===settings.alternate_code&&to===settings.primary_code)value/=rate;}
        return value.toFixed(2);
    }
    function persist(){
        field.value=JSON.stringify(lines);
        const state=Object.fromEntries(draftFields.map(name=>[name,form.elements[name].value]));
        const signature=JSON.stringify({...state,request_key:undefined,lines_json:undefined,lines:[...lines].sort((a,b)=>Number(a.product_id)-Number(b.product_id))});
        if((boundSignature!==null&&signature!==boundSignature)||completed().includes(form.elements.request_key.value))form.elements.request_key.value=newKey();
        boundSignature=signature;
        try{sessionStorage.setItem(storageKey,JSON.stringify(Object.fromEntries(draftFields.map(name=>[name,form.elements[name].value]))));}catch{}
        form.querySelector('[data-purchase-count]').textContent=String(lines.length);
        let total=0n,baseTotal=0n;
        for(const line of lines){const quantity=scaled(line.quantity),price=scaled(line.unit_price);if(quantity===null||price===null)continue;const base=(quantity*price+50n)/100n;const tax=data.taxes.find(t=>String(t.id)===String(line.tax_id));const rate=scaled(tax?.rate||'0')||0n;const amount=(base*rate+5000n)/10000n;baseTotal+=base;total+=base+amount;}
        form.querySelector('[data-purchase-total]').textContent='Base: '+fixed(baseTotal)+' · Impuestos: '+fixed(total-baseTotal)+' · Total: '+fixed(total)+' '+currency.value;
    }
    function renderCatalog(){
        catalog.replaceChildren();const normalize=value=>value.toLocaleLowerCase('es').normalize('NFD').replace(/[\u0300-\u036f]/g,'');const query=normalize(form.querySelector('[data-purchase-search]').value.trim());
        const filtered=data.products.filter(p=>normalize(p.name).includes(query));catalogPage=Math.min(catalogPage,Math.max(0,Math.ceil(filtered.length/pageSize)-1));const first=catalogPage*pageSize,last=Math.min(first+pageSize,filtered.length);
        for(const p of filtered.slice(first,last)){
            const tile=node('article',undefined,'purchase-product');tile.append(node('strong',p.name),node('small',money(price(p))+' '+currency.value));
            const add=node('button','Agregar','contact-button');add.type='button';add.addEventListener('click',()=>{
                const existing=lines.find(l=>String(l.product_id)===String(p.id));
                if(existing)existing.quantity=(Number(existing.quantity)+1).toFixed(2);
                else if(lines.length<100)lines.push({product_id:String(p.id),quantity:'1.00',unit_price:price(p),tax_id:p.tax_id?String(p.tax_id):'',tracking:[]});
                renderCart();
            });tile.append(add);catalog.append(tile);
        }
        form.querySelector('[data-purchase-more]').disabled=last>=filtered.length;
        form.querySelector('[data-purchase-prev]').disabled=catalogPage===0;
        form.querySelector('.purchase-catalog-pager').hidden=filtered.length<=pageSize;
        form.querySelector('[data-purchase-search-status]').textContent=filtered.length?(first+1)+'–'+last+' de '+filtered.length+' productos':'No hay productos que coincidan.';
    }
    function input(labelText,value,attributes,onChange){
        const label=node('label',labelText),control=node('input');Object.assign(control,attributes);control.value=value;control.addEventListener('input',()=>{onChange(control.value);persist();});label.append(control);return label;
    }
    function renderCart(){
        cart.replaceChildren();
        for(const line of lines){
            const p=products.get(String(line.product_id)),row=node('article',undefined,'purchase-cart-line');row.append(node('h3',p.name));
            const grid=node('div',undefined,'contact-form-grid');
            grid.append(input('Cantidad',line.quantity,{type:'number',min:p.tracking_mode==='serial'?'1':'0.01',step:p.tracking_mode==='serial'?'1':'0.01',required:true,inputMode:p.tracking_mode==='serial'?'numeric':'decimal'},v=>line.quantity=v));
            grid.append(input('Costo unitario ('+currency.value+')',line.unit_price,{type:'number',min:'0',step:'0.01',required:true,inputMode:'decimal'},v=>line.unit_price=v));
            row.append(grid);
            const taxLabel=node('label','Impuesto'),tax=node('select');tax.append(new Option('Sin impuesto',''));
            for(const t of data.taxes)tax.append(new Option(t.name+' · '+t.rate+'%',String(t.id)));
            tax.value=String(line.tax_id||'');tax.addEventListener('change',()=>{line.tax_id=tax.value;persist();});taxLabel.append(tax);row.append(taxLabel);
            if(p.tracking_mode==='lot'){
                const track=line.tracking[0]||{name:'',quantity:line.quantity,expiration_date:''};line.tracking=[track];
                row.append(input('Lote recibido *',track.name,{type:'text',required:true,maxLength:100},v=>track.name=v));
            }
            if(p.tracking_mode==='serial'){
                const label=node('label','Series recibidas · una por línea *'),area=node('textarea');area.rows=3;area.required=true;area.value=line.tracking.map(t=>t.name).join('\n');
                area.addEventListener('input',()=>{const expiry=line.tracking[0]?.expiration_date||'';line.tracking=area.value.split(/\r?\n/).map(s=>s.trim()).filter(Boolean).map(name=>({name,quantity:'1.00',expiration_date:expiry}));persist();});label.append(area);row.append(label);
            }
            if(p.tracking_mode!=='none'&&Number(p.expiration_enabled))row.append(input('Fecha de vencimiento',line.tracking[0]?.expiration_date||'',{type:'date'},v=>{if(!line.tracking.length)line.tracking=[{name:'',quantity:p.tracking_mode==='lot'?line.quantity:'1.00'}];for(const t of line.tracking)t.expiration_date=v;}));
            const remove=node('button','Quitar producto','contact-button');remove.type='button';remove.addEventListener('click',()=>{lines=lines.filter(l=>l!==line);renderCart();});row.append(remove);cart.append(row);
        }
        if(!lines.length)cart.append(node('p','Agrega productos para comenzar.'));
        persist();
    }
    form.querySelector('[data-purchase-search]').addEventListener('input',()=>{catalogPage=0;renderCatalog();});
    form.querySelector('[data-purchase-search]').addEventListener('keydown',event=>{if(event.key==='Enter')event.preventDefault();});
    form.querySelector('[data-purchase-more]').addEventListener('click',()=>{catalogPage++;renderCatalog();});
    form.querySelector('[data-purchase-prev]').addEventListener('click',()=>{catalogPage=Math.max(0,catalogPage-1);renderCatalog();});
    form.addEventListener('change',persist);
    supplier.addEventListener('change',renderCatalog);
    let previousCurrency=currency.value;
    currency.addEventListener('change',()=>{
        const rate=Number(data.settings.exchange_rate);
        if(rate>0&&previousCurrency!==currency.value)for(const line of lines){const value=Number(line.unit_price);line.unit_price=(previousCurrency===data.settings.primary_code?value*rate:value/rate).toFixed(2);}
        previousCurrency=currency.value;renderCatalog();renderCart();
    });
    form.addEventListener('submit',event=>{
        const error=form.querySelector('[data-purchase-error]');error.textContent='';
        if(!lines.length){event.preventDefault();error.textContent='Agrega al menos un producto.';return;}
        for(const line of lines)if(products.get(String(line.product_id)).tracking_mode==='lot'&&line.tracking[0])line.tracking[0].quantity=line.quantity;
        persist();
        form.querySelector('button[type=submit]').disabled=true;
    });
    function clearCompleted(){if(!completed().includes(form.elements.request_key.value))return;lines=[];form.elements.request_key.value=newKey();boundSignature=null;renderCart();}
    window.addEventListener('pageshow',()=>{clearCompleted();form.querySelector('button[type=submit]').disabled=false;});
    window.addEventListener('storage',event=>{if(event.key===completedKey)clearCompleted();});
    if(completed().includes(form.elements.request_key.value)){lines=[];form.elements.request_key.value=newKey();}
    renderCatalog();renderCart();
})();
