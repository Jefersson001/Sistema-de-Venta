(() => {
    'use strict';
    const root=document.querySelector('[data-demo-state]');if(!root)return;
    const progress=root.querySelector('[data-request-progress]'),toggle=progress?.querySelector('[data-progress-toggle]');
    if(toggle){
        progress.classList.add('progress-interactive');toggle.hidden=false;
        toggle.addEventListener('click',()=>{
            const expanded=toggle.getAttribute('aria-expanded')!=='true';
            toggle.setAttribute('aria-expanded',String(expanded));progress.classList.toggle('progress-expanded',expanded);
            toggle.querySelector('[data-progress-action]').textContent=expanded?'Ocultar':'Ver fases';
            if(expanded)showCurrentPhase();
        });
    }
    const showCurrentPhase=()=>{const bar=root.querySelector('.request-phases'),current=bar?.querySelector('[aria-current=step]');if(current&&bar.scrollWidth>bar.clientWidth){const item=current.getBoundingClientRect(),bounds=bar.getBoundingClientRect();bar.scrollLeft+=item.left-bounds.left-(bar.clientWidth-item.width)/2;}};
    let running=false,stopped=false,signature='';
    const refresh=async()=>{
        if(running||stopped||document.hidden)return;running=true;
        try{
            const response=await fetch(root.dataset.stateUrl,{credentials:'same-origin',headers:{Accept:'application/json'}});
            if(response.status===401){stopped=true;return;}if(!response.ok)return;
            const data=await response.json();const next=JSON.stringify(data);if(next===signature)return;signature=next;
            const phases=root.querySelector('.request-phases'),fragment=document.createDocumentFragment();
            for(const phase of data.phases){const li=document.createElement('li'),mark=document.createElement('span'),label=document.createElement('strong');li.className=phase.current?'phase-current':phase.recorded?'phase-recorded':'';if(phase.current)li.setAttribute('aria-current','step');mark.textContent=phase.recorded?'✓':'·';mark.setAttribute('aria-hidden','true');label.textContent=phase.label;li.append(mark,label);fragment.append(li);}
            phases.replaceChildren(fragment);phases.style.setProperty('--request-phase-count',data.phases.length);
            const currentIndex=data.phases.findIndex(phase=>phase.current);
            if(progress&&currentIndex>=0){progress.querySelector('[data-phase-label]').textContent=data.phases[currentIndex].label;progress.querySelector('[data-phase-position]').textContent=(currentIndex+1)+' / '+data.phases.length;}
            showCurrentPhase();
            const access=document.querySelector('[data-demo-access]');if(access){access.hidden=!data.access;
                if(!data.access)access.replaceChildren();
                else if(!access.querySelector('[data-system-access]')){const link=document.createElement('a');link.className='site-button';link.dataset.systemAccess='';link.href=access.dataset.accessUrl;link.textContent='Acceder al sistema';access.append(link);}
            }
            const firstAccess=document.querySelector('[data-demo-first-access]');if(firstAccess){firstAccess.hidden=!data.access;if(!data.access)firstAccess.open=false;}
            document.querySelectorAll('[data-license-status]').forEach(label=>{if(data.license_label)label.textContent=data.license_label;});
            const demoTime=document.querySelector('[data-demo-time]');if(demoTime){
                demoTime.hidden=!data.demo_time?.visible;
                if(data.demo_time){const time=data.demo_time;demoTime.querySelector('[data-demo-time-label]').textContent=time.label;
                    demoTime.querySelector('[data-demo-time-end]').textContent=time.ends_on?'Vence: '+time.ends_on.split('-').reverse().join('/'):'';
                    demoTime.querySelector('[data-demo-renewal]').hidden=!time.can_request||time.requested;
                    demoTime.querySelector('[data-demo-renewal-sent]').hidden=!time.requested;
                }
            }
            const notice=document.querySelector('[data-demo-next-step]');if(notice&&data.next_step){
                notice.querySelector('[data-next-title]').textContent=data.next_step.title;
                notice.querySelector('[data-next-message]').textContent=data.next_step.message;
                const link=notice.querySelector('[data-next-link]');link.hidden=!data.next_step.href;link.textContent=data.next_step.label;link.href=data.next_step.href||'#';
            }
            if(root.dataset.side==='admin'){
                const form=root.querySelector('.admin-request-form'),version=form?.querySelector('[name=version]');
                if(version&&Number(version.value)!==data.version&&!root.querySelector('[data-state-conflict]')){
                    const warning=document.createElement('p'),link=document.createElement('a');warning.className='admin-conflict-notice';warning.dataset.stateConflict='';warning.setAttribute('role','status');warning.append('Esta solicitud cambió en otra sesión. Tus textos se conservan. ');link.href=location.href;link.textContent='Recargar ficha';warning.append(link);root.prepend(warning);form.querySelectorAll('button[type=submit],[data-reject-open]').forEach(button=>button.disabled=true);
                }
            }
        }catch{}finally{running=false;}
    };
    showCurrentPhase();document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});setInterval(refresh,8000);refresh();
})();
