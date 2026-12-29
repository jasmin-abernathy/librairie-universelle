const assert=require('node:assert/strict');
const {estimate,describe}=require('../public/assets/js/bookelis-pricing.js');
for(const [pages,quantity,unit,total] of [[40,1,587,587],[120,1,716,716],[200,1,847,847],[300,1,1009,1009],[680,1,1626,1626],[200,25,757,18925],[200,100,682,68200]]){
 const r=estimate({pages,quantity});assert.equal(r.kind,'estimate');assert.equal(r.unitCents,unit);assert.equal(r.totalCents,total);
}
const r=estimate({pages:160,quantity:25});assert.equal(r.kind,'estimate');assert(r.unitCents>0);assert(describe(r).includes('hors transport'));
assert.equal(estimate({pages:18,quantity:1}).pages,40);
assert.equal(estimate({pages:159,quantity:1}).pages,160);
for(const o of [{pages:17},{pages:681},{quantity:1001},{format:'a4'},{paper:'recycled'},{binding:'hardcover'},{color:'color'}])assert.equal(estimate({pages:200,quantity:25,...o}).kind,'unsupported');
for(const o of [{pages:0},{pages:40.5},{quantity:0},{quantity:2.5}])assert.equal(estimate({pages:200,quantity:25,...o}).kind,'invalid');
console.log('Bookelis : références et remises, pagination et profils exclus vérifiés.');
