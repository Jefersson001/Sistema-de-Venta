(() => {
    'use strict';
    const root=document.querySelector('[data-message-notifications]');if(!root)return;
    const toggle=root.querySelector('summary'),count=root.querySelector('[data-notification-count]'),summary=root.querySelector('[data-notification-summary]'),list=root.querySelector('[data-notification-items]'),userMenu=document.querySelector('.workspace-user-menu');
    let busy=false,stopped=false,last='';
    const refresh=async()=>{
        if(busy||stopped||document.hidden)return;busy=true;
        try{
            const response=await fetch(root.dataset.url,{credentials:'same-origin',headers:{Accept:'application/json'}});
            if(response.status===401){stopped=true;count.hidden=true;list.replaceChildren();throw Error('Inicia sesión de nuevo para consultar los mensajes.');}
            if(!response.ok)throw Error('No pudimos actualizar los mensajes.');
            const data=await response.json();count.hidden=data.total===0;count.textContent=data.total>99?'99+':String(data.total);
            toggle.setAttribute('aria-label',data.total?data.total+' notificaciones sin leer':'Notificaciones: no hay avisos sin leer');
            summary.textContent=data.total===0?'Todo al día':data.total+' sin leer';
            const signature=JSON.stringify(data.items);if(signature!==last){
                last=signature;const fragment=document.createDocumentFragment();
                for(const item of data.items){
                    const link=document.createElement('a'),name=document.createElement('strong'),reference=document.createElement('span'),preview=document.createElement('p'),badge=document.createElement('span');
                    const url=new URL(root.dataset.destination,location.href);url.searchParams.set('request',item.request_id);url.searchParams.set('tab','seguimiento');link.href=url.href;link.className='notification-item';
                    if(item.kind==='approved'||item.kind==='rejected')link.classList.add('notification-'+item.kind);
                    name.textContent=item.name;reference.textContent='Solicitud #'+item.request_id;preview.textContent=item.preview;badge.textContent=item.count;badge.className='notification-item-count';
                    link.append(name,reference,preview,badge);fragment.append(link);
                }
                if(!data.items.length){const empty=document.createElement('p');empty.className='notification-empty';empty.textContent='No tienes notificaciones pendientes de leer.';fragment.append(empty);}
                list.replaceChildren(fragment);
            }
        }catch(e){summary.textContent='Sin actualizar';if(!list.querySelector('a')){const error=document.createElement('p');error.className='notification-empty';error.textContent=e.message;list.replaceChildren(error);}}
        finally{busy=false;}
    };
    root.addEventListener('toggle',()=>{if(root.open){if(userMenu)userMenu.open=false;refresh();}});
    userMenu?.addEventListener('toggle',()=>{if(userMenu.open)root.open=false;});
    document.addEventListener('click',event=>{if(!root.contains(event.target))root.open=false;});
    document.addEventListener('keydown',event=>{if(event.key==='Escape'&&root.open){root.open=false;toggle.focus();}});
    document.addEventListener('commercial-chat-read',refresh);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
    setInterval(refresh,10000);refresh();
    const mail=document.querySelector('[data-mail-notifications]');
    if(mail){
        const count=mail.querySelector('[data-mail-count]'),summary=mail.querySelector('[data-mail-summary]'),items=mail.querySelector('[data-mail-items]'),retry=mail.querySelector('[data-mail-retry]'),feedback=mail.querySelector('[data-mail-feedback]');let running=false,expired=false,signature='';
        const updateMail=async(resend=false)=>{
            if(running||expired||(!resend&&document.hidden))return;running=true;
            if(resend){retry.disabled=true;feedback.textContent='Reintentando entrega…';}
            try{
                const options={credentials:'same-origin',headers:{Accept:'application/json'}};
                if(resend){options.method='POST';options.body=new URLSearchParams({action:'retry',csrf:mail.dataset.csrf});}
                const response=await fetch(mail.dataset.url,options),data=await response.json();
                if(!response.ok){if(response.status===401){expired=true;count.hidden=true;items.replaceChildren();}throw Error(data.error||'No pudimos actualizar los correos.');}
                count.hidden=data.pending===0;count.textContent=data.pending>99?'99+':String(data.pending);summary.textContent=data.pending+' pendientes · '+data.failed+' con fallos';
                mail.querySelector('summary').setAttribute('aria-label','Entrega de correos: '+data.pending+' pendientes, '+data.failed+' requieren revisión');
                retry.disabled=!data.enabled||data.pending===0;
                if(resend)feedback.textContent=data.pending?'Intento realizado. Los correos restantes siguen pendientes.':'No quedan correos pendientes.';
                else if(!data.enabled)feedback.textContent='Activa una configuración de correo para enviar.';
                else if(feedback.textContent==='Activa una configuración de correo para enviar.')feedback.textContent='';
                const next=JSON.stringify(data.items);
                if(next!==signature){signature=next;const fragment=document.createDocumentFragment();
                    for(const item of data.items){const article=document.createElement('article'),title=document.createElement('strong'),recipient=document.createElement('span'),status=document.createElement('span'),date=document.createElement('time');article.className='mail-delivery-item';title.textContent=item.subject;recipient.textContent=item.recipient;status.className='mail-delivery-status status-'+item.status;status.textContent={sent:'Enviado',pending:'Pendiente',failed:'Requiere revisión'}[item.status];date.textContent=new Date((item.sent_at||item.created_at).replace(' ','T')+'-04:00').toLocaleString('es-VE',{timeZone:'America/Caracas',day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'});article.append(title,recipient,status,date);if(item.last_error){const note=document.createElement('p');note.textContent=item.last_error;article.append(note);}fragment.append(article);}
                    if(!data.items.length){const empty=document.createElement('p');empty.className='notification-empty';empty.textContent='Todavía no hay correos para mostrar.';fragment.append(empty);}items.replaceChildren(fragment);
                }
            }catch(e){summary.textContent='Sin actualizar';feedback.textContent=e.message;retry.disabled=true;}finally{running=false;}
        };
        mail.addEventListener('toggle',()=>{if(mail.open){root.open=false;if(userMenu)userMenu.open=false;updateMail();}});
        root.addEventListener('toggle',()=>{if(root.open)mail.open=false;});userMenu?.addEventListener('toggle',()=>{if(userMenu.open)mail.open=false;});
        document.addEventListener('click',event=>{if(!mail.contains(event.target))mail.open=false;});
        document.addEventListener('keydown',event=>{if(event.key==='Escape'&&mail.open){mail.open=false;mail.querySelector('summary').focus();}});
        document.addEventListener('visibilitychange',()=>{if(!document.hidden)updateMail();});
        retry.addEventListener('click',()=>updateMail(true));setInterval(updateMail,30000);updateMail();
    }
})();
