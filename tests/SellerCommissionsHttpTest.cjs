'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {spawn,spawnSync}=require('node:child_process');
const root=path.resolve(__dirname,'..');
const work=fs.mkdtempSync(path.join(os.tmpdir(),'seller-http-'));
const artifacts=path.join(root,'test-artifacts','seller-commissions');
const env={...process.env,APP_ENV:'testing',DATABASE_PATH:path.join(work,'test.sqlite'),STORAGE_PATH:path.join(work,'storage')};
const origin='http://127.0.0.1:8248';
const route=origin+'/admin/vendeur.php?id=1';
const portal=origin+'/declarations-vendeur.php';
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
let server, chrome, ws;const pending=new Map();let seq=0;
function php(code,args=[]){const r=spawnSync('php',['-r',code,...args],{cwd:root,env,encoding:'utf8'});assert.equal(r.status,0,r.stderr||r.stdout);return r.stdout;}
async function wait(fn,label,timeout=22000){const end=Date.now()+timeout;while(Date.now()<end){try{const x=await fn();if(x)return x;}catch(_){}await sleep(150);}throw Error('Délai : '+label);}
function token(html){const found=html.match(/name="csrf" value="([a-f0-9]+)"/);assert(found,'Jeton CSRF absent');return found[1];}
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
  for(const [label,url,cookie,selector] of [['admin',route,session,'#seller-policy'],['vendeur',portal,sellerSession,'#declare-paper']]){
    await send('Network.setCookie',{name:'PHPSESSID',value:cookie.split('=')[1],url:origin,httpOnly:true});
    await send('Page.navigate',{url});await wait(()=>evaluate("!!document.querySelector('"+selector+"')&&document.readyState==='complete'"),label);
    for(const width of [320,375,390,430,768,1280]){
      await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});await sleep(100);
      const g=await evaluate(`(()=>{const box=e=>{const b=e.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,bottom:b.bottom,height:b.height}};return {scroll:document.documentElement.scrollWidth-document.documentElement.clientWidth,cards:[...document.querySelectorAll('.seller-grid>.seller-card')].map(box),controls:[...document.querySelectorAll('.seller-form input:not([type=hidden]):not([type=checkbox]),.seller-form select,.seller-form button,.seller-check')].filter(e=>e.getClientRects().length).map(box),css:[...document.styleSheets].some(s=>s.href?.includes('seller-commissions.css?v=1'))};})()`);
      assert(g.css&&g.cards.length===2,label+' : cartes et CSS');assert(g.scroll<=3,label+' : débordement '+width+'px');
      assert([...g.cards,...g.controls].every(b=>b.left>=-3&&b.right<=width+3),label+' : contrôle hors fenêtre '+width+'px');
      assert(g.controls.every(b=>b.height>=43),label+' : cible tactile trop petite');
      if(width<=800)assert(g.cards[0].bottom<=g.cards[1].top+4,'Cartes mobiles');else assert(Math.abs(g.cards[0].top-g.cards[1].top)<=4,'Cartes desktop');
      await evaluate("document.querySelector('"+selector+"').scrollIntoView({block:'start'})");
      const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(artifacts,label+'-'+width+'.png'),Buffer.from(shot.data,'base64'));
      console.log(label+' '+width+' px : géométrie vérifiée');
    }
  }
}
async function main(){
 const f=JSON.parse(php("require 'tests/fixtures/SellerCommissionHttpFixture.php';"));
 assert.equal(f.id,1);server=spawn('php',['-S','127.0.0.1:8248','-t','public'],{cwd:root,env,stdio:'ignore'});
 await wait(async()=>{const r=await fetch(route,{redirect:'manual'});return r.status===303;},'serveur PHP');
 let r=await fetch(route,{redirect:'manual'});assert.equal(r.status,303);assert.equal(r.headers.get('location'),'/admin/connexion.php');
 r=await fetch(portal);let sellerCookie=cookieFrom(r);let csrf=token(await r.text());
 const post=(url,cookie,body)=>fetch(url,{method:'POST',headers:{Cookie:cookie},body:new URLSearchParams(body),redirect:'manual'});
 r=await post(portal,sellerCookie,{csrf,action:'declare',quarter:f.quarter,paper_count:'2',paper_total:'15',confirm:'1'});assert.equal(r.status,403);
 r=await post(portal,sellerCookie,{csrf,action:'login',access_code:f.code});assert.equal(r.status,303);sellerCookie=cookieFrom(r);
 r=await fetch(portal,{headers:{Cookie:sellerCookie}});let html=await r.text();csrf=token(html);assert(html.includes('5,00 €')&&html.includes('Ventes EPUB comptabilisées par le site'));assert(!html.includes('name="ebook_total"'));
 r=await post(portal,sellerCookie,{csrf:'bad',action:'declare',quarter:f.quarter,paper_count:'2',paper_total:'15',confirm:'1'});assert.equal(r.status,403);
 r=await post(portal,sellerCookie,{csrf,action:'declare',quarter:f.quarter,paper_count:'2',paper_total:'15',ebook_total:'0',confirm:'1'});assert.equal(r.status,303);
 r=await fetch(portal,{headers:{Cookie:sellerCookie}});html=await r.text();assert(html.includes('0,60 €'));
 r=await fetch(origin+'/admin/connexion.php');let adminCookie=cookieFrom(r);csrf=token(await r.text());
 r=await post(origin+'/admin/connexion.php',adminCookie,{action:'login',email:'fixture-admin@example.invalid',password:'fixture-only-very-strong-password',csrf});assert.equal(r.status,303);adminCookie=cookieFrom(r);
 r=await fetch(route,{headers:{Cookie:adminCookie}});html=await r.text();csrf=token(html);assert(html.includes('0,60 €')&&html.includes('Associer la facture'));
 const issued=new Date().toISOString().slice(0,10);
 r=await post(route,adminCookie,{csrf,action:'invoice',declaration_id:'1',invoice_reference:'FIXTURE-FA1',invoice_total:'0.60',issued_on:issued,due_on:issued,invoice_confirm:'1'});assert.equal(r.status,303);
 r=await fetch(portal,{headers:{Cookie:sellerCookie}});html=await r.text();assert(html.includes('FIXTURE-FA1')&&html.includes('Régler volontairement ma facture')&&html.includes('reference=FIXTURE-FA1&amp;montant=0.60'));
 console.log('HTTP accès privé, CSRF, chiffres EPUB non modifiables, déclaration puis lien de paiement volontaire OK');
 await browserChecks(adminCookie,sellerCookie);
}
main().catch(e=>{console.error('[Vendeurs]',e.stack||e);process.exitCode=1;}).finally(()=>{try{ws?.close();}catch{}for(const task of pending.values())task.reject(Error('Fermeture'));pending.clear();try{chrome?.kill('SIGTERM');}catch{}try{server?.kill('SIGTERM');}catch{}try{fs.rmSync(work,{recursive:true,force:true});}catch{}});
