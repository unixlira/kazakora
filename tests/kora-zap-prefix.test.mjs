import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const Vue = require('vue');
const { parse } = require('@vue/compiler-sfc');
const { compile } = require('@vue/compiler-dom');
const { renderToString } = require('@vue/server-renderer');
test('2FA Voltar compilado renderiza destino contextual e preserva legado', async () => {
 const { descriptor } = parse(read('resources/js/Modules/Auth/CodigoLogin.vue'));
 const { code } = compile(descriptor.template.content, { mode: 'function' });
 const render = new Function('Vue', code)(Vue);
 for (const prefix of ['/kora-zap', '']) {
  const app = Vue.createSSRApp({
   components: {
    Head: { render: () => null },
    Link: { props: ['href'], setup: (p, { slots }) => () => Vue.h('a', { href: p.href }, slots.default?.()) },
    AuthLayout: { setup: (_, { slots }) => () => slots.default?.() },
    InputError: { props: ['message'], render: () => null },
   },
   setup: () => ({ props: { authPrefix: prefix, email: 'qa@example.test', validadeMinutos: 10, lembrarDias: 30 }, flashSuccess: false, form: { codigo: '', lembrar: false, errors: {}, processing: false }, reenviando: false, inputClass: '', submit() {}, reenviar() {} }),
   render,
  });
  const html = await renderToString(app);
  assert.match(html, new RegExp('<a[^>]*href="'+prefix+'/entrar"[^>]*>Voltar</a>'));
 }
});
const read = p => fs.readFileSync(new URL('../'+p, import.meta.url), 'utf8');
const util = await import('data:text/javascript;base64,'+Buffer.from(read('resources/js/Modules/Admin/WhatsApp/conversasUtil.js')).toString('base64'));
test('media contextual preserva legado', () => {
 assert.equal(util.mediaUrl({id:7}), '/admin/whatsapp/conversas/midia/7');
 assert.equal(util.mediaUrl({id:7}, '/kora-zap/conversas'), '/kora-zap/conversas/midia/7');
});
for (const target of ['https://evil.test/kora-zap','/kora-zap-outro','/kora-zap?c=7']) test('worker restringe clique '+target, async () => {
 let src=read('resources/pwa/whatsapp-sw.js').replaceAll('/admin/app/whatsapp','/kora-zap');
 const handlers={},opened=[];let promise;
 const self={location:{origin:'https://app.kazakora.com'},addEventListener:(k,v)=>handlers[k]=v,clients:{matchAll:async()=>[],openWindow:async u=>opened.push(u)}};
 vm.runInNewContext(src,{self,URL});
 handlers.notificationclick({notification:{close(){},data:{url:target}},waitUntil:p=>promise=p});await promise;
 assert.equal(opened[0], 'https://app.kazakora.com'+(target==='/kora-zap?c=7'?target:'/kora-zap'));
});
