import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';
import { ref, computed, watch } from 'vue';
const root = new URL('../', import.meta.url);
const read = p => fs.readFileSync(new URL(p, root), 'utf8');
const util = await import('data:text/javascript;base64,' + Buffer.from(read('resources/js/Modules/Admin/WhatsApp/conversasUtil.js')).toString('base64'));
const fullSource = read('resources/js/Modules/Admin/WhatsApp/App.vue');
const source = fullSource.split('// ---------- Instalar e avisos')[0].replace('<script setup>', '').replace(/^import[\s\S]*?from [^;]+;\n/gm, '') + '\n' + fullSource.slice(fullSource.indexOf('function tratarErro('), fullSource.indexOf('function irParaLogin('));
function app() {
    const pending = [], calls = [], marked = [], recorders = [];
    let micResolve;
    const ctx = { console, URL, URLSearchParams, FormData, Blob, File: class extends Blob { constructor(parts, name, opts) { super(parts, opts); this.name = name; } },
        defineProps: () => ({ appConfig: { escopo: '/kora-zap', api: '/kora-zap/conversas' }, conversations: [{id: 11, loja:'kazakora'}, {id:22, loja:'ferrakora'}], status:{}, serverTime:'t', lojas:[] }),
        usePermissions: () => ({can:()=>true}), ref, computed, watch,
        nextTick: fn => Promise.resolve().then(fn), setTimeout:()=>1, clearTimeout:()=>{}, setInterval:()=>1, clearInterval:()=>{},
        lerPreferencia:()=>'', gravarPreferencia:()=>{}, document:{visibilityState:'visible'},
        window:{location:{href:'https://example.test/admin/app/whatsapp'}, history:{pushState:()=>{},replaceState:()=>{}}},
        navigator:{mediaDevices:{getUserMedia:()=>new Promise(r=>micResolve=r)}},
        MediaRecorder: class { static isTypeSupported(){return true;} constructor(){this.state='recording';this.mimeType='audio/ogg';recorders.push(this);} start(){} stop(){this.state='inactive';} },
        requestBase:(url, opts)=>{calls.push({url,opts});return new Promise((resolve,reject)=>pending.push({resolve,reject}));},
    };
    vm.createContext(ctx); vm.runInContext(source,ctx);
    const run = code => vm.runInContext(code,ctx);
    run('ativaId.value=11; rascunho.value="texto A"; modeloEscolhido.value={nome:"m",idioma:"pt",suportado:true,variaveis:[]}; modelos.value=[modeloEscolhido.value]; modelosDaLoja.value="kazakora";');
    const change = async (back=false) => { const p=ctx.abrirConversa(22); if(back) ctx.abrirConversa(11); await Promise.resolve(); return p; };
    return {ctx,run,pending,calls,marked,recorders,change,mic:()=>micResolve};
}
const reply = {serverTime:'later', conversations:[], messages:[{id:101,direction:'inbound'}], message:{id:101,status:'sent'}, conversation:{id:11, loja:'kazakora'}};
test('SPEC01: links + formatação seguros em App e Inbox', () => {
    for(const consumer of ['App.vue','Inbox.vue']) assert.match(read('resources/js/Modules/Admin/WhatsApp/'+consumer), /linkify/);
    for(const payload of ['https://example.invalid/"onclick="alert(1)', "https://e.test/'onmouseover='x", 'https://e.test/_x_/*y*/~z~?a=1&b=2', '<img src=x onerror=alert(1)>', 'javascript:alert(1)', 'data:text/html,<svg onload=x>']) {
        const html=util.linkify(payload);
        assert.doesNotMatch(html, /<[^>]+\s(?:onclick|onmouseover|onerror|onload)=/i);
        for(const tag of html.match(/<a\b[^>]*>/g)||[]) { assert.match(tag, /^<a href="https?:\/\/[^"<>]*" target="_blank" rel="noopener noreferrer" class="wa-link">$/); }
        assert.doesNotMatch(html, /href="(?:javascript|data):/i);
        assert.doesNotMatch(html, /href="[^"\n]*<(?:em|strong|s)>/);
    }
    assert.equal(util.linkify('*forte* _itálico_ ~riscado~'), '<strong>forte</strong> <em>itálico</em> <s>riscado</s>');
    assert.equal(util.linkify('*forte _com itálico_*'), '<strong>forte <em>com itálico</em></strong>');
    assert.equal((util.linkify('*https://e.test/a_b*').match(/<a /g)||[]).length,1);
});
for (const op of ['poll','enviar','enviarArquivo','enviarModelo','abrirModelos','carregarAntigas']) for (const back of [false,true]) test(`SPEC02: ${op} ignora resposta A→B${back?'→A':''}`, async()=>{
    const a=app(); a.run('mensagens.value=[{id:1}];');
    if(op==='abrirModelos') a.run('modelos.value=[]; modelosDaLoja.value=null;');
    const p = op==='enviarArquivo' ? a.ctx.enviarArquivo(new Blob(['a'])) : a.ctx[op]();
    assert.match(a.calls[0].url, /(?:conversation=11|conversas\/11\/)/);
    a.ctx.abrirConversa(22); if(back) a.ctx.abrirConversa(11);
    a.run('rascunho.value="rascunho novo";');
    a.pending[0].resolve({...reply,modelos:[{nome:'antigo'}]}); await p; await Promise.resolve();
    assert.equal(a.run('mensagens.value.length'),0);
    assert.equal(a.run('rascunho.value'),'rascunho novo');
    assert.equal(a.calls.filter(c=>c.url.endsWith('/lida')).length,0);
    if(op==='abrirModelos') assert.equal(a.run('modelos.value.length'),0);
});
test('SPEC02: permissão de microfone atrasada cancela sem gravar noutro chat',async()=>{
    const a=app(); const p=a.ctx.iniciarGravacao(); a.ctx.abrirConversa(22); let stopped=0;
    a.mic()({getTracks:()=>[{stop:()=>stopped++}]}); await p;
    assert.equal(stopped,1); assert.equal(a.recorders.length,0);
});
test('SPEC02: onstop atrasado não envia áudio de A para B nem A reaberta',async()=>{
    for(const back of [false,true]) { const a=app(); const p=a.ctx.iniciarGravacao(); a.mic()({getTracks:()=>[{stop:()=>{}}]}); await p;
        const r=a.recorders[0]; r.ondataavailable({data:new Blob(['audio'])}); a.ctx.pararGravacao(true); a.ctx.abrirConversa(22); if(back)a.ctx.abrirConversa(11); r.onstop();
        assert.equal(a.calls.filter(c=>c.url.endsWith('/midia')).length,0);
    }
});
test('SPEC02: cancelar gravação pendente impede início tardio',async()=>{
    const a=app(); const p=a.ctx.iniciarGravacao(); a.ctx.pararGravacao(false); let stopped=0;
    a.mic()({getTracks:()=>[{stop:()=>stopped++}]}); await p;
    assert.equal(stopped,1); assert.equal(a.recorders.length,0);
});
for(const op of ['poll','enviar','enviarArquivo','enviarModelo']) test(`SPEC02: ${op} preserva resposta atual`,async()=>{
    const a=app(); const p=op==='enviarArquivo'?a.ctx.enviarArquivo(new Blob(['a'])):a.ctx[op]();
    a.pending[0].resolve(reply); await p;
    assert.equal(a.run('mensagens.value.length'),1);
    assert.equal(a.run('mensagens.value[0].id'),101);
});
for(const op of ['enviar','enviarArquivo','enviarModelo','abrirModelos','carregarAntigas']) test(`SPEC02: ${op} erro obsoleto não altera chat novo`,async()=>{
    const a=app();a.run('mensagens.value=[{id:1}];');
    if(op==='abrirModelos') a.run('modelos.value=[]; modelosDaLoja.value=null;');
    const p=op==='enviarArquivo'?a.ctx.enviarArquivo(new Blob(['a'])):a.ctx[op]();
    a.ctx.abrirConversa(22);a.ctx.abrirConversa(11);a.run('enviando.value=true;modeloEnviando.value=true;');
    a.pending[0].reject(new Error('falha antiga'));await p;
    assert.equal(a.run('erro.value'),null);assert.equal(a.run('modelosErro.value'),null);
    assert.equal(a.run('enviando.value'),true);assert.equal(a.run('modeloEnviando.value'),true);
});
test('V3-01: catálogo A carregado não fica selecionável após falha em B', async()=>{
    const a=app();
    a.run('modelos.value=[]; modelosDaLoja.value=null;');
    const load=a.ctx.abrirModelos();
    a.pending[0].resolve({modelos:[{nome:'modelo-A',idioma:'pt',suportado:true,variaveis:[]}]}); await load;
    a.ctx.escolherModelo(a.run('modelos.value[0]'));
    a.ctx.abrirConversa(22);
    const b=a.ctx.abrirModelos(); a.pending[2].reject(new Error('falha B')); await b;
    assert.equal(a.run('modelos.value.length'),0);
    assert.equal(a.run('modelosDaLoja.value'),null);
    assert.equal(a.run('modeloEscolhido.value'),null);
    a.run('modeloEscolhido.value={nome:"modelo-A",idioma:"pt",suportado:true,variaveis:[]};');
    const before=a.calls.length; await a.ctx.enviarModelo(); assert.equal(a.calls.length,before);
});
test('V3-02: falha tardia de atendimento não contamina B nem A reaberta', async()=>{
    for(const back of [false,true]) {
        const a=app(); const p=a.ctx.alternarManuela();
        a.ctx.abrirConversa(22); if(back)a.ctx.abrirConversa(11);
        const current=a.run('ativa.value'); const enabled=current.aiEnabled;
        a.pending[0].reject(new Error('falha A')); await p;
        assert.equal(a.run('erro.value'),null);
        assert.equal(current.aiEnabled,enabled);
        assert.equal(a.run('alternando.value.size'),0);
    }
});
test('V3: alternância atual reconcilia sucesso e falha; pendência B é preservada', async()=>{
    const a=app(); a.run('ativa.value.aiEnabled=false;');
    const p=a.ctx.alternarManuela(); a.pending[0].reject(new Error('falha atual')); await p;
    assert.equal(a.run('erro.value'),'falha atual'); assert.equal(a.run('ativa.value.aiEnabled'),false);
    assert.equal(a.run('alternando.value.size'),0);
    const ok=a.ctx.alternarManuela(); a.pending[1].resolve({conversation:{id:11,aiEnabled:true}}); await ok;
    assert.equal(a.run('ativa.value.aiEnabled'),true);
    const old=a.ctx.alternarManuela(); a.ctx.abrirConversa(22); const b=a.ctx.alternarManuela();
    a.pending[2].reject(new Error('falha antiga')); await old;
    assert.equal(a.run('alternando.value.has(22)'),true); assert.equal(a.run('erro.value'),null);
    a.pending[4].resolve({conversation:{id:22,aiEnabled:true}}); await b;
    assert.equal(a.run('alternando.value.size'),0);
});
test('V3: sucesso tardio não sobrescreve atendimento de A reaberta', async()=>{
    const a=app(); const p=a.ctx.alternarManuela(); a.ctx.abrirConversa(22); a.ctx.abrirConversa(11);
    a.run('ativa.value.aiEnabled=false;'); a.pending[0].resolve({conversation:{id:11,aiEnabled:true}}); await p;
    assert.equal(a.run('ativa.value.aiEnabled'),false); assert.equal(a.run('alternando.value.size'),0);
});
test('V3: cache da mesma loja é reutilizado sem reter seleção', async()=>{
    const a=app(); a.run('conversas.value[1].loja="kazakora";');
    a.ctx.abrirConversa(22); const before=a.calls.length; await a.ctx.abrirModelos();
    assert.equal(a.calls.length,before); assert.equal(a.run('modelos.value.length'),1);
    assert.equal(a.run('modeloEscolhido.value'),null);
    a.ctx.escolherModelo(a.run('modelos.value[0]')); assert.equal(a.run('modeloPronto.value'),true);
});
test('V3: mudança de loja no mesmo ID invalida catálogo e resposta A→B→A', async()=>{
    const a=app(); a.run('modelos.value=[]; modelosDaLoja.value=null;'); const p=a.ctx.abrirModelos();
    a.run('ativa.value.loja="ferrakora"; ativa.value.loja="kazakora";');
    a.pending[0].resolve({modelos:[{nome:'obsoleto'}]}); await p;
    assert.equal(a.run('modelos.value.length'),0); assert.equal(a.run('modelosDaLoja.value'),null);
    a.run('modelos.value=[{nome:"estranho",suportado:true,variaveis:[]}]; modelosDaLoja.value="ferrakora"; modeloEscolhido.value=modelos.value[0];');
    const before=a.calls.length; await a.ctx.enviarModelo(); assert.equal(a.calls.length,before);
});
test('SPEC02: áudio válido mantém destinatário original',async()=>{
    const a=app();const p=a.ctx.iniciarGravacao();a.mic()({getTracks:()=>[{stop:()=>{}}]});await p;
    const r=a.recorders[0];r.ondataavailable({data:new Blob(['audio'])});a.ctx.pararGravacao(true);r.onstop();
    assert.equal(a.calls[0].url,'/kora-zap/conversas/11/midia');
    a.pending[0].resolve(reply);await Promise.resolve();
});
