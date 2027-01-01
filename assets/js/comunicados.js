(() => {
    const {el,stamp,add,card}=window.avisoUI;
    const form=el('compose'), f=form.elements;
    const url='api/master.php?op=panel&action=comunicados';
    let csrf, draft, offset=0, running=false;
    function status(text,error=false) {
        el('status').textContent=text;
        el('status').classList.toggle('error',error);
        if(text) el('status').focus();
    }
    async function request(query='',payload=null, endpoint=url) {
        const response=await fetch(endpoint+query,{cache:'no-store',method:payload?'POST':'GET',
            headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:payload?JSON.stringify(payload):undefined});
        if(response.status===401) location.replace('master.html');
        const result=await response.json();
        if(!result.success) throw new Error(result.message || 'Recarregue a página.');
        return result;
    }
    const run=fn=>async event=>{
        event?.preventDefault();
        if(running) return;
        running=true;
        el('workspace').inert=true;
        status('');
        try { await fn(); }
        catch(e) { status(e.message || 'Falha na conexão. Confira o histórico.',true); }
        finally { running=false;el('workspace').inert=false; }
    };
    function audienceFields() {
        f.plano.disabled=f.perfil.disabled=!!f.usuario.value;
        if(f.usuario.value) f.plano.value=f.perfil.value='';
    }
    f.usuario.onchange=audienceFields;
    function clearPerson() {
        f.usuario.length=1;
        el('person').hidden=true;
        audienceFields();
    }
    f.empresa.onchange=run(async()=>{
        clearPerson();
        if(!f.empresa.value) return;
        try {
            const result=await request('&empresa='+encodeURIComponent(f.empresa.value));
            for(const u of result.usuarios) f.usuario.add(new Option(u.nome+' · '+u.login,u.id));
            el('person').hidden=false;
        } catch(e) { f.empresa.value='';throw e; }
    });
    f.categoria.onchange=()=>{
        f.evento.required=f.categoria.value==='Evento';
        el('when').hidden=!['Evento','Manutenção'].includes(f.categoria.value);
        if(el('when').hidden) f.evento.value='';
    };
    function edit() {
        draft=null;
        form.hidden=false;
        el('preview').hidden=true;
    }
    el('edit').onclick=edit;
    form.onsubmit=run(async()=>{
        const payload=Object.fromEntries(new FormData(form));
        payload.prioridade=Number(payload.prioridade);
        payload.dias=Number(payload.dias);
        payload.evento=payload.evento?Math.floor(new Date(payload.evento).getTime()/1000):null;
        const result=await request('',{...payload,acao:'prever'});
        draft={...payload,acao:'publicar',ticket:result.ticket};
        form.hidden=true;
        el('sample').replaceChildren(card(payload));
        el('audience').textContent=result.publico+' · '+result.total+' destinatário(s) · '+payload.dias+' dia(s)';
        el('preview').hidden=false;
        el('preview').scrollIntoView({block:'nearest'});
    });
    el('publish').onclick=run(async()=>{
        const result=await request('',draft);
        form.reset();clearPerson();f.categoria.onchange();edit();offset=0;
        status('Comunicado publicado para '+result.total+' destinatário(s).');
        await refresh();
    });
    async function refresh(initial=false) {
        const result=await request('&inicio='+offset);
        if(initial) {
            for(const t of result.empresas) f.empresa.add(new Option(t.nome_fantasia+' · '+t.slug,t.id));
            for(const p of result.planos) f.plano.add(new Option(p.nome,p.codigo));
        }
        el('history').replaceChildren();
        if(!result.itens.length) add(el('history'),'p','Nenhum comunicado publicado.');
        for(const item of result.itens) {
            const entry=card(item);
            const state=item.retirado?'Retirado':item.expira*1000<=Date.now()?'Expirado':'Publicado';
            add(entry,'small',state+' · '+stamp(item.criado)+' · '+item.publico);
            add(entry,'small',item.leituras+' de '+item.total+' marcaram como lido · '+(item.retirado?'Retirado em '+stamp(item.retirado):'Até '+stamp(item.expira)));
            if(state==='Publicado') add(entry,'button','Retirar comunicado','danger').onclick=run(async()=>{
                if(!confirm('Retirar este comunicado de todas as caixas de entrada?')) return;
                await request('',{acao:'retirar',id:item.id});
                await refresh();
                status('Comunicado retirado.');
            });
            el('history').append(entry);
        }
        el('prev').hidden=!offset;
        el('next').hidden=!result.mais;
    }
    el('prev').onclick=run(async()=>{offset-=10;await refresh();});
    el('next').onclick=run(async()=>{offset+=10;await refresh();});
    el('reload').onclick=run(()=>refresh());
    const firebaseApi='api/master.php?op=panel&action=firebase';
    async function firebaseState(){
        const result=await request('',null,firebaseApi);
        el('firebaseProject').textContent=result.projeto||'Envio rápido desativado';
        el('downloadAndroidConfig').hidden=!result.projeto;
        el('disableFirebase').hidden=!result.projeto;
        el('firebase').hidden=false;
    }
    el('connectFirebase').onsubmit=run(async()=>{
        const read=async id=>{
            const file=el(id).files[0];
            if(!file || file.size>30000) throw Error('Confira o tamanho do arquivo JSON.');
            try { return JSON.parse(await file.text()); }
            catch { throw Error('Arquivo JSON inválido.'); }
        };
        try {
            const result=await request('',{android:await read('firebaseAndroid'),servidor:await read('firebaseServer')},firebaseApi);
            await firebaseState();
            status(result.message);
        } finally { el('connectFirebase').reset(); }
    });
    el('disableFirebase').onclick=run(async()=>{
        if(!confirm('Desativar o envio rápido para todos os celulares? A consulta periódica continuará.')) return;
        const result=await request('',{remover:true},firebaseApi);
        await firebaseState();
        status(result.message);
    });
    window.addEventListener('pageshow',e=>{if(e.persisted) location.reload();});
    run(async()=>{
        const session=await (await fetch('api/master.php',{cache:'no-store'})).json();
        if(!session.authenticated) return location.replace('master.html');
        csrf=session.csrf_token;
        await refresh(true);
        el('workspace').hidden=false;
        await firebaseState();
    })();
})();
