(function(root){
  'use strict';
  // Interpolation bilinéaire sur les montants HT communiqués ; projection en
  // pagination seulement, sans présumer de la faisabilité d'un livre hors grille.
  const axis=(keys,x)=>{
    if(keys.includes(x))return [x,x,0];
    let i=keys.findIndex(k=>k>x);
    if(i===-1)i=keys.length-1;
    if(i===0)i=1;
    const a=keys[i-1],b=keys[i];
    return [a,b,(x-a)/(b-a)];
  };
  const lerp=(a,b,t)=>a+(b-a)*t;
  function estimate(grid,pages,quantity){
    pages=Number(pages);quantity=Number(quantity);
    if(!Number.isInteger(pages)||pages<1||pages>5000||!Number.isInteger(quantity)||quantity<1)return {kind:'invalid'};
    const printed=pages+pages%2;
    const ps=Object.keys(grid||{}).map(Number).sort((a,b)=>a-b);
    const qs=Object.keys(grid?.[ps[0]]||{}).map(Number).sort((a,b)=>a-b);
    if(ps.length<2||qs.length<2||quantity<qs[0]||quantity>qs.at(-1))return {kind:'quote'};
    const [p0,p1,pt]=axis(ps,printed),[q0,q1,qt]=axis(qs,quantity);
    const amounts=[grid[p0]?.[q0],grid[p0]?.[q1],grid[p1]?.[q0],grid[p1]?.[q1]];
    if(!amounts.every(v=>Number.isInteger(v)&&v>0))return {kind:'quote'};
    const ht=lerp(lerp(amounts[0],amounts[1],qt),lerp(amounts[2],amounts[3],qt),pt);
    if(!Number.isFinite(ht)||ht<=0)return {kind:'quote'};
    return {kind:printed<ps[0]||printed>ps.at(-1)?'projection':p0===p1&&q0===q1?'exact':'interpolation',
      pages:printed,addedPage:printed!==pages,quantity,totalCents:Math.round(ht*1.055)};
  }
  const money=c=>new Intl.NumberFormat('fr-FR',{style:'currency',currency:'EUR'}).format(c/100);
  function describe(result){
    if(result.kind==='invalid')return 'Dropcom : renseignez la pagination et le tirage.';
    if(result.kind==='quote')return 'Dropcom : devis nécessaire pour ce tirage (tarifs disponibles de 1 à 100 exemplaires).';
    const source=result.kind==='exact'?'tarif communiqué':result.kind==='interpolation'?'estimation par interpolation':'projection hors plage cotée (120–300 pages) ; faisabilité non confirmée';
    return 'Dropcom : '+money(result.totalCents)+' TTC estimés au total ('+money(result.totalCents/result.quantity)+' par exemplaire) pour '+result.quantity+' ex. de '+result.pages+' pages intérieures'+(result.addedPage?' (dont une page blanche à ajouter)':'')+' — '+source+'. TVA 5,5 % si applicable ; à confirmer sur devis, hors transport.';
  }
  function fromElement(el){
    try{return JSON.parse(el.dataset.dropcomPrices||'{}');}catch(_){return {};}
  }
  const api={estimate,describe,fromElement};
  if(typeof module==='object'&&module.exports)module.exports=api;
  else root.DropcomPricing=api;
})(typeof window==='object'?window:globalThis);
