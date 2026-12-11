// Traslado interno: muestra solo las ubicaciones de la empresa de destino elegida.
(()=>{
    const company=document.querySelector('[data-intercompany-company]');const location=document.querySelector('[data-intercompany-location]');
    if(!company||!location)return;
    const filter=()=>{
        for(const option of location.options){
            if(!option.dataset.company)continue;
            const visible=option.dataset.company===company.value;option.hidden=!visible;option.disabled=!visible;
        }
        if(location.selectedOptions[0]?.disabled)location.value='';
    };
    company.addEventListener('change',filter);filter();
})();
