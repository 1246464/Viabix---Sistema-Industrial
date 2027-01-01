(() => {
    const el = id => document.getElementById(id);
    const stamp = seconds => new Date(seconds*1000).toLocaleString('pt-BR',{dateStyle:'short',timeStyle:'short'});
    const add = (parent,tag,value,style='') => {
        const node=document.createElement(tag);
        node.className=style;
        node.textContent=value;
        parent.append(node);
        return node;
    };
    function card(item) {
        const entry=document.createElement('article');
        entry.dataset.priority=item.prioridade;
        const level=['','Normal','Importante','Urgente'][item.prioridade];
        add(entry,'span',item.categoria+' · '+level,'tag');
        add(entry,'h3',item.titulo);
        if (item.evento) add(entry,'strong','Evento em '+stamp(item.evento));
        add(entry,'p',item.mensagem);
        return entry;
    }
    window.avisoUI={el,stamp,add,card};
    window.iniciarAvisos = session => {
        const dialog=el('inbox'), bell=el('bell'), badge=el('unread');
        if (!bell || !bell.hidden) return;
        bell.hidden=false;
        let offset=0, version=0, latest=0, csrf=session.csrf_token;
        const status = text => el('newsStatus').textContent=text;
        async function load() {
            const seq=++version;
            const filter=el('unreadOnly').checked;
            const args=dialog.open?'inicio='+offset+'&pendentes='+Number(filter):'resumo=1';
            try {
                const response=await fetch('api/avisos.php?'+args,{cache:'no-store'});
                const data=await response.json();
                if(seq!==version) return;
                if(!data.success || data.usuario!==session.user.id || data.empresa!==session.tenant.id) {
                    el('newsItems').replaceChildren();
                    dialog.close();
                    bell.hidden=true;
                    return;
                }
                csrf=data.csrf_token;
                const count=Number(data.pendentes);
                badge.hidden=!count;
                badge.textContent=count>99?'99+':count;
                badge.classList.toggle('urgent',Number(data.urgentes)>0);
                bell.setAttribute('aria-label','Notificações, '+count+' não lidas');
                if(!dialog.open) return;
                latest=data.ultimo;
                const total=filter?count:Number(data.total);
                if(offset>=total && offset){ offset=0;return load(); }
                el('readAll').disabled=!count;
                el('newsPrev').hidden=!offset;
                el('newsNext').hidden=offset+15>=total;
                status(total?count+' não lidas · '+(offset+1)+'–'+(offset+data.itens.length)+' de '+total:
                    filter?'Você leu todas as notificações.':'Nenhuma notificação no momento.');
                el('newsItems').replaceChildren(...data.itens.map(item=>{
                    const entry=card(item);
                    add(entry,'small',stamp(item.criado)+(item.lido?' · Lida':' · Não lida'));
                    if(!item.lido){
                        entry.classList.add('new');
                        add(entry,'button','Marcar como lida').onclick=()=>read('ler',item.id);
                    }
                    return entry;
                }));
            } catch { status('Não foi possível carregar as notificações. Tente novamente.'); }
        }
        async function read(acao,id) {
            dialog.inert=true;
            try {
                const response=await fetch('api/avisos.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({acao,id})});
                if (!response.ok) throw new Error();
                await load();
            } catch { status('Não foi possível registrar a leitura. Reabra as notificações.'); }
            finally { dialog.inert=false; }
        }
        bell.onclick=()=>{offset=0;dialog.showModal();dialog.scrollTop=0;load();};
        el('newsClose').onclick=()=>dialog.close();
        dialog.onclose=()=>{version++;el('newsItems').replaceChildren();load();};
        el('readAll').onclick=()=>read('ler_todas',latest);
        el('unreadOnly').onchange=()=>{offset=0;load();};
        el('newsPrev').onclick=()=>{offset-=15;dialog.scrollTop=0;load();};
        el('newsNext').onclick=()=>{offset+=15;dialog.scrollTop=0;load();};
        document.addEventListener('visibilitychange',()=>{if (!document.hidden) load();});
        setInterval(()=>{if(!document.hidden && !dialog.open && !bell.hidden) load();},60000);
        load();
    };
})();
