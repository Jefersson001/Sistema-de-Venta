(() => {
    'use strict';
    const panels=[...document.querySelectorAll('[data-customer-receivables]')];
    const money=(value,currency)=>{const [whole,fraction='']=String(value).split('.');return whole.replace(/\B(?=(\d{3})+(?!\d))/g,'.')+','+fraction.padEnd(2,'0').slice(0,2)+' '+currency;};
    function render(panel,data){
        panel.querySelector('[data-receivables-invoices]').replaceChildren();
        if(!data){panel.hidden=true;return;}
        panel.hidden=Number(data.debt)<=0;if(panel.hidden)return;
        panel.querySelector('[data-receivables-title]').textContent='Este cliente tiene saldo por cobrar';
        panel.querySelector('[data-receivables-total]').textContent=money(data.debt,data.currency)+(Number(data.overdue)>0?' · Vencido: '+money(data.overdue,data.currency):'');
        panel.querySelector('[data-receivables-count]').textContent='Facturas por cobrar ('+data.invoice_count+')';
        panel.querySelector('[data-receivables-details]').hidden=false;
        for(const invoice of data.invoices||[]){const item=document.createElement('li'),link=document.createElement('a'),amount=document.createElement('span');link.textContent=invoice.name;link.href=invoice.url;link.target='_blank';link.rel='noopener';amount.textContent=money(invoice.balance,invoice.currency);if(invoice.due_date){const date=document.createElement('small');date.textContent=(invoice.overdue?'Vencida: ':'Vence: ')+invoice.due_date;amount.append(date);}item.append(link,amount);panel.querySelector('ul').append(item);}
        const notes=['Los abonos sin confirmar todavía forman parte de la deuda.'];if(data.restricted_count)notes.push(data.restricted_count+' facturas requieren permiso de Contabilidad para ver su detalle.');if(data.more_count)notes.push('Se muestran las primeras 50 facturas autorizadas.');panel.querySelector('[data-receivables-help]').textContent=notes.join(' ');
    }
    function loading(panel,text){panel.hidden=false;panel.querySelector('[data-receivables-title]').textContent=text;panel.querySelector('[data-receivables-total]').textContent='';panel.querySelector('[data-receivables-details]').hidden=true;}
    for(const panel of panels){
        const direct=panel.hasAttribute('data-receivables-direct'),form=direct?panel.closest('form'):document.querySelector('[data-quotation-form]'),select=form?.querySelector('[name=customer_id]');if(!select)continue;
        if(direct){form.addEventListener('customer-debt-updated',event=>render(panel,event.detail));select.addEventListener('change',()=>{panel.querySelector('details').open=false;if(select.value)loading(panel,'Consultando saldo del cliente…');else render(panel,null);});if(form.customerDebtData)render(panel,form.customerDebtData);continue;}
        let generation=0,controller;
        async function refresh(){const token=++generation;controller?.abort();panel.querySelector('details').open=false;if(!select.value){render(panel,null);return;}loading(panel,'Consultando saldo del cliente…');controller=new AbortController();const url=new URL(panel.dataset.receivablesEndpoint,location.href);url.searchParams.set('customer_id',select.value);
            try{const response=await fetch(url,{signal:controller.signal,headers:{Accept:'application/json','X-Nexo-Company-Scope':window.nexoCompanyScope||''}});if(!response.ok)throw Error();const data=await response.json();if(token===generation)render(panel,data);}catch(error){if(token===generation&&error.name!=='AbortError')loading(panel,'No se pudo consultar el saldo. Revisa la empresa activa y vuelve a seleccionar el cliente.');}
        }select.addEventListener('change',refresh);refresh();
    }
    window.KontaCustomerDebt={confirm(form,data){if(Number(data.debt)<=0)return Promise.resolve(true);const dialog=document.querySelector('[data-customer-debt-dialog]');if(!dialog)return Promise.resolve(false);const customer=form.elements.customer_id.selectedOptions[0]?.textContent||'El cliente';dialog.querySelector('[data-customer-debt-description]').textContent=customer+' tiene '+money(data.debt,data.currency)+' por cobrar en '+data.invoice_count+' factura(s).';
        return new Promise(resolve=>{let accepted=false;const yes=()=>{accepted=true;dialog.close();},no=()=>dialog.close();dialog.querySelector('[data-debt-continue]').addEventListener('click',yes);dialog.querySelector('[data-debt-cancel]').addEventListener('click',no);dialog.addEventListener('close',()=>{dialog.querySelector('[data-debt-continue]').removeEventListener('click',yes);dialog.querySelector('[data-debt-cancel]').removeEventListener('click',no);resolve(accepted);},{once:true});dialog.showModal();});
    }};
})();
