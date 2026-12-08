(() => {
    'use strict';
    const form=document.querySelector('[data-labels-form]');if(!form)return;
    const inputs=[...form.querySelectorAll('[data-labels-qty]')],total=form.querySelector('[data-labels-total]'),print=form.querySelector('[data-labels-print]');
    function update(){
        let labels=0,missing=0;for(const input of inputs){const n=Math.max(0,parseInt(input.value,10)||0);labels+=n;if(n&&input.dataset.hasCode!=='1')missing++;}
        total.textContent=labels?labels+' '+(labels===1?'etiqueta':'etiquetas')+(missing?' · '+missing+' '+(missing===1?'producto marcado no tiene':'productos marcados no tienen')+' código: genéralo antes de imprimir.':''):'Indica la cantidad de etiquetas en los productos que quieras imprimir.';
        print.disabled=!labels;
    }
    form.addEventListener('input',update);
    form.querySelector('[data-labels-fill]').addEventListener('click',()=>{for(const input of inputs)if(!input.value||input.value==='0')input.value='1';update();});
    form.querySelector('[data-labels-clear]').addEventListener('click',()=>{for(const input of inputs)input.value='';update();});
    // Generating codes keeps the marked quantities and options.
    const generate=document.getElementById('labels-generate-form');
    generate?.addEventListener('submit',()=>{
        generate.querySelectorAll('[data-copied]').forEach(el=>el.remove());
        const copy=(name,value)=>{const input=document.createElement('input');input.type='hidden';input.name=name;input.value=value;input.dataset.copied='';generate.append(input);};
        for(const input of inputs)if(parseInt(input.value,10)>0)copy(input.name,input.value);
        copy('format',form.elements.format.value);if(form.elements.price.checked)copy('price','1');
    });
    update();
})();
