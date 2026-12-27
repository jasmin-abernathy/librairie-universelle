const assert=require('node:assert/strict');
const {estimate,unitBounds,recommend,formatRange}=require('../public/assets/js/corep-pricing.js');
const grid={format:'a5',binding:'paperback',historical:true,amounts_cents:{120:{10:12082,30:25202,50:34705,100:58484},200:{10:13556,30:29151,50:40483,100:66752},300:{10:15704,30:34992,50:49213,100:81362}}};
let r=estimate([grid],300,30);assert.equal(r.kind,'exact');assert.equal(r.minCents,34992);assert.equal(r.maxCents,34992);assert.equal(r.grid.historical,true);
r=estimate([grid],160,30);assert.equal(r.kind,'range');assert.equal(r.minCents,25202);assert.equal(r.maxCents,29151);
r=estimate([grid],300,20);assert.equal(r.kind,'range');assert(r.minCents<=34992/30*20&&r.maxCents>=15704/10*20);
r=estimate([grid],160,40);assert.equal(r.kind,'range');assert(r.minCents<r.maxCents);
for(const [p,q] of [[60,30],[350,30],[300,1],[300,101],[0,30],[680,50]])assert.equal(estimate([grid],p,q).kind,'quote');
assert.equal(estimate([],300,30).kind,'quote');
assert.equal(estimate([{...grid,binding:'hardcover'}],300,30).kind,'quote');
// The exact historical grid is preserved, including all 12 reference prices.
for(const [p,row] of Object.entries(grid.amounts_cents))for(const [q,amount] of Object.entries(row)){
  const exact=estimate([grid],Number(p),Number(q));
  assert.equal(exact.kind,'exact');assert.equal(exact.minCents,amount);assert.equal(exact.maxCents,amount);
}
r=estimate([grid],160,25);
assert.deepEqual([r.minCents,r.maxCents],[21001,29151]);
assert.deepEqual(unitBounds(r),[8.4,11.67]);
assert.equal(recommend(unitBounds(r),4,true).publicPrice,23);
assert.equal(recommend(unitBounds(r),4,false).publicPrice,16);
assert(recommend(unitBounds(r),4,true).shop[0]>=4);
assert.deepEqual([estimate([grid],200,49).minCents,estimate([grid],200,49).maxCents],[39673,40483]);
assert.equal(estimate([{...grid,printer:'Autre imprimeur'}],160,25).kind,'quote');
for(const q of [0,1.5,NaN,Infinity,Number.MAX_SAFE_INTEGER+1])assert.equal(estimate([grid],160,q).kind,'quote');
assert.equal(recommend(null,4,true),null);
assert.equal(recommend([8,10],-1,true),null);
assert.equal(formatRange(1.001,1.002,n=>n.toFixed(2)),'1.00');
for(let p=120;p<=300;p++)for(let q=10;q<=100;q++){
  const result=estimate([grid],p,q);
  assert(result.minCents>0&&result.minCents<=result.maxCents);
  const [lo,hi]=unitBounds(result);assert(lo<=hi);
  assert(recommend([lo,hi],4,true).shop[0]>=4-1e-10);
}
console.log('Corep : exact historique, fourchettes entre paliers et refus hors plage OK');
