(function(root){
  'use strict';
  function bounds(values,x){
    if(values.includes(x))return [x];
    if(!values.length||x<values[0]||x>values.at(-1))return [];
    const i=values.findIndex(v=>v>x);
    return i>0?[values[i-1],values[i]]:[];
  }
  function estimate(grids,pages,quantity){
    if(!Number.isInteger(pages)||pages<1||pages>680||!Number.isSafeInteger(quantity)||quantity<1)return {kind:'quote'};
    for(const g of grids||[]){
      if(!g||g.format!=='a5'||g.binding!=='paperback'||!g.amounts_cents)continue;
      if(g.printer && !/\bcorep\b/i.test(g.printer))continue;
      const amounts=g.amounts_cents;
      const direct=amounts[pages]?.[quantity];
      if(Number.isInteger(direct)&&direct>0)return {kind:'exact',grid:g,minCents:direct,maxCents:direct,quantity};
      const ps=bounds(Object.keys(amounts).map(Number).filter(Number.isInteger).sort((a,b)=>a-b),pages);
      if(!ps.length)continue;
      // Use only quantities supplied for every bounding page count. Intersect
      // neighbouring unit-price bounds with neighbouring total-price bounds
      // where the quoted row supports both ordinary volume-pricing trends.
      // These are reference scenarios, not guaranteed limits of a future quote.
      const qs=bounds(Object.keys(amounts[ps[0]]||{}).map(Number).filter(q=>Number.isInteger(q)&&q>0&&ps.every(p=>Number.isInteger(amounts[p]?.[q])&&amounts[p][q]>0)).sort((a,b)=>a-b),quantity);
      if(!qs.length)continue;
      const rows=ps.map(p=>{
        if(qs.length===1)return [amounts[p][qs[0]],amounts[p][qs[0]]];
        const [q0,q1]=qs, a=amounts[p][q0], b=amounts[p][q1];
        const u0=a*quantity/q0, u1=b*quantity/q1;
        let lo=Math.floor(Math.min(u0,u1)),hi=Math.ceil(Math.max(u0,u1));
        if(a<=b && a/q0>=b/q1){
          lo=Math.max(lo,a);
          hi=Math.min(hi,b);
        }
        return [lo,hi];
      });
      const minCents=Math.min(...rows.map(r=>r[0]));
      const maxCents=Math.max(...rows.map(r=>r[1]));
      if(minCents>0&&maxCents>=minCents)return {kind:'range',grid:g,minCents,maxCents,quantity};
    }
    return {kind:'quote'};
  }
  function formatRange(lo,hi,format){
    const a=format(lo),b=format(hi);
    return a===b?a:a+' à '+b;
  }
  function unitBounds(result){
    if(!result || result.kind==='quote')return null;
    // Keep an exact tariff's original per-copy cost; round range bounds outward.
    return result.kind==='exact'?[result.minCents/result.quantity/100,result.maxCents/result.quantity/100]
      :[Math.floor(result.minCents/result.quantity)/100,Math.ceil(result.maxCents/result.quantity)/100];
  }
  function recommend(costs,earned,bookshops){
    if(!costs||!costs.every(c=>Number.isFinite(c)&&c>=0)||!Number.isFinite(earned)||earned<0)return null;
    const [lo,hi]=costs;
    const publicPrice=Math.ceil((hi+earned)/(bookshops?0.7:1));
    return {publicPrice,direct:[publicPrice-hi,publicPrice-lo],shop:[publicPrice*0.7-hi,publicPrice*0.7-lo]};
  }
  const api={estimate,formatRange,unitBounds,recommend};
  if(typeof module==='object'&&module.exports)module.exports=api;
  else root.CorepPricing=api;
})(typeof window==='object'?window:globalThis);
