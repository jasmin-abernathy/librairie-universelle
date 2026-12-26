(function(root,factory){
const api=factory();if(typeof module!=='undefined'&&module.exports)module.exports=api;
if(root){root.DropcomKit=api;api.mount();}
})(typeof window!=='undefined'?window:null,function(){
'use strict';
function geometry(pages,spine){
 const p=Number(pages),s=Number(spine);
 if(!Number.isInteger(p)||p<2||p>5000||p%2!==0)throw Error('Indiquez un nombre pair de pages intérieures (vérifiez le PDF).');
 if(!Number.isFinite(s)||s<.5||s>100)throw Error('Indiquez la largeur du dos confirmée par Dropcom, en mm.');
 return {pages:p,spineMm:s,trimWidth:148,trimHeight:210,bleedMm:3,totalWidthMm:Math.round((302+s)*100)/100,totalHeightMm:216};
}
const papers={offset80:'offset blanc 80 g',dropcom90:'papier 90 g (sur devis)',dropcom135gloss:'couché brillant 135 g (sur devis)',dropcom_other:'autre papier à préciser sur devis'};
function manifest(data,files){
 const dim=geometry(data.pages,data.spine);
 if(!data.confirmed)throw Error('La cote du dos doit être confirmée par l’imprimeur.');
 const paper=data.paper||'offset80';if(!Object.hasOwn(papers,paper))throw Error('Papier non reconnu.');
 const quantity=Number(data.quantity);
 if(!Number.isSafeInteger(quantity)||quantity<1)throw Error('Le tirage doit être de 1 exemplaire au minimum.');
 if(!Array.isArray(files)||files.length!==2||!files.every(f=>f&&f.valid&&f.size>0))throw Error('Deux PDF sont nécessaires.');
 if(files[0].name===files[1].name&&files[0].size===files[1].size)throw Error('Deux fichiers distincts sont nécessaires.');
 return {schema:'librairie-dropcom-v1',printer:'Dropcom Metz Actipôle',interior_pages:dim.pages,quantity,interior_paper:paper,interior_mm:[154,216],cover_mm:[dim.totalWidthMm,dim.totalHeightMm],spine_mm:dim.spineMm,trim_mm:[148,210],bleed_mm:3,files:['interieur.pdf','couverture-complete.pdf'],preflight:'Marqueurs PDF et contrôles déclaratifs uniquement, devis et BAT à obtenir.',reference:'Consignes du 14 décembre 2026'};
}
function message(d){
return [
'Dropcom Metz — demande de devis pour impression A5','',
'Nombre de pages intérieures : '+d.interior_pages+' ; couverture quatre pages en plus.',
'Tirage : '+d.quantity+' exemplaire(s).',
'Format fini 148 × 210 mm ; fichier intérieur 154 × 216 mm avec 3 mm de fonds perdus ; pages simples sans imposition.',
'Couverture complète à plat : '+d.cover_mm[0]+' × '+d.cover_mm[1]+' mm ; dos confirmé '+d.spine_mm+' mm.',
'Papier intérieur : '+papers[d.interior_paper]+' ; noir et blanc ; couverture couleur couché demi-mat 250 g, pelliculage mat, dos carré collé.',
'Zone de sécurité 3 mm ; marges de lecture 10 mm minimum, idéalement 15 à 20 mm côté reliure.',
'Si impression intérieure de la couverture : dos et 4 mm de chaque côté vierges sur cette face.',
'PDF/X-4 recommandé, couverture CMJN, intérieur niveaux de gris, textes noirs 100 % K, images 300 dpi, polices incorporées ; aucun trait de coupe ni repère ; fichiers sans mot de passe.',
'Pièces : interieur.pdf et couverture-complete.pdf. Merci de vérifier les dimensions, la pagination, les fichiers et de confirmer le prix TTC, le délai, le retrait et le BAT numérique inclus avant toute mise en production.',
'Pas de correction ou de BAT physique inclus ; éventuelles prestations sur devis. La relecture éditoriale incombe à l’auteur.',
'Contrôle de ce dossier limité aux marqueurs PDF et aux déclarations de l’auteur. Aucun devis ni BAT automatique.',
'Merci et bonne journée.'
].join('\n');
}
function mount(){
 const $=id=>document.getElementById(id),form=$('dc-kit-form');if(!form)return;
 const value=id=>$(id).value, checked=id=>$(id).checked;
 const dim=()=>geometry(value('dc-pages'),value('dc-spine'));
 const download=(blob,name)=>{const url=URL.createObjectURL(blob),a=document.createElement('a');a.href=url;a.download=name;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),30000);};
 const reflect=()=>{try{let d=dim();$('dc-dim').textContent='Couverture extérieure : '+d.totalWidthMm.toLocaleString('fr-FR')+' × 216 mm (fonds perdus compris), dos '+d.spineMm.toLocaleString('fr-FR')+' mm. À vérifier avec Dropcom.';}catch(e){$('dc-dim').textContent=e.message;}};
 for(const id of ['dc-pages','dc-spine'])$(id).addEventListener('input',reflect);
 const pricing=window.DropcomPricing,price=$('dc-price-estimate');
 const refreshPrice=()=>{if(pricing&&price)price.textContent=value('dc-paper')==='offset80'?pricing.describe(pricing.estimate(pricing.fromElement(price),value('dc-pages'),value('dc-qty'))):'Dropcom : papier à confirmer et à chiffrer sur devis (aucun tarif publié pour ce papier).';};
 const params=new URLSearchParams(location.search);
 const given=Number(params.get('pages')),qty=Number(params.get('quantity'));
 if(Number.isInteger(given)&&given>=1&&given<=5000){$('dc-pages').value=given;
   try{ $('dc-isbn').value=sessionStorage.getItem('librairie:paper-isbn-for-cover')||'';$('dc-public-price').value=sessionStorage.getItem('librairie:paper-price-for-cover')||''; }catch(_){}
 }else if(!params.has('pages')){
   try{const stored=JSON.parse(localStorage.getItem('librairie:paper-preview-count:v1')||'null');if(stored&&stored.provider==='dropcom_metz'&&Number.isInteger(stored.pages)&&stored.pages>=1&&stored.pages<=5000&&Date.now()-stored.at>=0&&Date.now()-stored.at<86400000){$('dc-pages').value=stored.pages;if(Object.hasOwn(papers,stored.paper)){$('dc-paper').value=stored.paper;$('dc-preview-paper').value=stored.paper;}}}catch(_){}
 }
 if(Number.isSafeInteger(qty)&&qty>=1)$('dc-qty').value=qty;
 if(Object.hasOwn(papers,params.get('paper'))){$('dc-paper').value=params.get('paper');$('dc-preview-paper').value=params.get('paper');}
 $('dc-paper').addEventListener('change',()=>{$('dc-preview-paper').value=value('dc-paper');$('dc-confirm-spine').checked=false;refreshPrice();});
 $('dc-preview-paper').addEventListener('change',()=>{$('dc-paper').value=value('dc-preview-paper');$('dc-confirm-spine').checked=false;refreshPrice();});
 for(const id of ['dc-pages','dc-qty'])$(id).addEventListener('input',refreshPrice);
 reflect();refreshPrice();
 let analysisSerial=0,analysisPending=false;
 $('dc-interior').addEventListener('change',async()=>{
   const ticket=++analysisSerial,file=$('dc-interior').files[0],status=$('dc-pdf-analysis');
   analysisPending=!!file;
   if(!file){status.textContent='Ajoutez le PDF intérieur final.';return;}
   $('dc-confirm-spine').checked=false;$('dc-check-size').checked=false;
   status.textContent='Analyse temporaire du nombre de pages…';
   const body=new FormData();body.set('csrf_token',form.dataset.csrf);body.set('print_pdf',file);
   try{
     const response=await fetch('/analyser-pdf.php',{method:'POST',credentials:'same-origin',body,headers:{Accept:'application/json'}});
     const data=await response.json();
     if(!response.ok||data.error||!Number.isInteger(data.pages)||data.pages<1||data.pages>5000)throw Error(data.error||'Analyse impossible.');
     if(ticket!==analysisSerial)return;
     $('dc-pages').value=data.pages;reflect();refreshPrice();
     status.textContent=data.pages+' pages intérieures détectées. '+(data.pages%2?'Ajoutez une page blanche au PDF et importez-le de nouveau. ':'')+'Dimensions relevées : '+data.width_mm+' × '+data.height_mm+' mm. Vérifiez le format avec fonds perdus et confirmez la cote du dos.';
   }catch(e){if(ticket===analysisSerial){$('dc-pages').value='';reflect();refreshPrice();status.textContent='Analyse indisponible : '+e.message+' Renseignez manuellement le nombre réel de pages après contrôle du PDF.';}}
   finally{if(ticket===analysisSerial)analysisPending=false;}
 });
 $('dc-cover').addEventListener('click',async()=>{
 const btn=$('dc-cover'),status=$('dc-cover-status');btn.disabled=true;
 try{
  if(!checked('dc-confirm-spine'))throw Error('Confirmez la cote du dos.');
  const d=dim(),title=value('dc-title').trim(),author=value('dc-author').trim(),description=value('dc-description').trim();
  if(!title||!author||!description)throw Error('Indiquez titre, auteur et texte de quatrième.');
  const api=window.LibrairieCoverSpread;if(!api)throw Error('Générateur indisponible.');
  const isbn=value('dc-isbn').replace(/[\s-]/g,''),price=value('dc-public-price');
  if(isbn&&!window.PaperBarcode?.valid(isbn))throw Error('ISBN-13 invalide.');
  const signature=JSON.stringify([d,title,author,description,value('dc-color'),value('dc-isbn'),price]);
  const svg=api.svgMarkup(d,{title,author,description,background:value('dc-color'),isbn,barcodeBits:isbn?window.PaperBarcode.bits(isbn):'',price,showGuides:false});
  const image=await new Promise((resolve,reject)=>{const img=new Image();img.onload=()=>resolve(img);img.onerror=()=>reject(Error('Composition impossible.'));img.src='data:image/svg+xml;charset=utf-8,'+encodeURIComponent(svg);});
  const w=Math.ceil(d.totalWidthMm*300/25.4),h=Math.ceil(d.totalHeightMm*300/25.4),canvas=document.createElement('canvas');canvas.width=w;canvas.height=h;
  if(w*h>24000000)throw Error('Couverture trop grande pour cet appareil.');
  const ctx=canvas.getContext('2d',{alpha:false});if(!ctx)throw Error('Canvas indisponible.');ctx.drawImage(image,0,0,w,h);
  const jpeg=await new Promise((resolve,reject)=>canvas.toBlob(b=>b?resolve(b):reject(Error('Export JPEG impossible.')),'image/jpeg',.97));
  canvas.width=1;canvas.height=1;
  if(signature!==JSON.stringify([dim(),value('dc-title').trim(),value('dc-author').trim(),value('dc-description').trim(),value('dc-color'),value('dc-isbn'),value('dc-public-price')])||!checked('dc-confirm-spine'))throw Error('Les réglages ont changé. Recommencez.');
  const pdf=api.pdfFromJpeg(new Uint8Array(await jpeg.arrayBuffer()),d.totalWidthMm,d.totalHeightMm,w,h);
  download(new Blob([pdf],{type:'application/pdf'}),'couverture-dropcom-travail-RVB.pdf');
  status.textContent='Couverture de travail téléchargée, en RVB. Relisez tout le texte (il peut être tronqué si trop long), vérifiez les images, les dimensions et convertissez/contrôlez le PDF pour la production CMJN.';
 }catch(e){status.textContent=e.message;}finally{btn.disabled=false;}
 });
 form.addEventListener('submit',async ev=>{
 ev.preventDefault();const status=$('dc-kit-status'),btn=form.querySelector('button[type=submit]');btn.disabled=true;
 try{
  if(analysisPending)throw Error('Attendez la fin de l’analyse du PDF intérieur.');
  if(!window.PrinterKit||!window.PrinterZip)throw Error('Outil ZIP indisponible.');
  if(!['dc-check-size','dc-check-pdf','dc-check-bat'].every(checked))throw Error('Confirmez les vérifications avant de préparer le dossier.');
  const files=[$('dc-interior').files[0],$('dc-full-cover').files[0]];
  if(files.some(x=>!x))throw Error('Ajoutez les deux PDF.');
  if(files.reduce((n,x)=>n+x.size,0)>window.PrinterZip.MAX)throw Error('Fichiers trop volumineux : transmettez-les séparément.');
  const descriptors=await Promise.all(files.map(async file=>({name:file.name,size:file.size,valid:window.PrinterKit.pdfSignature(new Uint8Array(await file.slice(0,5).arrayBuffer()))&&window.PrinterKit.pdfTrailer(new Uint8Array(await file.slice(Math.max(0,file.size-8192)).arrayBuffer()))})));
  const d=manifest({pages:value('dc-pages'),spine:value('dc-spine'),confirmed:checked('dc-confirm-spine'),quantity:value('dc-qty'),paper:value('dc-paper')},descriptors);
  const zip=await window.PrinterZip.create([{name:'interieur.pdf',blob:files[0]},{name:'couverture-complete.pdf',blob:files[1]},{name:'fiche-technique.json',blob:new Blob([JSON.stringify(d,null,2)],{type:'application/json'})},{name:'demande-devis.txt',blob:new Blob([message(d)],{type:'text/plain;charset=utf-8'})}]);
  download(zip,'dossier-dropcom.zip');status.textContent='Dossier téléchargé. Joignez les deux PDF et la demande de devis à votre message. Aucun fichier n’a été envoyé.';
 }catch(e){status.textContent='Dossier non préparé : '+e.message;}finally{btn.disabled=false;}
 });
}
return {geometry,manifest,message,mount};
});
