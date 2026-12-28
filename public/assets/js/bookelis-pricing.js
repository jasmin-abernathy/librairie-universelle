/* Références TTC relevées le 28/12/2026 sur https://livres.bookelis.com/imprimer.
   Profil standard A5 broché, offset 80 g, N&B, carte couchée, brillant.
   Interpolation par page et remises progressives publiques ; aucun devis ni API. */
(function(root){
  'use strict';
  const base={40:587,120:716,200:847,300:1009,680:1626};
  const ranges=[[4,100],[9,95],[29,85],[59,80],[149,75],[499,70],[1000,55]];
  const money=c=>new Intl.NumberFormat('fr-FR',{style:'currency',currency:'EUR'}).format(c/100);
  function estimate({pages,quantity,format='a5',paper='offset80',binding='paperback',color='bw'}={}){
    pages=Number(pages);quantity=Number(quantity);
    if(!Number.isSafeInteger(pages)||!Number.isSafeInteger(quantity)||pages<1||quantity<1)return {kind:'invalid'};
    if(String(format).toLowerCase()!=='a5'||paper!=='offset80'||binding!=='paperback'||color!=='bw'||pages<18||pages>680||quantity>1000)return {kind:'unsupported'};
    const printed=Math.max(40,pages+pages%2);
    const keys=Object.keys(base).map(Number);
    const upper=keys.find(p=>p>=printed);
    const lower=keys.filter(p=>p<=printed).at(-1);
    const one=lower===upper?base[lower]:Math.round(base[lower]+(base[upper]-base[lower])*(printed-lower)/(upper-lower));
    let previous=0,weighted=0;
    for(const [end,percentage] of ranges){
      weighted+=Math.max(0,Math.min(end,quantity)-previous)*percentage;
      previous=end;
      if(quantity<=end)break;
    }
    const unitCents=Math.round(one*weighted/(100*quantity));
    return {kind:'estimate',pages:printed,addedPages:printed-pages,quantity,unitCents,totalCents:unitCents*quantity};
  }
  function describe(r){
    if(r.kind==='invalid')return 'Bookelis : renseignez la pagination et le tirage.';
    if(r.kind==='unsupported')return 'Bookelis : estimation disponible pour le profil standard A5 broché, offset blanc 80 g, N&B (18–680 pages, 1–1 000 ex.) ; pour les autres configurations, utilisez le calculateur officiel.';
    return money(r.totalCents)+' TTC estimés ('+money(r.unitCents)+'/ex.) · '+r.pages+' pages · '+r.quantity+' ex.'+(r.addedPages?' (dont '+r.addedPages+' page(s) blanche(s))':'')+' — A5, offset 80 g, N&B, couverture souple standard brillante. Références du 28/12/2026, hors transport, à confirmer chez Bookelis.';
  }
  const api={estimate,describe};
  if(typeof module==='object'&&module.exports)module.exports=api;else root.BookelisPricing=api;
})(typeof window==='object'?window:globalThis);
