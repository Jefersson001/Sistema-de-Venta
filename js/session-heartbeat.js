// Avisa cada minuto que la página sigue abierta, para que la sesión única no se libere
// mientras el usuario la usa. No cuenta como actividad: la inactividad de 30 minutos sigue vigente.
(()=>{
    const script=document.currentScript;const url=script?.dataset.url;if(!url)return;
    let stopped=false;
    const beat=()=>{if(stopped)return;fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store'}).then(r=>{if(r.status===401)stopped=true;}).catch(()=>{});};
    setInterval(beat,60000);
    document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')beat();});
})();
