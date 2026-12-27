(function(root){
  'use strict';
  function bounds(values,x){
    if(values.includes(x))return [x];
    if(!values.length||x<values[0]||x>values.at(-1))return [];
    const i=values.findIndex(v=>v>x);
    return i>0?[values[i-1],values[i]]:[];
  }
  function estimate(grids,pages,quantity){
    if(!Number.isInteger(pages)||pages<1||pages>680||!Number.isInteger(quantity)||quantity<1)return {kind:'quote'};
    for(const g of grids||[]){
      if(!g||g.format!=='a5'||g.binding!=='paperback'||!g.amounts_cents)continue;
      const amounts=g.amounts_cents;
      const direct=amounts[pages]?.[quantity];
      if(Number.isInteger(direct)&&direct>0)return {kind:'exact',grid:g,minCents:direct,maxCents:direct,quantity};
      const ps=bounds(Object.keys(amounts).map(Number).filter(Number.isInteger).sort((a,b)=>a-b),pages);
      if(!ps.length)continue;
      // Use only quantities supplied for every bounding page count. Unit costs
      // at adjacent quoted points bound our reference estimate, not the actual quote.
      const qs=bounds(Object.keys(amounts[ps[0]]||{}).map(Number).filter(q=>Number.isInteger(q)&&q>0&&ps.every(p=>Number.isInteger(amounts[p]?.[q])&&amounts[p][q]>0)).sort((a,b)=>a-b),quantity);
      if(!qs.length)continue;
      const units=ps.flatMap(p=>qs.map(q=>amounts[p][q]/q));
      const minCents=Math.floor(Math.min(...units)*quantity);
      const maxCents=Math.ceil(Math.max(...units)*quantity);
      if(minCents>0&&maxCents>=minCents)return {kind:'range',grid:g,minCents,maxCents,quantity};
    }
    return {kind:'quote'};
  }
  function formatRange(lo,hi,format){
    return lo===hi?format(lo):format(lo)+' à '+format(hi);
  }
  const api={estimate,formatRange};
  if(typeof module==='object'&&module.exports)module.exports=api;
  else root.CorepPricing=api;
})(typeof window==='object'?window:globalThis);
