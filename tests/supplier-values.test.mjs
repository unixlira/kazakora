import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import { parse, compileScript } from '@vue/compiler-sfc';
import { createSSRApp } from 'vue';
import { renderToString } from '@vue/server-renderer';
const root = new URL('../', import.meta.url);
const read = p => fs.readFileSync(new URL(p,root),'utf8');
async function render(values) {
 const {descriptor}=parse(read('resources/js/Modules/Admin/Products/SupplierValues.vue'));
 const compiled=compileScript(descriptor,{id:'supplier-values',inlineTemplate:true});
 const url=new URL('../supplier-values-test-runtime.mjs',import.meta.url);
 fs.writeFileSync(url,compiled.content);
 try {const {default:component}=await import(url.href+'?'+Math.random());return await renderToString(createSSRApp(component,{values}));}finally{fs.unlinkSync(url);}
}
test('readonly uses registered cost, not catalog or marketplace repasse',async()=>{
 const html=await render({cost_price:'207.16',catalogo:999,repasses:{valor:888}});
 assert.match(html,/Valor do fornecedor \(custo cadastrado\)/);assert.match(html,/207,16/);
 assert.doesNotMatch(html,/999|888|<pre|<input|<button|<form|catálogo|marketplace/);
});
test('BRL zero remains zero; null is not zero',async()=>{
 assert.match(await render({cost_price:0}),/R\$.*0,00/);
 assert.match(await render({cost_price:'49.00'}),/R\$.*49,00/);
 for(const value of [null,undefined,'']) {const html=await render({cost_price:value});assert.match(html,/Não informado/);assert.doesNotMatch(html,/0,00/);}
});
test('admin edit exposes the exact cost without changing the baseline serialization',()=>{
 const controller=read('app/Modules/Admin/Http/Controllers/ProductController.php');
 const action=controller.split('public function edit(')[1].split('public function update(')[0];
 assert.match(action,/makeVisible\(\[[^\]]*'cost_price'/);
 assert.match(action,/'cost_price' => \$product->cost_price/);
 assert.doesNotMatch(action,/'catalogo' =>|'repasses' =>/);
 const model=read('app/Modules/Catalog/Models/Product.php');
 assert.doesNotMatch(model,/protected \$hidden = \[[^;]*'cost_price'/);
});
test('existing form preserves registered value and zero without coercion',()=>{
 const edit=read('resources/js/Modules/Admin/Products/Edit.vue');
 const form=edit.split('const form = useForm({')[1].split('});')[0];
 const expression=form.match(/cost_price: (.*),/)[1];
 const init=new Function('props','return '+expression);
 assert.equal(init({product:{cost_price:'49.00'}}),'49.00');
 assert.equal(init({product:{cost_price:0}}),0);
 assert.equal(init({product:{cost_price:null}}),'');
 assert.doesNotMatch(form,/supplierValues|catalogo|repasses/);
 assert.match(edit,/<SupplierValues :values="supplierValues"/);
});
