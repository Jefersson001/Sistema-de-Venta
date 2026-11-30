(() => {
    'use strict';
    const filterPanel=document.querySelector('[data-admin-filters]');
    if(filterPanel){const mobile=matchMedia('(max-width:720px)');const adapt=()=>{filterPanel.open=!mobile.matches||Number(filterPanel.dataset.active)>0;};mobile.addEventListener('change',adapt);adapt();}
    document.querySelector('[data-mail-test]')?.addEventListener('submit',async event=>{
        event.preventDefault();const form=event.currentTarget,button=form.querySelector('button[type=submit]'),result=form.querySelector('[data-mail-test-result]');
        const config=document.querySelector('form[data-unsaved-form]');
        if(config&&[...config.elements].some(field=>field.type!=='hidden'&&field.name&&(field.type==='checkbox'?field.checked!==field.defaultChecked:field.tagName==='SELECT'?[...field.options].some(option=>option.selected!==option.defaultSelected):field.value!==field.defaultValue))){result.hidden=false;result.className='form-errors';result.textContent='Guarda los cambios de configuración antes de probar.';return;}
        button.disabled=true;result.hidden=false;result.className='';result.textContent='Probando conexión y envío…';
        try{const response=await fetch(form.action,{method:'POST',credentials:'same-origin',body:new FormData(form),headers:{Accept:'application/json'}}),data=await response.json();result.className=response.ok?'form-success':'form-errors';result.textContent=data.message||data.error||'No se pudo completar la prueba.';}
        catch{result.className='form-errors';result.textContent='No pudimos conectar con el portal. Inténtalo nuevamente.';}finally{button.disabled=false;}
    });
    const profile=document.querySelector('[data-profile-dialog]'),profileTrigger=document.querySelector('[data-profile-open]');
    if(profile&&profileTrigger){
        const open=()=>{profile.showModal();document.body.style.overflow='hidden';};
        profileTrigger.addEventListener('click',open);
        profile.querySelectorAll('[data-profile-close]').forEach(button=>button.addEventListener('click',()=>profile.close()));
        profile.addEventListener('close',()=>{profile.querySelector('form').reset();document.body.style.overflow='';profileTrigger.focus({preventScroll:true});});
        if(profile.dataset.reopen==='true')open();
    }
    const reject=document.querySelector('[data-reject-dialog]'),rejectTrigger=document.querySelector('[data-reject-open]');
    if(reject&&rejectTrigger){
        const reason=reject.querySelector('[data-rejection-reason]');
        const open=()=>{reason.disabled=false;reason.required=true;reject.showModal();document.body.style.overflow='hidden';};
        rejectTrigger.addEventListener('click',open);reject.querySelectorAll('[data-reject-close]').forEach(button=>button.addEventListener('click',()=>reject.close()));
        reject.addEventListener('close',()=>{reason.disabled=true;reason.required=false;reason.value='';document.body.style.overflow='';rejectTrigger.focus({preventScroll:true});});
        if(reject.dataset.reopen==='true')open();
    }
    const guarded=[...document.querySelectorAll('[data-unsaved-form]')];let submitting=false;
    const snapshot=form=>JSON.stringify([...form.querySelectorAll('input:not([type=hidden]),textarea,select')].filter(field=>field.name).map(field=>[field.name,field.type==='checkbox'?field.checked:field.value]));
    const originals=new Map(guarded.map(form=>[form,snapshot(form)]));
    guarded.forEach(form=>form.addEventListener('submit',()=>{submitting=true;}));
    window.addEventListener('beforeunload',event=>{if(!submitting&&guarded.some(form=>snapshot(form)!==originals.get(form))){event.preventDefault();event.returnValue='';}});
    const userMenu=document.querySelector('.workspace-user-menu');
    const passwordDialog=document.querySelector('[data-password-dialog]'),passwordTrigger=document.querySelector('[data-password-open]');
    if(passwordDialog&&passwordTrigger){
        let previousOverflow='';
        const openPassword=()=>{if(passwordDialog.open)return;previousOverflow=document.body.style.overflow;passwordDialog.showModal();document.body.style.overflow='hidden';};
        passwordTrigger.addEventListener('click',openPassword);
        passwordDialog.querySelectorAll('[data-password-close]').forEach(button=>button.addEventListener('click',()=>passwordDialog.close()));
        passwordDialog.addEventListener('close',()=>{document.body.style.overflow=previousOverflow;passwordDialog.querySelector('form').reset();passwordTrigger.focus({preventScroll:true});});
        if(passwordDialog.dataset.reopen==='true')openPassword();
    }
    if(userMenu){
        document.addEventListener('click',event=>{if(!userMenu.contains(event.target))userMenu.open=false;});
        document.addEventListener('keydown',event=>{if(event.key==='Escape'&&userMenu.open){userMenu.open=false;userMenu.querySelector('summary').focus();}});
    }
    document.querySelector('[data-status-filter]')?.addEventListener('change',event=>event.target.form.requestSubmit());
    document.querySelectorAll('[data-request-row]').forEach(row=>row.addEventListener('click',event=>{
        if(!event.target.closest('a,button,input')&&!window.getSelection()?.toString())location.href=row.dataset.requestRow;
    }));
    const requestTabs=[...document.querySelectorAll('[data-request-tab]')],requestPanels=[...document.querySelectorAll('[data-request-panel]')];
    if(requestTabs.length){
        requestTabs[0].parentElement.setAttribute('role','tablist');
        const selectTab=tab=>{
            requestTabs.forEach(link=>{const selected=link===tab;link.setAttribute('aria-selected',String(selected));link.tabIndex=selected?0:-1;if(selected)link.setAttribute('aria-current','page');else link.removeAttribute('aria-current');});
            requestPanels.forEach(panel=>panel.hidden=panel.dataset.requestPanel!==tab.dataset.requestTab);
            tab.closest('.request-detail')?.classList.toggle('chat-focused',tab.dataset.requestTab==='seguimiento');
            tab.closest('.request-detail')?.classList.toggle('preparation-focused',['preparacion','configuracion'].includes(tab.dataset.requestTab));
            const activeTab=document.querySelector('input[name="active_tab"]');if(activeTab)activeTab.value=tab.dataset.requestTab;
            const tabBar=tab.parentElement;if(tabBar.scrollWidth>tabBar.clientWidth){const item=tab.getBoundingClientRect(),bar=tabBar.getBoundingClientRect();tabBar.scrollLeft+=item.left-bar.left-(tabBar.clientWidth-item.width)/2;}
        };
        requestTabs.forEach((tab,index)=>{
            tab.id='request-tab-link-'+tab.dataset.requestTab;tab.setAttribute('role','tab');tab.setAttribute('aria-controls','request-tab-'+tab.dataset.requestTab);
            tab.addEventListener('click',event=>{event.preventDefault();selectTab(tab);history.replaceState(null,'',tab.href);});
            tab.addEventListener('keydown',event=>{let next;if(event.key==='ArrowRight')next=(index+1)%requestTabs.length;else if(event.key==='ArrowLeft')next=(index+requestTabs.length-1)%requestTabs.length;else if(event.key==='Home')next=0;else if(event.key==='End')next=requestTabs.length-1;else return;event.preventDefault();requestTabs[next].click();requestTabs[next].focus();});
        });
        requestPanels.forEach(panel=>{panel.setAttribute('role','tabpanel');panel.setAttribute('aria-labelledby','request-tab-link-'+panel.dataset.requestPanel);panel.tabIndex=0;});
        selectTab(requestTabs.find(tab=>tab.hasAttribute('aria-current'))||requestTabs[0]);
    }
    document.querySelectorAll('a[href="#seguimiento"]').forEach(link=>link.addEventListener('click',()=>{
        const followUp=document.querySelector('#seguimiento');if(followUp)followUp.open=true;
    }));
    document.querySelectorAll('.community-navigation nav a,.community-mobile-nav a').forEach(link=>link.addEventListener('click',()=>{
        link.closest('nav').querySelectorAll('[aria-current]').forEach(item=>item.removeAttribute('aria-current'));
        link.setAttribute('aria-current','page');
    }));
})();
document.querySelectorAll('[data-demo-secret]').forEach(button=>button.addEventListener('click',()=>{
    const input=document.getElementById(button.dataset.demoSecret);if(!input)return;
    const visible=input.type==='password';input.type=visible?'text':'password';button.setAttribute('aria-pressed',String(visible));button.textContent=visible?'Ocultar contraseña':'Mostrar contraseña';
}));
document.querySelectorAll('[data-demo-copy]').forEach(button=>button.addEventListener('click',async()=>{
    const input=document.getElementById(button.dataset.demoCopy);if(!input)return;
    const status=button.closest('[data-demo-first-access]')?.querySelector('[data-demo-copy-status]');
    try{if(navigator.clipboard?.writeText)await navigator.clipboard.writeText(input.value);else{input.focus();input.select();if(!document.execCommand('copy'))throw Error('copy');}if(status)status.textContent='Copiado.';}
    catch{if(status)status.textContent='No se pudo copiar. Selecciona el dato y cópialo manualmente.';}
}));
