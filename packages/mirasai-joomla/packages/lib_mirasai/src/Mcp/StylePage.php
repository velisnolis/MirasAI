<?php
declare(strict_types=1);

namespace Mirasai\Library\Mcp;

final class StylePage
{
    public static function render(array $data): void
    {
        $nonce = bin2hex(random_bytes(16));
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; worker-src blob:; frame-src 'self' blob:; connect-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        ?>
<!doctype html>
<html lang="ca"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Revisió de colors · MirasAI</title>
<style>
body{font:17px/1.5 system-ui;color:#172731;background:#f5f6f7;max-width:1060px;margin:5vh auto;padding:0 4vw}
h1{font-size:clamp(24px,4vw,36px)}section{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,360px),1fr));gap:20px}
iframe{width:100%;height:330px;background:white;border:1px solid #ccd3d7;border-radius:6px}
button{background:#124a56;color:white;border:0;border-radius:5px;padding:12px 20px;font:inherit;cursor:pointer}
pre{white-space:pre-wrap;overflow-wrap:anywhere}button:disabled{opacity:.5}[hidden]{display:none}
</style>
<main><strong>MirasAI · YOOtheme</strong><h1>Revisió dels colors globals</h1>
<p>El canvi afecta tot el web. La mostra compara components de YOOtheme amb les mateixes fonts d’estil.</p>
<pre id="diff"></pre><section><div>Abans<iframe sandbox title="Abans"></iframe></div>
<div>Proposta<iframe sandbox title="Proposta"></iframe></div></section>
<p id="status" role="status">Compilant els estils al navegador…</p>
<button hidden></button></main>
<script nonce="<?= $nonce ?>">
const data = <?= json_encode($data,JSON_HEX_TAG|JSON_THROW_ON_ERROR) ?>;
const {proposal:p,sources:s,action,token}=data;
const statusLine=document.querySelector('#status'), button=document.querySelector('button');
const digest=async bytes=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),b=>b.toString(16).padStart(2,'0')).join('');
document.querySelector('#diff').textContent='Autor #'+p.author+' · '+p.created_at+'\n'+
    Object.keys(p.after).map(k=>k+'   '+(p.before[k]??'heretat')+' → '+(p.after[k]??'heretat')).join('\n');

async function compile(url,patch) {
    const worker=new Worker(url);
    let timer;
    const call=(id,cmd,data)=>new Promise((resolve,reject)=>{
        worker.onerror=()=>reject(Error('No s’ha pogut executar el compilador.'));
        worker.onmessage=({data:r})=>{
            if(r.id===id) r.error ? reject(Error(String(r.error))) : resolve(r.result);
        };
        worker.postMessage([id,{cmd,data}]);
    });
    try {
        const vars={...s.overrides.less};
        if(s.overrides.internal_style) vars['@internal-style']=s.overrides.internal_style;
        for(const [key,value] of Object.entries(patch)) {
            if(value===null) delete vars[key]; else vars[key]=value;
        }
        const style={filename:s.filename,filepath:s.filepath,imports:s.imports,vars:{...s.vars}};
        return await Promise.race([new Promise((_,reject)=>{timer=setTimeout(()=>reject(Error('Temps exhaurit.')),45000)}),
            (async()=>{
                const raw=await call(1,'css',{style,vars,input:s.overrides.custom_less});
                if(raw.errors?.length || !raw.css) throw Error(String(raw.errors?.[0]||'Error LESS'));
                const out=await call(2,'minify',{style:{desturl:s.desturl},css:raw.css});
                if(!out.css || !out.rtl || out.errors?.length) throw Error('CSS incomplet.');
                return out;
            })()]);
    } finally {clearTimeout(timer);worker.terminate()}
}

async function start(){
    if(!s){
        document.querySelector('section').hidden=true;
        statusLine.textContent=p.state==='published'?'Publicada per #'+p.reviewer+' · '+p.finished_at:'Comprova l’estat de la publicació amb l’administrador.';
        return;
    }
    const res=await fetch('/'+s.worker,{redirect:'error',cache:'no-store'});
    const bytes=await res.arrayBuffer();
    if(!res.ok || await digest(bytes)!==s.sha256) throw Error('El compilador ha canviat.');
    const url=URL.createObjectURL(new Blob([bytes],{type:'text/javascript'}));
    let before,after;
    try {
        before=await compile(url,{});
        after=await compile(url,p.after);
    } finally {URL.revokeObjectURL(url)}
    if(before.css===after.css && before.rtl===after.rtl) throw Error('La proposta no modifica el CSS.');
    const frames=document.querySelectorAll('iframe');
    [before,after].forEach(({css},i)=>{
        frames[i].srcdoc='<meta http-equiv="Content-Security-Policy" content="default-src &apos;none&apos;;style-src &apos;unsafe-inline&apos;"><style>'+
            css.replace(/<\/style/gi,'<\\/style')+'</style><div class="uk-padding"><h2>Títol de mostra</h2><p>Text i <a>enllaç</a></p>'+
            '<button class="uk-button uk-button-primary">Acció principal</button> <button class="uk-button uk-button-secondary">Secundària</button></div>'+
            '<div class="uk-section-primary uk-padding-small">Fons principal</div>';
    });
    if(!action){statusLine.textContent=p.state==='submitted'?'Enviada a revisió.':'Només previsualització.';return}
    const body={action,token,confirm:true};
    for(const [dir,css] of [['ltr',after.css],['rtl',after.rtl]]) {
        body[dir]=action==='publish'?css:await digest(new TextEncoder().encode(css));
    }
    statusLine.textContent=action==='publish'?'Revisa la mostra abans de publicar.':'La publicació requereix l’aprovació d’un administrador.';
    button.textContent=action==='publish'?'Aprova i publica al web':'Confirma i envia a revisió';
    button.hidden=false;
    button.onclick=async()=>{
        button.disabled=true;
        try {
            const response=await fetch(location.href,{method:'POST',redirect:'error',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});
            const result=await response.json();
            if(!response.ok || !['published','submitted'].includes(result.state)) throw Error(result.code||'Resposta inesperada');
            button.hidden=true;
            statusLine.textContent=result.maxcache?.state==='failed'?'Canvi publicat, però els visitants encara poden veure els colors antics: cal buidar MAx Cache des de l’administrador de Joomla.':
                result.state==='published'?'Canvi publicat.':'Proposta enviada. L’administrador la trobarà al panell de MirasAI.';
        } catch(e){statusLine.textContent='Comprova l’historial abans de tornar-ho a provar. '+e.message}
    };
}
start().catch(e=>{statusLine.textContent='No s’ha pogut previsualitzar. '+e.message});
</script></html>
        <?php
    }
}
