(() => {
    'use strict';
    const form=document.querySelector('[data-tutorial-form]');if(!form)return;
    const source=form.querySelector('[data-tutorial-source]');
    const update=()=>{if(!source)return;const file=source.value==='upload';form.querySelector('[data-tutorial-upload]').hidden=!file;form.querySelector('[data-tutorial-link]').hidden=file;form.querySelector('[name=video_file]').disabled=!file;form.querySelector('[name=link_url]').disabled=file;form.querySelector('[name=link_url]').required=!file;};
    source?.addEventListener('change',update);update();
    form.addEventListener('submit',event=>{const file=form.querySelector('[name=video_file]')?.files[0],status=form.querySelector('[data-tutorial-upload-status]');if(source?.value==='upload'&&file&&file.size>10*1024*1024){event.preventDefault();status.textContent='El archivo supera 10 MB. Utiliza YouTube o Vimeo para videos más grandes.';return;}form.querySelector('[data-tutorial-save]').disabled=true;status.textContent=file&&source?.value==='upload'?'Subiendo el video. Espera a que termine la carga…':'Guardando…';});
})();
