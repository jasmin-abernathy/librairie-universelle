'use strict';
/**
 * Capture et vérification géométrique du parcours papier en navigateur local.
 * Aucun manuscrit envoyé et aucune commande passée.
 */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {spawn,spawnSync}=require('node:child_process');
const root=path.resolve(__dirname,'..');
const out=path.join(root,'test-artifacts','paper-provider');
const sleep=ms=>new Promise(resolve=>setTimeout(resolve,ms));

function browserExecutable(){
  for(const candidate of [process.env.CHROME_BIN,'google-chrome','google-chrome-stable','chromium','chromium-browser'].filter(Boolean)){
    const resolved=candidate.includes('/')?candidate:spawnSync('which',[candidate],{encoding:'utf8'}).stdout.trim();
    if(resolved&&fs.existsSync(resolved))return resolved;
  }
  throw Error('Chromium/Chrome introuvable : contrôle navigateur non réalisé.');
}
async function waitFor(fn,label,limit=12000){
  const start=Date.now();
  while(Date.now()-start<limit){
    const result=await Promise.resolve().then(fn).catch(()=>null);
    if(result)return result;
    await sleep(150);
  }
  throw Error('Délai dépassé : '+label);
}
let server,chrome,ws,profile,work,sequence=0;
const pending=new Map();
function send(method,params={}){
  const id=++sequence;
  return new Promise((resolve,reject)=>{
    const timer=setTimeout(()=>{pending.delete(id);reject(Error('Commande Chrome expirée : '+method));},9000);
    pending.set(id,{resolve:v=>{clearTimeout(timer);resolve(v);},reject:e=>{clearTimeout(timer);reject(e);}});
    ws.send(JSON.stringify({id,method,params}));
  });
}
async function evaluate(expression){
  const data=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
  if(data.exceptionDetails)throw Error('Erreur JavaScript : '+data.exceptionDetails.text);
  return data.result?.value;
}
async function run(){
  assert.equal(typeof WebSocket,'function','Node.js avec WebSocket requis.');
  fs.mkdirSync(out,{recursive:true});
  const binary=browserExecutable();
  work=fs.mkdtempSync(path.join(os.tmpdir(),'librairie-test-'));
  profile=fs.mkdtempSync(path.join(os.tmpdir(),'librairie-chrome-'));
  const site='http://127.0.0.1:8239/autoedition.php?partie=paper';
  const phpLog=path.join(work,'php-server.log');
  const phpLogFd=fs.openSync(phpLog,'a');
  server=spawn('php',['-S','127.0.0.1:8239','-t','public'],{
    cwd:root,stdio:['ignore',phpLogFd,phpLogFd],detached:process.platform!=='win32',
    env:{...process.env,PHP_CLI_SERVER_WORKERS:'4',APP_ENV:'testing',SELF_PUBLISHING_ENABLED:'1',
      DATABASE_PATH:path.join(work,'app.sqlite'),STORAGE_PATH:path.join(work,'storage')}
  });
  fs.closeSync(phpLogFd);
  await waitFor(async()=>{const r=await fetch(site);return r.ok;},'serveur PHP');
  chrome=spawn(binary,['--headless=new','--no-sandbox','--disable-gpu',
    '--disable-dev-shm-usage','--remote-allow-origins=*','--remote-debugging-port=0',
    '--user-data-dir='+profile,'about:blank'],{stdio:'ignore'});
  const file=path.join(profile,'DevToolsActivePort');
  await waitFor(()=>fs.existsSync(file),'lancement de Chromium');
  const port=Number(fs.readFileSync(file,'utf8').split('\n')[0]);
  const targets=await (await fetch('http://127.0.0.1:'+port+'/json/list')).json();
  const page=targets.find(item=>item.type==='page');
  assert(page,'Onglet Chrome indisponible');
  ws=new WebSocket(page.webSocketDebuggerUrl);
  const browserErrors=[];
  ws.addEventListener('message',event=>{
    let data;try{data=JSON.parse(String(event.data));}catch{return;}
    if(['Log.entryAdded','Runtime.exceptionThrown','Network.loadingFailed'].includes(data.method))browserErrors.push({method:data.method,params:data.params});
    const task=pending.get(data.id);
    if(!task)return;
    pending.delete(data.id);
    if(data.error)task.reject(Error(data.error.message||'Erreur CDP'));
    else task.resolve(data.result);
  });
  await new Promise((resolve,reject)=>{
    ws.addEventListener('open',resolve,{once:true});
    ws.addEventListener('error',reject,{once:true});
  });
  await send('Page.enable');
  await send('Runtime.enable');
  await send('Log.enable');
  await send('Network.enable');

  // Charte : les six liens restent accessibles, en colonne sur mobile et
  // dans un sommaire latéral sur grand écran. Captures du vrai PHP et CSS.
  await send('Emulation.setDeviceMetricsOverride',{width:375,height:900,deviceScaleFactor:1,mobile:true});
  await send('Page.navigate',{url:'http://127.0.0.1:8239/charte-publication.php'});
  await waitFor(async()=>evaluate("Boolean(document.readyState==='complete' && document.querySelector('.charter-toc') && [...document.styleSheets].some(s=>s.href?.includes('publication-charter.css?v=20261228-1')))"),'charte éditoriale et CSS',18000);
  for(const width of [320,375,390,430,768,1280]){
    await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});
    await sleep(180);
    const state=await evaluate(`(()=>{
      const box=e=>{const r=e.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width,height:r.height}};
      const nav=document.querySelector('.charter-toc'),reading=document.querySelector('.charter-reading');
      return {viewport:document.documentElement.clientWidth,windowWidth:window.innerWidth,overflow:document.documentElement.scrollWidth-document.documentElement.clientWidth,
        nav:box(nav),reading:box(reading),position:getComputedStyle(nav).position,
        sections:[...document.querySelectorAll('.charter-text section')].map(box),
        links:[...nav.querySelectorAll('a')].map(a=>({box:box(a),target:!!document.querySelector(a.hash),decoration:getComputedStyle(a).textDecorationLine,overflow:a.scrollWidth-a.clientWidth}))};
    })()`);
    assert(state.overflow<=2&&Math.abs(state.windowWidth-width)<=2,'Largeur de charte '+width+' : '+JSON.stringify(state));
    assert(state.links.length===6&&state.sections.length===6&&state.links.every(a=>a.target&&a.box.height>=44&&a.box.width>=44&&a.decoration==='none'&&a.overflow<=2),'Navigation charte '+width+' : '+JSON.stringify(state));
    assert([state.nav,state.reading,...state.sections,...state.links.map(a=>a.box)].every(b=>b.left>=-2&&b.right<=state.viewport+2),'Débordement charte '+width+' : '+JSON.stringify(state));
    if(width<=820)assert(state.nav.bottom<=state.reading.top+2&&state.position==='static','Sommaire mobile doit précéder les sections');
    else assert(state.nav.right<=state.reading.left+2&&state.position==='sticky','Sommaire desktop doit rester latéral');
    await evaluate("window.scrollTo({top:0,behavior:'instant'})");
    const full=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
    fs.writeFileSync(path.join(out,'charte-'+width+'.png'),Buffer.from(full.data,'base64'));
    await evaluate("document.querySelector('.charter-toc').scrollIntoView({block:'start',behavior:'instant'})");
    const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
    fs.writeFileSync(path.join(out,'charte-sommaire-'+width+'.png'),Buffer.from(shot.data,'base64'));
    console.log('Charte '+width+' px : six liens, cibles tactiles, aucune largeur débordante.');
  }
  await evaluate("document.querySelector('.charter-toc a[href=\"#refus\"]').click()");
  await waitFor(async()=>evaluate("location.hash==='#refus' && getComputedStyle(document.getElementById('refus')).outlineStyle==='solid'"),'ancre de la charte');
  await send('Emulation.setDeviceMetricsOverride',{width:375,height:900,deviceScaleFactor:1,mobile:true});
  await send('Page.navigate',{url:site});
  await waitFor(async()=>evaluate(
    "Boolean(document.querySelector('#paper-wizard') && document.querySelector('#local-printers-title') && document.querySelector('#bookelis-path-title') && document.querySelector('#print-paper-stock'))"
  ),'initialisation de l’assistant',18000);
  // Un vrai DOCX minimal, synthétique : l'import et la conversion A5 précèdent le choix de l'imprimeur.
  const docx=path.join(work,'premiere-etape.docx');
  const chapter=title=>'<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>'+title+'</w:t></w:r></w:p>'+Array.from({length:36},()=>'<w:p><w:r><w:t>Ce manuscrit fictif permet de vérifier la mise en page A5 avant de choisir un imprimeur. Les pages sont composées en recto verso et les numéros doivent correspondre au sommaire final.</w:t></w:r></w:p>').join('');
  const xml='<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'+chapter('Chapitre un')+chapter('Chapitre deux')+'</w:body></w:document>';
  const make=spawnSync('php',['-r','$z=new ZipArchive();if($z->open($argv[1],ZipArchive::CREATE)!==true)exit(1);$z->addFromString("[Content_Types].xml","<Types/>");$z->addFromString("word/document.xml",$argv[2]);$z->close();',docx,xml]);
  assert.equal(make.status,0,'Fixture DOCX impossible');
  const initial=await evaluate(`(()=>{const a=document.querySelector('#paper-wizard-step-0'),b=document.querySelector('#paper-wizard-step-1');return !a.hidden&&b.hidden&&b.contains(document.querySelector('#paper-printer-step'))&&a.contains(document.querySelector('#paper-first-preview-button'))&&a.contains(document.querySelector('#print-layout-settings'));})()`);
  assert(initial,'Import et choix imprimeur doivent être deux écrans distincts.');
  await send('DOM.enable');
  const dom=await send('DOM.getDocument');
  const upload=await send('DOM.querySelector',{nodeId:dom.root.nodeId,selector:'#paper-book-upload'});
  await send('DOM.setFileInputFiles',{nodeId:upload.nodeId,files:[docx]});
  try {
    await waitFor(async()=>evaluate(`(()=>{const n=Number(document.querySelector('#print-estimate-pages').value);return n>0&&document.querySelector('#print-manual-pages').readOnly&&!document.querySelector('#paper-first-preview').hidden;})()`),'pagination A5 du vrai DOCX',60000);
  } catch(e) {
    console.error('DIAGNOSTIC_PAGINATION='+JSON.stringify(await evaluate(`(()=>{const f=document.querySelector('#paper-wizard-pagination-frame');let frame={};try{frame={url:f.contentDocument?.URL,readyState:f.contentDocument?.readyState,scripts:[...f.contentDocument?.scripts||[]].map(s=>s.src),status:f.contentDocument?.querySelector('#render-status')?.textContent,error:f.contentDocument?.querySelector('.error-box')?.textContent,paged:!!f.contentWindow?.Paged,chapters:f.contentDocument?.querySelectorAll('.pagedjs_page .chapter').length};}catch{}return {status:document.querySelector('#paper-wizard-analysis')?.textContent,files:document.querySelector('input[name=office_manuscript]')?.files.length,unified:document.querySelector('#paper-book-upload')?.files.length,frame};})()`)));
    console.error('DIAGNOSTIC_BROWSER='+JSON.stringify(browserErrors.slice(-20)));
    console.error('DIAGNOSTIC_SERVER='+fs.readFileSync(phpLog,'utf8').slice(-6500));
    throw e;
  }
  await evaluate("document.querySelector('#paper-first-preview-button').click()");
  await waitFor(async()=>evaluate(`(()=>{const f=document.querySelector('#paper-wizard-first-frame');try{return !f.hidden&&f.contentDocument?.body?.dataset.printTrim==='a5'&&!!f.contentDocument.querySelector('.folio-verified');}catch{return false;}})()`),'aperçu A5 dès le premier écran',30000);
  const folios=await evaluate(`(()=>{const d=document.querySelector('#paper-wizard-first-frame').contentDocument;const pages=[...d.querySelectorAll('.pagedjs_page')];const entries=[...d.querySelectorAll('.toc-list a')].map(a=>{const id=a.getAttribute('href').slice(1);const page=pages.find(x=>[...x.querySelectorAll('.chapter[id],.chapter[data-id]')].some(c=>(c.id||c.dataset.id)===id&&c.textContent.trim()));return {label:a.querySelector('.toc-page-number')?.textContent,page:page?.dataset.folio,side:page?.dataset.folioSide,hidden:!page?.querySelector('.print-folio')};});const visible=pages.flatMap((p,i)=>{const f=p.querySelector('.print-folio');if(!f)return [];const b=p.querySelector('.pagedjs_pagebox').getBoundingClientRect(),r=f.getBoundingClientRect(),side=(i+1)%2?'right':'left';return [{side,actual:p.dataset.folioSide,text:f.textContent,correct:f.classList.contains('print-folio-'+side)&&((r.left+r.right)/2<(b.left+b.right)/2)===(side==='left')}];});const b=pages[0]?.querySelector('.pagedjs_pagebox')?.getBoundingClientRect();return {entries,visible,pages:pages.length,width:b?.width,height:b?.height};})()`);
  assert(folios.width>=550&&folios.width<=595&&folios.height>=780&&folios.height<=835&&folios.entries.length===2&&folios.entries[0].label==='1'&&folios.entries.every(e=>e.label===e.page&&e.side==='right'&&e.hidden)&&folios.visible.some(f=>f.side==='left')&&folios.visible.some(f=>f.side==='right')&&folios.visible.every(f=>f.correct&&f.side===f.actual&&f.text),JSON.stringify(folios));
  const earlyBox=await evaluate("(()=>{const f=document.querySelector('#paper-wizard-first-frame'),r=f.getBoundingClientRect();return r.width>100&&r.height>=400&&r.right<=document.documentElement.clientWidth+3;})()");
  assert(earlyBox,'L’aperçu A5 doit être lisible dans le premier écran mobile.');
  const sequence=await evaluate(`(()=>{const p=document.querySelector('#print-manual-pages'),n=p.value;document.querySelector('.paper-wizard-footer .paper-wizard-primary').click();return {number:n,visible:!document.querySelector('#paper-wizard-step-1').hidden,locked:p.readOnly,retained:p.value===n};})()`);
  assert(sequence.visible&&sequence.locked&&sequence.retained&&Number(sequence.number)>0,JSON.stringify(sequence));
  const prepared=await evaluate(`(()=>{const counts=JSON.parse(document.querySelector('#print-cost-estimator').dataset.variantCounts||'{}');const frame=document.querySelector('#paper-variant-dropcom_metz');const d=frame?.contentDocument,box=d?.querySelector('.pagedjs_pagebox')?.getBoundingClientRect();const before=frame?.contentDocument;document.querySelector('[name=print_provider][value=dropcom_metz]').click();const count=document.querySelector('#print-estimate-pages').value;document.querySelector('#paper-variant-review').click();return {counts,count,unchanged:before===frame?.contentDocument,shown:!frame.classList.contains('paper-variant-offstage'),format:d?.body.dataset.printProvider,width:box?.width,height:box?.height};})()`);
  assert(prepared.counts.corep_metz>0&&prepared.counts.dropcom_metz>0&&prepared.counts.bookelis>0&&prepared.counts.dropcom_metz%2===0&&Number(prepared.count)===prepared.counts.dropcom_metz&&prepared.unchanged&&prepared.shown&&prepared.format==='dropcom_metz'&&prepared.width>=575&&prepared.width<=595&&prepared.height>=805&&prepared.height<=830,JSON.stringify(prepared));
  await evaluate("document.querySelector('[name=print_provider][value=corep_metz]').click()");

  await evaluate("document.querySelector('.paper-wizard-footer .paper-wizard-secondary').click();document.querySelector('#paper-remove-file').click();document.querySelector('.paper-wizard-footer .paper-wizard-primary').click()");
  assert(await evaluate("!document.querySelector('#paper-wizard-step-1').hidden&&!document.querySelector('#print-manual-pages').readOnly"),'Comparaison sans fichier accessible sur le deuxième écran.');
  // Le moteur serveur est testé séparément avec des PDF réels ; ici on vérifie
  // que son rapport est utilisé pour désactiver les imprimeurs non compatibles.
  await evaluate(`(()=>{document.querySelector('.paper-wizard-footer .paper-wizard-secondary').click();window.__originalPdfFetch=window.fetch;window.fetch=(url,...args)=>String(url)==='/analyser-pdf.php'?Promise.resolve(new Response(JSON.stringify({pages:4,checked_pages:4,width_mm:148,height_mm:210,media_width_mm:148,media_height_mm:210,trim:'a5',mixed_sizes:false,rotated_pages:0,corep_eligible:true,dropcom_eligible:false,bookelis_eligible:true}),{status:200,headers:{'Content-Type':'application/json'}})):window.__originalPdfFetch(url,...args);const dt=new DataTransfer();dt.items.add(new File(['%PDF-1.4 fixture'],'interieur.pdf',{type:'application/pdf'}));const upload=document.querySelector('#paper-book-upload');upload.files=dt.files;upload.dispatchEvent(new Event('change',{bubbles:true}));})()`);
  await waitFor(async()=>evaluate("!document.querySelector('#paper-pdf-report').hidden&&document.querySelector('#print-manual-pages').value==='4'"),'rapport du PDF importé');
  const native=await evaluate(`(()=>{const report=document.querySelector('#paper-pdf-report').textContent;document.querySelector('.paper-wizard-footer .paper-wizard-primary').click();return {report,step:!document.querySelector('#paper-wizard-step-1').hidden,dropcom:document.querySelector('[name=print_provider][value=dropcom_metz]').disabled,corep:document.querySelector('[name=print_provider][value=corep_metz]').disabled,bookelis:document.querySelector('[name=print_provider][value=bookelis]').disabled,locked:document.querySelector('#print-manual-pages').readOnly,quote:document.querySelector('#printer-dropcom-quote').textContent};})()`);
  assert(native.step&&native.dropcom&&!native.corep&&!native.bookelis&&native.locked&&native.report.includes('4 / 4')&&native.quote.includes('incompatible'),JSON.stringify(native));
  await evaluate("window.fetch=window.__originalPdfFetch;delete window.__originalPdfFetch;document.querySelector('.paper-wizard-footer .paper-wizard-secondary').click();document.querySelector('#paper-remove-file').click();document.querySelector('.paper-wizard-footer .paper-wizard-primary').click()");
  assert(await evaluate("!document.querySelector('[name=print_provider][value=dropcom_metz]').disabled&&!document.querySelector('#print-manual-pages').readOnly"),'Le retrait du PDF rétablit les choix et la saisie manuelle.');
  const describe="(()=>{"+
    "const a=document.querySelector('.paper-provider-group-local');"+
    "const b=document.querySelector('.paper-provider-group-pod');"+
    "const box=e=>{const r=e.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width}};"+
    "const visible=e=>!!e&&getComputedStyle(e).display!=='none'&&getComputedStyle(e).visibility!=='hidden'&&e.getClientRects().length>0;"+
    "const radios=[...document.querySelectorAll('input[name=\"print_provider\"]')];"+
    "return {viewport:document.documentElement.clientWidth,hscroll:document.documentElement.scrollWidth-document.documentElement.clientWidth,"+
    "wizard:visible(document.querySelector('#paper-wizard')),local:visible(a),pod:visible(b),"+
    "localBox:box(a),podBox:box(b),cards:radios.length,duplicateSelector:!!document.querySelector('#wizard-provider'),"+
    "offenders:[...document.querySelectorAll('body *')].filter(e=>{const r=e.getBoundingClientRect();return r.right>document.documentElement.clientWidth+6&&r.left>=0&&getComputedStyle(e).display!=='none'&&getComputedStyle(e).visibility!=='hidden'}).sort((x,y)=>y.getBoundingClientRect().right-x.getBoundingClientRect().right).slice(0,15).map(e=>({tag:e.tagName.toLowerCase(),id:e.id,cls:String(e.className).slice(0,90),left:Math.round(e.getBoundingClientRect().left),right:Math.round(e.getBoundingClientRect().right),width:Math.round(e.getBoundingClientRect().width)}))};"+
  "})()";
  for(const width of [320,375,390,430,768,1280]){
    await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});
    await sleep(200);
    const state=await evaluate(describe);
    if(width===320)console.log('DIAGNOSTIC_MOBILE='+JSON.stringify(state));
    await evaluate("document.querySelector('.paper-provider-paths').scrollIntoView({block:'start',behavior:'instant'})");
    await sleep(80);
    // La carte Dropcom ne contient plus de grille : vérifier le texte et les limites.
    const dropcom=await evaluate(`(()=>{const card=document.querySelector('.dropcom-card'),r=card.getBoundingClientRect();return {table:!!card.querySelector('table'),text:card.textContent,left:r.left,right:r.right,hscroll:document.documentElement.scrollWidth-document.documentElement.clientWidth};})()`);
    assert(!dropcom.table&&dropcom.text.includes('Estimation personnalisée')&&dropcom.left>=-3&&dropcom.right<=width+3&&dropcom.hscroll<=3,'Carte Dropcom hors largeur ou grille résiduelle : '+JSON.stringify(dropcom));
    await evaluate("document.querySelector('.paper-provider-paths').scrollIntoView({block:'start',behavior:'instant'})");
    if([320,430,1280].includes(width)){
      const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
      fs.writeFileSync(path.join(out,'selection-'+width+'.png'),Buffer.from(shot.data,'base64'));
    }
    assert(state.wizard&&state.local&&state.pod,'Les deux parcours doivent être visibles à '+width+' px');
    assert.equal(state.cards,3,'Un choix radio unique par prestataire est attendu.');
    assert.equal(state.duplicateSelector,false,'Sélecteur redondant détecté.');
    assert(state.hscroll<=3,'Débordement horizontal global à '+width+' px : '+state.hscroll);
    assert(state.localBox.left>=-3&&state.podBox.left>=-3&&
      state.localBox.right<=width+3&&state.podBox.right<=width+3,
      'Cartes hors largeur à '+width+' px : '+JSON.stringify(state));
    if(width<800)assert(state.localBox.bottom<=state.podBox.top+4,'Groupes mobiles non empilés');
    else assert(Math.abs(state.localBox.top-state.podBox.top)<5,'Groupes desktop non alignés');
    console.log('UI '+width+' px : cartes visibles et sans débordement');
  }
  // Saisie accessible avant import, sans fausse pagination ni passage à la fabrication.
  const manual=await evaluate(`(()=>{const p=document.querySelector('#print-manual-pages'),q=document.querySelector('#print-initial-quantity'),computed=document.querySelector('#print-estimate-pages');p.value='200';p.dispatchEvent(new Event('input',{bubbles:true}));q.value='10';q.dispatchEvent(new Event('change',{bubbles:true}));const quote=()=>document.querySelector('#printer-dropcom-quote').textContent;const first=quote(),corepBefore=document.querySelector('#printer-corep-quote').textContent;document.querySelector('[name=print_provider][value=dropcom_metz]').click();const after=quote(),corepAfter=document.querySelector('#printer-corep-quote').textContent;const manualOnly=computed.value==='',quantity=document.querySelector('#print-estimate-quantity').value;computed.value='300';computed.dispatchEvent(new Event('input',{bubbles:true}));const auto=p.readOnly&&p.value==='300'&&quote().includes('141,30');computed.value='';computed.dispatchEvent(new Event('input',{bubbles:true}));const restored=!p.readOnly&&p.value==='200'&&quote().includes('113,68');p.value='';p.dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('[name=print_provider][value=corep_metz]').click();return {first,after,corepBefore,corepAfter,manualOnly,quantity,auto,restored,visible:p.getBoundingClientRect().width>0};})()`);
  assert(manual.first.includes('113,68')&&manual.after.includes('113,68')&&manual.corepBefore===manual.corepAfter&&manual.manualOnly&&manual.quantity==='10'&&manual.auto&&manual.restored&&manual.visible,JSON.stringify(manual));
  // Un tirage libre doit être synchronisé et repris dans le prix de vente conseillé.
  const corepIntermediate=await evaluate(`(()=>{
    const $=id=>document.getElementById(id);
    const set=(el,v)=>{el.value=String(v);el.dispatchEvent(new Event('input',{bubbles:true}));};
    document.querySelector('[name=print_provider][value=corep_metz]').click();
    set($('print-manual-pages'),160);set($('print-initial-quantity'),25);
    const card=$('printer-corep-quote').textContent;
    set($('print-estimate-pages'),160);
    const total=$('print-estimate-total').textContent,unit=$('print-estimate-unit').textContent;
    const origin=$('wizard-price-origin').textContent,advice=$('wizard-price-public').textContent;
    const direct=$('wizard-price-direct').textContent,shop=$('wizard-price-shop').textContent;
    const synced=$('print-estimate-quantity').value==='25';
    set($('print-estimate-quantity'),101);
    const outside=$('print-estimate-total').textContent==='—'&&$('wizard-apply-price').disabled;
    set($('print-estimate-pages'),'');set($('print-manual-pages'),'');set($('print-initial-quantity'),10);
    return {card,total,unit,origin,advice,direct,shop,synced,outside};
  })()`);
  const noSpaces=s=>s.replace(/\s/g,'');
  assert(corepIntermediate.synced&&corepIntermediate.outside&&corepIntermediate.card.includes('fourchette')&&
    noSpaces(corepIntermediate.total).includes('210,01€à291,51€')&&noSpaces(corepIntermediate.unit).includes('8,40€à11,67€')&&
    corepIntermediate.origin.includes('coût haut')&&noSpaces(corepIntermediate.advice).includes('23,00€')&&
    corepIntermediate.direct.includes('à')&&corepIntermediate.shop.includes('à'),JSON.stringify(corepIntermediate));
  const locked=await evaluate(`(()=>{const p=document.querySelector('#print-manual-pages'),f=document.querySelector('input[name=office_manuscript]'),actual=document.querySelector('#print-estimate-pages');p.value='200';p.dispatchEvent(new Event('input',{bubbles:true}));const dt=new DataTransfer();dt.items.add(new File(['fixture'],'livre.docx'));f.files=dt.files;f.dispatchEvent(new Event('change',{bubbles:true}));const pending=p.readOnly&&p.value===''&&document.querySelector('#printer-dropcom-quote').textContent.includes('en attente');actual.value='120';actual.dispatchEvent(new Event('input',{bubbles:true}));const computed=p.readOnly&&p.value==='120';document.querySelector('#paper-remove-file').click();const unlocked=!p.readOnly&&p.value==='200'&&actual.value==='';p.value='';p.dispatchEvent(new Event('input',{bubbles:true}));return {pending,computed,unlocked};})()`);
  assert(locked.pending&&locked.computed&&locked.unlocked,JSON.stringify(locked));
  const dropcomSelection=await evaluate(`(()=>{const radio=document.querySelector('[name=print_provider][value=dropcom_metz]');radio.click();const pages=document.querySelector('#print-estimate-pages');pages.value='200';pages.dispatchEvent(new Event('input',{bubbles:true}));const qty=document.querySelector('#print-estimate-quantity');qty.value='10';qty.dispatchEvent(new Event('change',{bubbles:true}));return {checked:radio.checked,trim:document.querySelector('#print-trim-size').value,paper:document.querySelector('#print-paper-stock').value,bleed:document.querySelector('[name=print_bleed_mm]').value,total:document.querySelector('#print-estimate-total').textContent,link:document.querySelector('#wizard-dropcom-handoff').getAttribute('href'),kitHidden:document.querySelector('#wizard-build-kit').closest('section').hidden,paperFixed:!document.querySelector('#paper-stock-fixed').hidden&&document.querySelector('#paper-stock-choice').hidden};})()`);
  assert(dropcomSelection.checked&&dropcomSelection.trim==='a5'&&dropcomSelection.paper==='offset80'&&dropcomSelection.bleed==='3'&&dropcomSelection.total.includes('113,68')&&dropcomSelection.link.includes('pages=200&quantity=10')&&dropcomSelection.kitHidden&&dropcomSelection.paperFixed,JSON.stringify(dropcomSelection));
  const bookelis=await evaluate("(()=>{const radio=document.querySelector('input[name=\"print_provider\"][value=\"bookelis\"]');"+
    "radio.click();const options=[...document.querySelectorAll('#print-paper-stock option[data-bookelis-paper]')];"+
    "return {checked:radio.checked,options:options.length,enabled:options.some(x=>!x.disabled),"+
    "corepEnabled:!document.querySelector('input[name=\"print_provider\"][value=\"corep_metz\"]').disabled,paperChoice:!document.querySelector('#paper-stock-choice').hidden&&document.querySelector('#paper-stock-fixed').hidden}})()");
  assert(bookelis.checked&&bookelis.options>=3&&bookelis.enabled&&bookelis.corepEnabled&&bookelis.paperChoice,
    'Sélection Bookelis ou options papier incorrectes.');
  console.log('Sélection Bookelis : options papier accessibles, Corep préservé');
  const be=await evaluate(`(()=>{
    const change=(element,value,event='change')=>{element.value=String(value);element.dispatchEvent(new Event(event,{bubbles:true}));};
    const pages=document.querySelector('#print-estimate-pages'),qty=document.querySelector('#print-estimate-quantity'),stock=document.querySelector('#print-paper-stock');
    change(document.querySelector('#print-trim-size'),'a5');change(document.querySelector('[name=print_binding]'),'paperback');change(stock,'offset80');
    change(pages,200,'input');change(qty,25);
    const total=document.querySelector('#print-estimate-total').textContent;
    const card=document.querySelector('#printer-bookelis-quote').textContent;
    change(stock,'olin90');const unsupported=document.querySelector('#print-estimate-total').textContent;
    change(stock,'offset80');
    return {total,card,unsupported};
  })()`);
  assert(be.total.includes('189,25')&&be.card.includes('7,57')&&be.unsupported==='—',JSON.stringify(be));
  // Montants TTC indépendants des données de production, tirés des 12 paliers du devis.
  const expected=[[3528,9158,33026,63148],[3748,11368,43304,83692],[4023,14130,56142,109379]];
  const estimates=await evaluate(`(()=>{
    const change=(element,value,event='change')=>{element.value=String(value);element.dispatchEvent(new Event(event,{bubbles:true}));};
    const pages=document.querySelector('#print-estimate-pages'),qty=document.querySelector('#print-estimate-quantity'),
      trim=document.querySelector('#print-trim-size'),binding=document.querySelector('[name=print_binding]'),
      stock=document.querySelector('#print-paper-stock'),estimate=document.querySelector('#dropcom-estimate');
    const result=()=>estimate.textContent;
    change(trim,'a5');change(binding,'paperback');change(stock,'offset80');
    const prices=[120,200,300].map(p=>[1,10,50,100].map(q=>{change(pages,p,'input');change(qty,q);return result();}));
    change(qty,30);const outsideQty=result();
    change(qty,10);change(pages,121,'input');const outsidePages=result();
    change(pages,80,'input');const projection=result();
    change(pages,120,'input');change(stock,'olin90');const wrongStock=result();
    change(stock,'offset80');change(binding,'hardcover');const wrongBinding=result();
    change(binding,'paperback');change(trim,'a4');const wrongFormat=result();
    change(trim,'a5');change(stock,'olin90');
    document.querySelector('input[name=print_provider][value=corep_metz]').click();
    const returnToCorep=result();
    document.querySelector('input[name=print_provider][value=bookelis]').click();
    return {prices,projection,outsideQty,outsidePages,wrongStock,wrongBinding,wrongFormat,returnToCorep};
  })()`);
  const normalize=s=>s.replace(/\s/g,'');
  const currency=c=>normalize(new Intl.NumberFormat('fr-FR',{style:'currency',currency:'EUR'}).format(c/100));
  for(let p=0;p<3;p++)for(let q=0;q<4;q++){
    const price=currency(expected[p][q]);
    assert(normalize(estimates.prices[p][q]).includes(price),'Montant Dropcom simulateur incorrect : '+estimates.prices[p][q]);
  }
  for(const value of [estimates.outsideQty,estimates.outsidePages])assert(value.includes('interpolation')&&value.includes('TTC estimés'),value);
  assert(estimates.outsidePages.includes('page blanche')&&estimates.projection.includes('projection hors plage cotée'));
  for(const value of [estimates.wrongStock,estimates.wrongBinding,estimates.wrongFormat])assert(value.includes('uniquement')&&!value.includes('TTC estimés'),value);
  assert(normalize(estimates.returnToCorep).includes(currency(9158)),'Le devis doit revenir lorsque Corep impose le papier 80 g.');
  console.log('Dropcom : 12 tarifs TTC, paliers non cotés, papiers, reliures, formats et retour Corep vérifiés.');

  // Cette vérification se limite à présenter l'étape Couverture après injection
  // d'un total de pages de test ; elle ne simule ni un PDF interior ni un upload réel.
  const shown=await evaluate("(()=>{"+
    "const count=document.querySelector('#print-estimate-pages');"+
    "count.value='120';count.dispatchEvent(new Event('input',{bubbles:true}));"+
    "document.querySelectorAll('.paper-wizard-screen').forEach(e=>e.hidden=true);"+
    "const screen=document.querySelector('#paper-wizard-step-2');if(screen)screen.hidden=false;"+
    "const section=document.querySelector('#paper-bookelis-cover-step');if(section)section.hidden=false;"+
    "return {screen:!!screen,section:!!section,pages:document.querySelector('#bookelis-guide-pages')?.textContent,"+
    "template:!!document.querySelector('#bookelis-template-pdf'),"+
    "exportDisabled:document.querySelector('#spread-download')?.disabled}})()");
  assert(shown.screen&&shown.section&&shown.template&&shown.exportDisabled,
    'Couverture Bookelis : import du gabarit et verrouillage de l’export requis.');
  assert.equal(shown.pages,'120 pages','Aide Bookelis doit afficher la pagination calculée.');
  for(const width of [320,430,1280]){
    await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});
    await sleep(150);
    const state=await evaluate("(()=>{const box=document.querySelector('.bookelis-guide');"+
      "const file=document.querySelector('.bookelis-template-import');"+
      "const visible=e=>e&&getComputedStyle(e).display!=='none'&&e.getClientRects().length>0;"+
      "const a=box.getBoundingClientRect(),b=file.getBoundingClientRect();"+
      "return {hscroll:document.documentElement.scrollWidth-document.documentElement.clientWidth,"+
      "guide:visible(box),upload:visible(file),guideLeft:a.left,guideRight:a.right,"+
      "uploadLeft:b.left,uploadRight:b.right,disabled:document.querySelector('#spread-download').disabled}})()");
    await evaluate("document.querySelector('.bookelis-guide').scrollIntoView({block:'start',behavior:'instant'})");
    await sleep(70);
    const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
    fs.writeFileSync(path.join(out,'bookelis-guide-'+width+'.png'),Buffer.from(shot.data,'base64'));
    assert(state.guide&&state.upload&&state.disabled,
      'Guide et import obligatoire visibles, export verrouillé à '+width+' px.');
    assert(state.hscroll<=3&&state.guideLeft>=-3&&state.guideRight<=width+3&&
      state.uploadLeft>=-3&&state.uploadRight<=width+3,
      'Débordement du guide Bookelis à '+width+' px : '+JSON.stringify(state));

    console.log('Bookelis '+width+' px : guide et import accessibles, export verrouillé, sans débordement.');
  }

  // Après séparation UX : la présentation doit rester courte et la page de
  // comparaison contient le calculateur, les tarifs, l'impact social et écologique.
  await send('Page.navigate',{url:'http://127.0.0.1:8239/publier-et-lire-local.php'});
  await waitFor(async()=>evaluate(
    "Boolean(document.querySelector('#local-argument-title') && document.querySelector('#circuits') && document.querySelector('#librairies') && !document.querySelector('#amazon-local-calculator'))"
  ),'page courte droits et librairies',18000);
  for(const width of [320,375,390,430,768,1280]){
    await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});
    await sleep(180);
    const state=await evaluate("(()=>{"+
      "const section=document.querySelector('.local-bookstore-paths');"+
      "const options=document.querySelector('.local-channel-grid');"+
      "const page=document.querySelector('.local-argument-page');"+
      "const box=e=>{const b=e.getBoundingClientRect();return {left:b.left,right:b.right}};"+
      "return {scroll:document.documentElement.scrollWidth-document.documentElement.clientWidth,"+
      "rights:!!document.querySelector('#droits'),store:!!document.querySelector('#librairies'),"+
      "channels:options.children.length,calculator:!!document.querySelector('#amazon-local-calculator'),"+
      "boxes:[box(section),box(options),box(page)]};})()");
    assert(state.rights&&state.store&&state.channels===3&&!state.calculator,
      'Page courte : parcours de librairies ou séparation des outils incorrecte.');
    assert(state.scroll<=3,'Débordement de la page courte à '+width+' px : '+JSON.stringify(state));
    assert(state.boxes.every(b=>b.left>=-3&&b.right<=width+3),
      'Grille du parcours court hors viewport à '+width+' px : '+JSON.stringify(state));
    if([320,430,1280].includes(width)){
      await evaluate("document.querySelector('.local-argument-hero').scrollIntoView({block:'start',behavior:'instant'})");
      await sleep(60);
      const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
      fs.writeFileSync(path.join(out,'droits-local-'+width+'.png'),Buffer.from(shot.data,'base64'));
    }
    console.log('Parcours court '+width+' px : trois circuits et librairies, sans débordement.');
  }

  await send('Page.navigate',{url:'http://127.0.0.1:8239/comparer-diffusion-livre.php'});
  await waitFor(async()=>evaluate(
    "Boolean(document.querySelector('#detail-title') && document.querySelector('#amazon-local-calculator') && document.querySelector('#enjeux-sociaux') && document.querySelector('#ecologie'))"
  ),'guide détaillé KDP et enjeux sociaux',18000);
  for(const width of [320,375,390,430,768,1280]){
    await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});
    await sleep(180);
    await evaluate("document.querySelector('#exemple-papier').open=true");
    await sleep(80);
    const state=await evaluate("(()=>{"+
      "const form=document.querySelector('#amazon-local-calculator');"+
      "const social=document.querySelector('.local-social-grid');"+
      "const table=document.querySelector('#exemple-papier .local-table-scroll');"+
      "const page=document.querySelector('.local-detail-page');"+
      "const box=e=>{const b=e.getBoundingClientRect();return {left:b.left,right:b.right}};"+
      "return {scroll:document.documentElement.scrollWidth-document.documentElement.clientWidth,"+
      "links:document.querySelectorAll('.local-guide-jump a').length,"+
      "sources:!!document.querySelector('#sources'),social:!!document.querySelector('#enjeux-sociaux'),"+
      "boxes:[box(form),box(social),box(page),...(table?[box(table)]:[])],tablePresent:!!table,"+
      "expiredNotice:document.querySelector('#exemple-papier .local-argument-note')?.textContent||'',"+
      "tableScroll:!!table&&table.scrollWidth>table.clientWidth};})()");
    assert(state.sources&&state.social&&state.links>=4,
      'Guide : sommaire, sources ou rubrique sociale absents.');
    assert(state.scroll<=3,'Débordement global du guide à '+width+' px : '+JSON.stringify(state));
    assert(state.boxes.every(b=>b.left>=-3&&b.right<=width+3),
      'Formulaire, section sociale ou tableau hors viewport à '+width+' px : '+JSON.stringify(state));
    const grid=JSON.parse(fs.readFileSync(path.join(root,'data/corep-metz-approved.json'),'utf8'));
    // La grille est volontairement masquée après sa date de réexamen.
    if(new Date().toISOString().slice(0,10)<=grid.review_on){
      assert(state.tablePresent,'Une grille Corep en cours doit être affichée.');
      if(width<640)assert(state.tableScroll,'Le tableau Corep doit défiler localement sur mobile.');
    }else{
      assert(!state.tablePresent&&state.expiredNotice.includes('réexamen'),
        'Après expiration, la grille doit être remplacée par une invitation à demander un devis.');
    }
    if([320,430,1280].includes(width)){
      await evaluate("document.querySelector('#simulateur-marges').scrollIntoView({block:'start',behavior:'instant'})");
      await sleep(60);
      const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
      fs.writeFileSync(path.join(out,'comparaison-euros-'+width+'.png'),Buffer.from(shot.data,'base64'));
    }
    console.log('Guide détaillé '+width+' px : calculateur, table et impact social accessibles.');
  }

}
async function main(){
  try{await run();}finally{
    try{ws?.close();}catch{}
    for(const task of pending.values())task.reject(Error('Fermeture Chrome'));
    pending.clear();
    try{chrome?.kill('SIGTERM');}catch{}
    try{if(server?.pid&&process.platform!=='win32')process.kill(-server.pid,'SIGTERM');else server?.kill('SIGTERM');}catch{}
    if(profile)try{fs.rmSync(profile,{recursive:true,force:true});}catch{}
    if(work)try{fs.rmSync(work,{recursive:true,force:true});}catch{}
  }
}
main().catch(error=>{console.error('[UI Chromium]',error.stack||error.message);process.exitCode=1;});


