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
    const expanded=new Set();let cartVisible=false;
    const shortcut=form.querySelector('.purchase-cart-shortcut');
    const taxFor=line=>data.taxes.find(t=>String(t.id)===String(line.tax_id));
    function amounts(line){const quantity=scaled(line.quantity),cost=scaled(line.unit_price);if(quantity===null||cost===null)return null;const base=(quantity*cost+50n)/100n,rate=scaled(taxFor(line)?.rate||'0')||0n;const tax=(base*rate+5000n)/10000n;return {base,tax,total:base+tax};}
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
        for(const line of lines){const amount=amounts(line);if(!amount)continue;baseTotal+=amount.base;total+=amount.total;}
        form.querySelector('[data-purchase-base]').textContent=fixed(baseTotal)+' '+currency.value;
        form.querySelector('[data-purchase-tax-total]').textContent=fixed(total-baseTotal)+' '+currency.value;
        form.querySelector('[data-purchase-total]').textContent=fixed(total)+' '+currency.value;
        form.querySelector('[data-purchase-shortcut-total]').textContent=fixed(total)+' '+currency.value;
        shortcut.hidden=!lines.length||cartVisible;
        form.querySelector('[data-purchase-empty]').hidden=!!lines.length;
        form.querySelector('[data-purchase-cart-supplier]').textContent=supplier.value?supplier.selectedOptions[0].textContent:'Sin proveedor seleccionado';
        form.querySelector('[data-purchase-edit-supplier]').textContent=supplier.value?'Cambiar proveedor':'Elegir proveedor';
        for(const row of cart.querySelectorAll('[data-cart-product]')){const line=lines.find(l=>String(l.product_id)===row.dataset.cartProduct);if(!line)continue;const amount=amounts(line);row.querySelector('[data-purchase-line-total]').textContent=amount?fixed(amount.total)+' '+currency.value:'Revisa el importe';row.querySelector('[data-purchase-line-summary]').textContent='Costo: '+(line.unit_price||'0')+' '+currency.value+' · '+(taxFor(line)?.name||'Sin impuesto');}
    }
    function renderCatalog(){
        catalog.replaceChildren();const normalize=value=>value.toLocaleLowerCase('es').normalize('NFD').replace(/[\u0300-\u036f]/g,'');const query=normalize(form.querySelector('[data-purchase-search]').value.trim());
        const filtered=data.products.filter(p=>normalize(p.name).includes(query));catalogPage=Math.min(catalogPage,Math.max(0,Math.ceil(filtered.length/pageSize)-1));const first=catalogPage*pageSize,last=Math.min(first+pageSize,filtered.length);
        for(const p of filtered.slice(first,last)){
            const tile=node('article',undefined,'direct-product purchase-product');tile.append(node('span',p.name.slice(0,2).toLocaleUpperCase('es'),'direct-product-mark'),node('h3',p.name),node('small',p.tracking_mode==='serial'?'Número de serie':p.tracking_mode==='lot'?'Lotes':p.product_type==='service'?'Servicio':'Artículo'),node('strong',money(price(p))+' '+currency.value));
            const bottom=node('div',undefined,'direct-product-bottom');bottom.append(node('small','Costo unitario'));
            const add=node('button','+','direct-add');add.type='button';add.setAttribute('aria-label','Agregar '+p.name);add.addEventListener('click',()=>{
                const existing=lines.find(l=>String(l.product_id)===String(p.id));
                if(existing)existing.quantity=(Number(existing.quantity)+1).toFixed(2);
                else if(lines.length<100)lines.push({product_id:String(p.id),quantity:'1.00',unit_price:price(p),tax_id:p.tax_id?String(p.tax_id):'',tracking:[]});
                renderCart();
            });bottom.append(add);tile.append(bottom);catalog.append(tile);
        }
        form.querySelector('[data-purchase-more]').disabled=last>=filtered.length;
        form.querySelector('[data-purchase-prev]').disabled=catalogPage===0;
        form.querySelector('.purchase-catalog-pager').hidden=false;
        form.querySelector('[data-purchase-search-status]').textContent=filtered.length?(first+1)+'–'+last+' de '+filtered.length:'Sin resultados';
    }
    function input(labelText,value,attributes,onChange){
        const label=node('label',labelText),control=node('input');Object.assign(control,attributes);control.value=value;control.addEventListener('input',()=>{onChange(control.value);persist();});control.addEventListener('invalid',()=>{const details=control.closest('details');if(details)details.open=true;});label.append(control);return label;
    }
    function renderCart(){
        cart.replaceChildren();
        for(const line of lines){
            const p=products.get(String(line.product_id)),row=node('article',undefined,'direct-cart-line purchase-cart-line');row.dataset.cartProduct=String(line.product_id);
            const heading=node('div'),lineTotal=node('span');lineTotal.dataset.purchaseLineTotal='';heading.append(node('strong',p.name),lineTotal);row.append(heading);
            const controls=node('div',undefined,'direct-quantity');
            const changeQuantity=delta=>{const current=scaled(line.quantity)||0n,next=current+delta;if(next<=0n){lines=lines.filter(l=>l!==line);expanded.delete(String(line.product_id));}else line.quantity=fixed(next);renderCart();};
            const minus=node('button','−');minus.type='button';minus.setAttribute('aria-label','Reducir '+p.name);minus.addEventListener('click',()=>changeQuantity(-100n));
            const quantity=input('',line.quantity,{type:'number',min:p.tracking_mode==='serial'?'1':'0.01',step:p.tracking_mode==='serial'?'1':'0.01',required:true,inputMode:p.tracking_mode==='serial'?'numeric':'decimal'},v=>line.quantity=v).querySelector('input');quantity.setAttribute('aria-label','Cantidad de '+p.name);
            const plus=node('button','+');plus.type='button';plus.setAttribute('aria-label','Aumentar '+p.name);plus.addEventListener('click',()=>changeQuantity(100n));
            const remove=node('button','×','direct-remove');remove.type='button';remove.setAttribute('aria-label','Quitar '+p.name);remove.addEventListener('click',()=>{lines=lines.filter(l=>l!==line);expanded.delete(String(line.product_id));renderCart();});controls.append(minus,quantity,plus,remove);row.append(controls);
            const details=node('details',undefined,'purchase-line-details'),summary=node('summary');summary.dataset.purchaseLineSummary='';details.append(summary);
            line.tracking=Array.isArray(line.tracking)?line.tracking:[];
            details.open=expanded.has(String(line.product_id))||(p.tracking_mode==='lot'&&!line.tracking[0]?.name)||(p.tracking_mode==='serial'&&!line.tracking.length);
            details.addEventListener('toggle',()=>{if(!details.isConnected)return;if(details.open)expanded.add(String(line.product_id));else expanded.delete(String(line.product_id));});
            const grid=node('div',undefined,'contact-form-grid purchase-line-fields');
            grid.append(input('Costo unitario ('+currency.value+')',line.unit_price,{type:'number',min:'0',step:'0.01',required:true,inputMode:'decimal'},v=>line.unit_price=v));
            const taxLabel=node('label','Impuesto'),tax=node('select');tax.append(new Option('Sin impuesto',''));
            for(const t of data.taxes)tax.append(new Option(t.name+' · '+t.rate+'%',String(t.id)));
            tax.value=String(line.tax_id||'');tax.addEventListener('change',()=>{line.tax_id=tax.value;persist();});taxLabel.append(tax);grid.append(taxLabel);details.append(grid);
            if(p.tracking_mode==='lot'){
                const track=line.tracking[0]||{name:'',quantity:line.quantity,expiration_date:''};line.tracking=[track];
                details.append(input('Lote recibido *',track.name,{type:'text',required:true,maxLength:100},v=>track.name=v));
            }
            if(p.tracking_mode==='serial'){
                const label=node('label','Series recibidas · una por línea *'),area=node('textarea');area.rows=3;area.required=true;area.value=line.tracking.map(t=>t.name).join('\n');
                area.addEventListener('input',()=>{const expiry=line.tracking[0]?.expiration_date||'';line.tracking=area.value.split(/\r?\n/).map(s=>s.trim()).filter(Boolean).map(name=>({name,quantity:'1.00',expiration_date:expiry}));persist();});area.addEventListener('invalid',()=>details.open=true);label.append(area);details.append(label);
            }
            if(p.tracking_mode!=='none'&&Number(p.expiration_enabled))details.append(input('Fecha de vencimiento',line.tracking[0]?.expiration_date||'',{type:'date'},v=>{if(!line.tracking.length)line.tracking=[{name:'',quantity:p.tracking_mode==='lot'?line.quantity:'1.00'}];for(const t of line.tracking)t.expiration_date=v;}));
            row.append(details);cart.append(row);
        }
        persist();
    }
    form.querySelector('[data-purchase-search]').addEventListener('input',()=>{catalogPage=0;renderCatalog();});
    form.querySelector('[data-purchase-search]').addEventListener('keydown',event=>{if(event.key==='Enter')event.preventDefault();});
    form.querySelector('[data-purchase-more]').addEventListener('click',()=>{catalogPage++;renderCatalog();});
    form.querySelector('[data-purchase-prev]').addEventListener('click',()=>{catalogPage=Math.max(0,catalogPage-1);renderCatalog();});
    form.addEventListener('change',persist);
    supplier.addEventListener('change',renderCatalog);
    form.querySelector('[data-purchase-edit-supplier]').addEventListener('click',()=>{document.getElementById('purchase-details').scrollIntoView({behavior:'smooth',block:'start'});(supplier.closest('label').querySelector('.searchable-select-input')||supplier).focus({preventScroll:true});});
    if('IntersectionObserver' in window)new IntersectionObserver(entries=>{cartVisible=entries[0].isIntersecting;shortcut.hidden=!lines.length||cartVisible;}).observe(document.getElementById('purchase-cart'));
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
