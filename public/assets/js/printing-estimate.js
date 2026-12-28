(() => {
  'use strict';
  const panel = document.getElementById('print-cost-estimator');
  if (!panel) return;
  const pagesInput = document.getElementById('print-estimate-pages');
  const quantityInput = document.getElementById('print-estimate-quantity');
  const manualInput = document.getElementById('print-manual-pages');
  const initialQuantity = document.getElementById('print-initial-quantity');
  const manualFeedback = document.getElementById('print-manual-feedback');
  let manualPages = manualInput?.value || '';
  const manuscriptInputs = [...document.querySelectorAll('input[name="office_manuscript"],input[name="print_pdf"]')];
  const hasManuscript = () => manuscriptInputs.some(input=>input.files?.length);
  const status = document.getElementById('print-estimate-status');
  const total = document.getElementById('print-estimate-total');
  const unit = document.getElementById('print-estimate-unit');
  const balance = document.getElementById('print-estimate-balance');
  const description = document.getElementById('print-estimate-source');
  const feedback = document.getElementById('print-pages-feedback');
  const dropcomQuote = document.getElementById('printer-dropcom-quote');
  const corepQuote = document.getElementById('printer-corep-quote');
  const bookelisQuote = document.getElementById('printer-bookelis-quote');
  const stockInput = document.getElementById('print-paper-stock');
  const trimInput = document.getElementById('print-trim-size');
  const bindingInput = document.querySelector('select[name="print_binding"]');
  const bleedInput = document.querySelector('select[name="print_bleed_mm"]');
  const priceInput = document.querySelector('input[name="paper_price"]');
  const providerInputs = [...document.querySelectorAll('input[name="print_provider"]')];
  const money = value => new Intl.NumberFormat('fr-FR', {style:'currency',currency:'EUR'}).format(value);
  const storageKey = 'librairie:paper-preview-count:v1';
  let grids = [], dropcom = {}, appliedStamp = null;
  try { grids = JSON.parse(panel.dataset.grids || '[]'); } catch (_) { grids = []; }
  try { dropcom = JSON.parse(panel.dataset.dropcomPrices || '{}'); } catch (_) { dropcom = {}; }
  const provider = () => providerInputs.find(r => r.checked)?.value || 'corep_metz';
  const reset = message => {
    status.textContent = message;
    total.textContent = '—';
    unit.textContent = '—';
    balance.textContent = '—';
    description.textContent = 'Prix à faire confirmer directement par l’imprimeur. Aucun devis n’est créé ici.';

  };
  const readPreview = () => {
    try {
      const data = JSON.parse(localStorage.getItem(storageKey) || 'null');
      if (!data || !Number.isInteger(data.pages) || data.pages < 1 || data.pages > 5000 ||
          !Number.isFinite(data.at) || Date.now() - data.at > 7*86400000 || data.at > Date.now()) return null;
      return data;
    } catch (_) { return null; }
  };
  const restorePages = () => {
    // L'assistant travaille sur le manuscrit courant : ne jamais réutiliser le
    // nombre de pages d'un ancien ouvrage enregistré dans ce navigateur.
    if (document.getElementById('paper-wizard')) return;
    const data = readPreview();
    if (!data || data.at === appliedStamp) return;
    if (data.provider === provider() && data.trim === trimInput.value) {
      pagesInput.value = String(data.pages);
      appliedStamp = data.at;
      feedback.textContent = 'Nombre réel récupéré du dernier aperçu : '+data.pages+' pages ('+ (data.provider === 'bookelis' ? 'Bookelis' : 'Corep') +'). Vérifiez ce nombre dans le PDF exporté.';
    } else {
      feedback.textContent = 'Le dernier aperçu concerne un autre imprimeur ou format. Générez un nouvel aperçu pour reprendre son nombre réel de pages.';
    }
  };
  const syncProvider = () => {
    const choice = provider();
    for (const option of trimInput.querySelectorAll('[data-bookelis-size]')) {
      option.disabled = choice !== 'bookelis';
      option.hidden = choice !== 'bookelis';
    }
    if (choice !== 'bookelis' && trimInput.value !== 'a5') trimInput.value = 'a5';
    const hard = bindingInput?.querySelector('option[value="hardcover"]');
    if (hard) {
      hard.disabled = choice !== 'bookelis';
      if (choice !== 'bookelis' && bindingInput.value !== 'paperback') bindingInput.value = 'paperback';
    }
    const bleed = bleedInput?.querySelector('option[value="3"]');
    if (bleed) {
      bleed.disabled = choice === 'bookelis';
      if (choice === 'bookelis' && bleedInput.value === '3') bleedInput.value = '0';
    }
    for (const element of document.querySelectorAll('[data-printer-only]')) {
      element.hidden = element.dataset.printerOnly !== choice;
    }
    if(choice==='dropcom_metz' && stockInput)stockInput.value='offset80';
    const choiceLabel = choice === 'bookelis' ? 'Bookelis' : choice === 'dropcom_metz' ? 'Dropcom Metz' : 'Corep Metz';
    document.getElementById('print-estimate-total-label').textContent=choiceLabel+' — prix total TTC indicatif';
    document.getElementById('print-estimate-unit-label').textContent=choiceLabel+' — coût unitaire indicatif';

    const info = document.getElementById('paper-provider-guidance');
    if (info) info.textContent = choice === 'bookelis'
      ? 'Bookelis : choisissez le format, puis générez votre intérieur. Pour la couverture complète avec tranche, utilisez ensuite leur gabarit officiel. Les éléments à fond perdu exigent une préparation particulière.'
      : choice==='dropcom_metz'?'Dropcom Metz : intérieur A5, papier offset 80 g, fond perdu 3 mm et couverture complète à plat.': 'Corep Metz : intérieur A5, brochure à dos carré collé et couvertures recto/verso séparées. Vérifiez le BAT avec l’agence.';
    restorePages();
    render();
  };
  const render = () => {
    const computed = Number(pagesInput.value);
    const hasComputed = Number.isInteger(computed) && computed >= 1 && computed <= 5000;
    const uploaded=hasManuscript();
    const waiting=uploaded&&!hasComputed;
    const pages = hasComputed ? computed : waiting ? 0 : Number(manualPages);
    const quantity = Number(quantityInput.value);
    const validQuantity=Number.isSafeInteger(quantity)&&quantity>=1;
    if(initialQuantity)initialQuantity.value=quantityInput.value;
    if(manualInput){
      manualInput.readOnly=hasComputed||uploaded;
      manualInput.value=hasComputed?String(computed):waiting?'':manualPages;
      manualFeedback.textContent=hasComputed
        ? 'Pagination calculée : '+computed+' pages. Les estimations ont été actualisées automatiquement.'
        : waiting ? 'Fichier sélectionné : la saisie est verrouillée. La pagination sera relevée automatiquement après analyse ou mise en page.'
        : 'Saisissez vos pages intérieures au format A5 et votre tirage : les estimations s’affichent sans importer de manuscrit. La pagination réelle sera calculée si vous poursuivez la préparation.';
    }
    const compatible = !hasComputed || (trimInput.value==='a5' && bindingInput?.value==='paperback' && stockInput?.value==='offset80');
    let variants={};try{variants=JSON.parse(panel.dataset.variantCounts||'{}');}catch(_){}
    const corepPages=variants.corep_metz||pages,dropcomPages=variants.dropcom_metz||pages;
    const corepCompatible=Boolean(variants.corep_metz)||compatible,dropcomCompatible=Boolean(variants.dropcom_metz)||compatible;
    const validPages=Number.isInteger(pages)&&pages>=1&&pages<=5000;
    const native=Boolean(document.querySelector('input[name="print_pdf"]')?.files?.length);
    const allowed=pr=>(!native&&!Object.keys(variants).length)||!providerInputs.find(r=>r.value===pr)?.disabled;
    const corepAllowed=allowed('corep_metz'),dropcomAllowed=allowed('dropcom_metz');

    const corepResult=validPages&&corepCompatible&&corepAllowed?window.CorepPricing?.estimate(grids,Number(corepPages),quantity):null;
    const corepAvailable=corepResult&&corepResult.kind!=='quote';
    const corepRange=(a,b)=>window.CorepPricing.formatRange(a,b,money);
    const corepTotal=corepAvailable?corepRange(corepResult.minCents/100,corepResult.maxCents/100):'—';
    const corepSource=corepAvailable?(corepResult.grid.historical?' · base historique d’octobre 2026, non actualisée':''):'';
    const corepMessage=!validQuantity?'Renseignez un tirage entier positif.':waiting?'En attente du calcul des pages du fichier.':!corepAllowed?'PDF incompatible avec les exigences Corep.':!validPages?'Renseignez le nombre de pages et le tirage ci-dessus.'
      :!corepCompatible?'Grille Corep : A5 broché, offset blanc 80 g uniquement.'
      :!corepAvailable?'Devis nécessaire pour '+corepPages+' pages et '+quantity+' exemplaires (références : 120–300 pages, 10–100 ex.).'
      :corepPages+' pages · '+quantity+' ex. : '+corepTotal+' TTC — '+(corepResult.kind==='range'?'fourchette indicative calculée':corepResult.grid.historical?'tarif historique communiqué':'tarif indicatif communiqué')+corepSource+'. À confirmer sur devis.';
    corepQuote.textContent=corepMessage;

    const dc = document.getElementById('dropcom-estimate');
    if (dc) dc.textContent = waiting?'Dropcom : en attente du calcul des pages du fichier.': !dropcomAllowed?'PDF incompatible avec les exigences Dropcom.': !dropcomCompatible
      ? 'Dropcom : tarifs reçus pour un livre A5 broché, intérieur noir et blanc sur offset 80 g uniquement ; demandez un devis pour une autre configuration.'
      : window.DropcomPricing ? window.DropcomPricing.describe(window.DropcomPricing.estimate(dropcom,dropcomPages,quantity)) : 'Dropcom : simulateur indisponible, demandez un devis.';
    if(dropcomQuote)dropcomQuote.textContent=(validPages||waiting)?dc?.textContent:'Estimation personnalisée : renseignez le nombre de pages et le tirage ci-dessus.';
    const bookelisSelected=provider()==='bookelis';
    const bookelisPages=bookelisSelected?pages:(variants.bookelis||pages);
    const bookelisCompatible=bookelisSelected||(trimInput.value==='a5'&&stockInput?.value==='offset80'&&bindingInput?.value==='paperback');
    const be=window.BookelisPricing;
    const bookelisResult=be&&allowed('bookelis')&&bookelisCompatible?be.estimate({
      pages:bookelisPages,quantity,format:trimInput.value,paper:stockInput?.value,binding:bindingInput?.value,color:'bw'
    }):null;
    const bookelisMessage=waiting?'Bookelis : en attente du calcul des pages du fichier.':
      !allowed('bookelis')?'PDF incompatible avec les exigences Bookelis.':
      !bookelisCompatible?'Bookelis : estimation disponible pour un A5 broché standard, N&B.':
      bookelisResult?be.describe(bookelisResult):'Bookelis : confirmez le prix sur le calculateur officiel.';
    if(bookelisQuote)bookelisQuote.textContent=bookelisMessage;
    if(bookelisSelected){
      if(bookelisResult?.kind!=='estimate'){
        reset(bookelisMessage);return;
      }
      total.textContent=money(bookelisResult.totalCents/100);unit.textContent=money(bookelisResult.unitCents/100);
      balance.textContent='Non applicable aux royalties Bookelis';
      status.textContent=bookelisMessage;
      description.textContent='Estimation indicative sur références du 28/12/2026, intérieur noir et blanc et couverture souple standard brillante supposés, hors transport. À confirmer chez Bookelis.';
      return;
    }
    if(provider()==='dropcom_metz'){
      const r=dropcomCompatible&&dropcomAllowed?window.DropcomPricing?.estimate(dropcom,dropcomPages,quantity):null;
      if(!r?.totalCents){
        total.textContent=unit.textContent=balance.textContent='—';
        status.textContent=dc?.textContent||'Devis nécessaire.';
        description.textContent='Aucun prix garanti ; demandez un devis à Dropcom.';
        return;
      }
      const cost=r.totalCents/100,perCopy=cost/quantity;
      total.textContent=money(cost);unit.textContent=money(perCopy);
      status.textContent=dc.textContent;
      description.textContent='Devis Dropcom du 9 novembre 2026 : TVA 5,5 % si applicable, hors transport, à confirmer.';
      const price=Number((priceInput?.value||'').trim().replace(',','.'));
      balance.textContent=priceInput?.value.trim()&&Number.isFinite(price)&&price>=0?money(price*.70-perCopy):'Saisissez un prix papier';
      return;
    }
    if (!Number.isInteger(pages) || pages < 1 || pages > 5000) {
      reset('Renseignez une estimation du nombre de pages, ou générez votre aperçu pour reprendre le nombre exact.');
      return;
    }
    if (hasComputed && !variants.corep_metz && trimInput.value !== 'a5') {
      reset('Comparaison Corep indisponible : votre composition Bookelis n’est pas en A5. Recomposez en A5 pour obtenir un devis comparable.');
      return;
    }
    if (hasComputed && !variants.corep_metz && bindingInput?.value !== 'paperback') {
      reset('La grille Corep concerne uniquement le livre broché (dos carré collé).');
      return;
    }
    if (hasComputed && !variants.corep_metz && stockInput?.value !== 'offset80') {
      reset('La grille Corep concerne uniquement le papier offset blanc 80 g.');
      return;
    }
    if(!corepAllowed){reset('PDF incompatible avec les exigences Corep.');return;}
    if (!corepAvailable) {
      reset(corepMessage);
      return;
    }
    const grid=corepResult.grid;
    const lo=corepResult.minCents/100,hi=corepResult.maxCents/100;
    const [unitLo,unitHi]=window.CorepPricing.unitBounds(corepResult);
    total.textContent=corepTotal;
    unit.textContent=corepResult.kind==='exact'?money(lo/quantity):corepRange(unitLo,unitHi);
    status.textContent=corepMessage;
    description.textContent=(grid.historical?'Référence historique Corep Metz (octobre 2026) : tarif non actualisé. ':'Source : '+grid.printer+'. ')+(corepResult.kind==='range'?'Fourchette calculée à partir des coûts unitaires et totaux des paliers voisins ; elle ne garantit pas le prix réel. ':'')+'BAT, frais annexes et livraison non compris. Demandez un devis.';
    const price = Number((priceInput?.value||'').trim().replace(',', '.'));
    balance.textContent=priceInput?.value.trim()&&Number.isFinite(price)&&price>=0
      ? (corepResult.kind==='exact'?money(price*.70-lo/quantity):corepRange(price*.70-unitHi,price*.70-unitLo)) : 'Saisissez un prix papier';
  };
  providerInputs.forEach(el => el.addEventListener('change',syncProvider));
  trimInput?.addEventListener('change',()=>{restorePages();render();});
  bindingInput?.addEventListener('change',render);
  stockInput?.addEventListener('change',render);
  manualInput?.addEventListener('input',()=>{
    if(!manualInput.readOnly&&!hasManuscript())manualPages=manualInput.value;
    render();
  });
  manuscriptInputs.forEach(input=>input.addEventListener('change',render));
  const syncInitialQuantity=event=>{
    quantityInput.value=initialQuantity.value;
    quantityInput.dispatchEvent(new Event(event.type,{bubbles:true}));
  };
  initialQuantity?.addEventListener('input',syncInitialQuantity);
  initialQuantity?.addEventListener('change',syncInitialQuantity);
  [pagesInput,quantityInput,priceInput].forEach(el => {if (!el)return;el.addEventListener('input',render);el.addEventListener('change',render);});
  window.addEventListener('focus',()=>{restorePages();render();});
  window.addEventListener('storage',e=>{if(e.key===storageKey){restorePages();render();}});
  syncProvider();
})();


