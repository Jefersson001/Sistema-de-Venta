(() => {
    'use strict';
    const owner=document.querySelector('[name=configured_by]');
    if(owner){
        const applyOwner=()=>{const form=owner.closest('form'),manual=form.querySelector('[name=mode][value=manual]'),guided=form.querySelector('[name=mode][value=guided]');if(owner.value==='client'&&guided)guided.checked=true;if(manual)manual.disabled=owner.disabled||owner.value==='client';};
        owner.addEventListener('change',applyOwner);applyOwner();
    }
    document.querySelector('[data-setup-step-picker]')?.addEventListener('change',event=>{location.href=event.target.value;});
    document.querySelectorAll('[data-setup-lines]').forEach(section => {
        let counter=section.querySelectorAll('.setup-line').length;
        section.querySelector('[data-setup-add]')?.addEventListener('click',()=>{
            const list=section.querySelector('[data-setup-rows]');
            if(list.children.length>=30)return;
            const fragment=section.querySelector('template').content.cloneNode(true);
            fragment.querySelectorAll('[data-field]').forEach(input=>input.name=section.dataset.setupLines+'['+counter+']['+input.dataset.field+']');
            counter++;list.append(fragment);list.lastElementChild.querySelector('input')?.focus();
        });
        section.addEventListener('click',event=>{const remove=event.target.closest('[data-setup-remove]');if(remove)remove.closest('.setup-line').remove();});
    });
    // Reindex before sending after removals: PHP receives a proper list.
    document.querySelectorAll('.setup-step-form').forEach(form=>form.addEventListener('submit',()=>{
        form.querySelectorAll('[data-setup-lines]').forEach(section=>{
            section.querySelectorAll('.setup-line').forEach((row,index)=>row.querySelectorAll('[data-field]').forEach(input=>input.name=section.dataset.setupLines+'['+index+']['+input.dataset.field+']'));
        });
    }));
})();
