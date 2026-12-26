const assert=require('node:assert/strict');
const kit=require('../public/assets/js/dropcom.js');
assert.equal(kit.geometry(200,12).totalWidthMm,314);
assert.equal(kit.geometry(200,12).totalHeightMm,216);
assert.throws(()=>kit.geometry(201,12));
assert.throws(()=>kit.geometry(200,''));
const files=[{name:'a.pdf',size:123,valid:true},{name:'b.pdf',size:345,valid:true}];
const input={pages:200,spine:12,quantity:1,confirmed:true};
assert.equal(kit.manifest(input,files).quantity,1);
assert.throws(()=>kit.manifest({...input,confirmed:false},files));
assert.throws(()=>kit.manifest({...input,quantity:0},files));
assert.throws(()=>kit.manifest(input,[files[0],files[0]]));
assert.throws(()=>kit.manifest(input,[files[0],{...files[1],valid:false}]));
assert.match(kit.message(kit.manifest(input,files)),/BAT numérique inclus/);
assert.match(kit.message(kit.manifest(input,files)),/154 × 216/);
console.log('Dropcom : dimensions, pagination, cote, kit et contrôles validés.');
// Le simulateur dédié est relié aux champs, y compris les valeurs reprises de l'assistant.
const pricing=require('../public/assets/js/dropcom-pricing.js');
const fields=new Map();
const field=id=>{
  if(!fields.has(id))fields.set(id,{value:'',checked:false,textContent:'',dataset:{},listeners:{},addEventListener(type,fn){this.listeners[type]=fn;}});
  return fields.get(id);
};
global.document={getElementById:field};
global.window={DropcomPricing:pricing};
global.location={search:'?pages=200&quantity=10'};
global.sessionStorage={getItem:()=>null};
field('dc-price-estimate').dataset.dropcomPrices=JSON.stringify({120:{1:3344,10:8681,50:31304,100:59856},200:{1:3553,10:10775,50:41046,100:79329},300:{1:3813,10:13393,50:53215,100:103677}});
kit.mount();
assert.equal(Number(field('dc-pages').value),200);
assert.equal(Number(field('dc-qty').value),10);
assert.match(field('dc-price-estimate').textContent,/113,68/);
field('dc-pages').value='201';field('dc-pages').listeners.input();
assert.match(field('dc-price-estimate').textContent,/page blanche/);
field('dc-qty').value='101';field('dc-qty').listeners.input();
assert.match(field('dc-price-estimate').textContent,/devis nécessaire/);
console.log('Dropcom : reprise des paramètres et recalcul automatique du dossier vérifiés.');

