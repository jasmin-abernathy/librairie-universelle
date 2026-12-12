'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {spawn,spawnSync}=require('node:child_process');
const root=path.resolve(__dirname,'..');
const work=fs.mkdtempSync(path.join(os.tmpdir(),'seller-registration-http-'));
const artifacts=path.join(root,'test-artifacts','seller-onboarding');
const env={...process.env,APP_ENV:'testing',DATABASE_PATH:path.join(work,'test.sqlite'),STORAGE_PATH:path.join(work,'storage')};
const origin='http://127.0.0.1:8249';
const route=origin+'/admin/inscriptions-vendeurs.php';
const portal=origin+'/inscription-vendeur.php';
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
let server, chrome, ws;const pending=new Map();let seq=0;
function php(code,args=[]){const r=spawnSync('php',['-r',code,...args],{cwd:root,env,encoding:'utf8'});assert.equal(r.status,0,r.stderr||r.stdout);return r.stdout;}
async function wait(fn,label,timeout=22000){const end=Date.now()+timeout;while(Date.now()<end){try{const x=await fn();if(x)return x;}catch(_){}await sleep(150);}throw Error('Délai : '+label);}
function token(html){const found=html.match(/name="(?:csrf|csrf_token)" value="([a-f0-9]+)"/);assert(found,'Jeton CSRF absent');return found[1];}
function cookieFrom(response){const items=response.headers.getSetCookie();const s=items.find(x=>x.startsWith('PHPSESSID='));assert(s,'Session de recette absente');return s.split(';')[0];}
function send(method,params={}){return new Promise((resolve,reject)=>{const id=++seq;const timeout=setTimeout(()=>{pending.delete(id);reject(Error('CDP expiré : '+method));},12000);pending.set(id,{resolve:v=>{clearTimeout(timeout);resolve(v);},reject:e=>{clearTimeout(timeout);reject(e);}});ws.send(JSON.stringify({id,method,params}));});}
async function evaluate(expression){const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(result.exceptionDetails)throw Error(result.exceptionDetails.text);return result.result?.value;}
function browserExecutable(){for(const b of [process.env.CHROME_BIN,'google-chrome','google-chrome-stable','chromium','chromium-browser'].filter(Boolean)){const p=b.includes('/')?b:spawnSync('which',[b],{encoding:'utf8'}).stdout.trim();if(p&&fs.existsSync(p))return p;}throw Error('Chromium introuvable');}
async function browserChecks(session,sellerSession){
  fs.mkdirSync(artifacts,{recursive:true});
  const profile=path.join(work,'chrome');fs.mkdirSync(profile);
  let stderr='';chrome=spawn(browserExecutable(),['--headless=new','--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--remote-allow-origins=*','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'],{stdio:['ignore','ignore','pipe']});
  chrome.stderr.on('data',chunk=>{stderr=(stderr+chunk).slice(-3500);});
  const portFile=path.join(profile,'DevToolsActivePort');
  try{await wait(()=>fs.existsSync(portFile),'démarrage Chromium');}catch(e){throw Error(e.message+'\n'+stderr);}
  const port=Number(fs.readFileSync(portFile,'utf8').split('\n')[0]);
  const page=(await(await fetch('http://127.0.0.1:'+port+'/json/list')).json()).find(x=>x.type==='page');assert(page);
  ws=new WebSocket(page.webSocketDebuggerUrl);await new Promise((res,rej)=>{ws.addEventListener('open',res,{once:true});ws.addEventListener('error',rej,{once:true});});
  ws.addEventListener('message',event=>{let d;try{d=JSON.parse(String(event.data));}catch{return;}const task=pending.get(d.id);if(!task)return;pending.delete(d.id);d.error?task.reject(Error(d.error.message)):task.resolve(d.result);});
  await send('Page.enable');await send('Runtime.enable');await send('Network.enable');
  await send('Network.setCookie',{name:'PHPSESSID',value:session.split('=')[1],url:origin,httpOnly:true});
  for(const [label,url,cookie,selector] of [['admin',route,session,'.seller-grid'],['inscription',portal,sellerSession,'form.author-book-form']]){
    await send('Network.setCookie',{name:'PHPSESSID',value:cookie.split('=')[1],url:origin,httpOnly:true});
    await send('Page.navigate',{url});await wait(()=>evaluate("!!document.querySelector('"+selector+"')&&document.readyState==='complete'"),label);
    for(const width of [320,375,390,430,768,1280]){
      await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});await sleep(100);
      const g=await evaluate(`(()=>{const box=e=>{const b=e.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,bottom:b.bottom,height:b.height}};return {scroll:document.documentElement.scrollWidth-document.documentElement.clientWidth,cards:[...document.querySelectorAll('.seller-card')].map(box),controls:[...document.querySelectorAll('.seller-form input:not([type=hidden]):not([type=checkbox]),.seller-form select,.seller-form textarea,.seller-form button,.seller-check')].filter(e=>e.getClientRects().length&&!e.closest('.hp-field,[hidden]')).map(box),css:[...document.styleSheets].some(s=>s.href?.includes('seller-commissions.css?v=2'))};})()`);
      assert(g.css&&g.cards.length>=1,label+' : cartes et CSS');assert(g.scroll<=3,label+' : débordement '+width+'px');
      assert([...g.cards,...g.controls].every(b=>b.left>=-3&&b.right<=width+3),label+' : contrôle hors fenêtre '+width+'px');
      assert(g.controls.every(b=>b.height>=43),label+' : cible tactile trop petite');
      
      await evaluate("document.querySelector('"+selector+"').scrollIntoView({block:'start'})");
      const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(artifacts,label+'-'+width+'.png'),Buffer.from(shot.data,'base64'));
      console.log(label+' '+width+' px : géométrie vérifiée');
    }
  }
}
async function main(){
 php("[$config,$pdo]=require 'src/bootstrap.php'; SellerRegistrationCrypto::initialize($config,$pdo); SellerRegistrationCrypto::provisionOperator($config,'Librairie de recette, entreprise FICTIVE, adresse et identité contractuelles de test uniquement.'); $token=AdminAccounts::setupToken($pdo); AdminAccounts::createFirst($pdo,$token,'fixture-admin@example.invalid','fixture-only-very-strong-password');");
 server=spawn('php',['-S','127.0.0.1:8249','-t','public'],{cwd:root,env,stdio:'ignore'});
 await wait(async()=>{const r=await fetch(route,{redirect:'manual'});return r.status===303;},'serveur PHP');
 const pdfRoute=origin+'/admin/contrat-vendeur.php?id=1';
 assert.equal((await fetch(pdfRoute,{redirect:'manual'})).status,303);
 const post=(url,cookie,body)=>fetch(url,{method:'POST',headers:{Cookie:cookie},body:new URLSearchParams(body),redirect:'manual'});
 let r=await fetch(portal);assert.equal(r.status,200);let sellerCookie=cookieFrom(r);let csrf=token(await r.text());
 const form={seller_type:'individual',seller_legal_name:'Autrice Fictive Recette',seller_postal_address:'12 rue de la recette, adresse fictive',private_email:'test-registration@example.invalid',authority_confirmed:'1',terms_confirmed:'1',privacy_confirmed:'1'};
 r=await post(portal,sellerCookie,{...form,csrf_token:'bad'});assert.equal(r.status,403);
 await sleep(3100);
 r=await post(portal,sellerCookie,{...form,csrf_token:csrf});assert.equal(r.status,303);
 r=await fetch(portal+'?received=1',{headers:{Cookie:sellerCookie}});assert((await r.text()).includes('Demande reçue'));
 r=await fetch(origin+'/admin/connexion.php');let adminCookie=cookieFrom(r);csrf=token(await r.text());
 r=await post(origin+'/admin/connexion.php',adminCookie,{action:'login',email:'fixture-admin@example.invalid',password:'fixture-only-very-strong-password',csrf});assert.equal(r.status,303);adminCookie=cookieFrom(r);
 r=await fetch(route,{headers:{Cookie:adminCookie}});let html=await r.text();assert(html.includes(form.seller_legal_name)&&html.includes(form.private_email));csrf=token(html);
 await browserChecks(adminCookie,sellerCookie);
 r=await post(route,adminCookie,{csrf,action:'review',id:'1',identity_method:'visual',category:'standard',checked:'1'});assert.equal(r.status,303);
 r=await fetch(route+'?status=ready',{headers:{Cookie:adminCookie}});html=await r.text();assert(html.includes('Télécharger le contrat PDF pour Odoo Sign'));csrf=token(html);
 r=await fetch(pdfRoute,{headers:{Cookie:adminCookie}});assert.match(r.headers.get('cache-control'),/no-store/);if(fs.existsSync('/usr/bin/gs')){assert.equal(r.status,200);assert.equal(r.headers.get('content-type'),'application/pdf');assert.equal(Buffer.from(await r.arrayBuffer()).subarray(0,5).toString(),'%PDF-');}else{assert.equal(r.status,503,'Le PDF doit échouer sans moteur Ghostscript');console.log('Ghostscript absent du runner HTTP : indisponibilité sécurisée vérifiée ; génération réelle dans le job Docker et sur o2switch.');}
 r=await post(route+'?status=ready',adminCookie,{csrf,id:'1',action:'sent',sent_confirm:'1'});assert.equal(r.status,303);
 r=await post(route+'?status=sent',adminCookie,{csrf,id:'1',action:'approve',signature_reference:'FIXTURE-SIGNATURE',signed_confirm:'1'});assert.equal(r.status,303);
 r=await fetch(route+'?status=approved',{headers:{Cookie:adminCookie}});html=await r.text();assert(html.includes('Vendeur validé.'));
 console.log('Inscription HTTP : accès privé, CSRF, dossier, contrôle, PDF sans cache, signature et activation OK');
}
main().catch(e=>{console.error('[Inscription]',e.stack||e);process.exitCode=1;}).finally(()=>{try{ws?.close();}catch{}for(const task of pending.values())task.reject(Error('Fermeture'));pending.clear();try{chrome?.kill('SIGTERM');}catch{}try{server?.kill('SIGTERM');}catch{}try{fs.rmSync(work,{recursive:true,force:true});}catch{}});
