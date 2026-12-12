'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {spawn,spawnSync}=require('node:child_process');
const root=path.resolve(__dirname,'..');
const work=fs.mkdtempSync(path.join(os.tmpdir(),'verger-drm-http-'));
const artifacts=path.join(root,'test-artifacts','verger-drm');
const fixture=path.join(work,'original.epub'), marked=path.join(work,'marked.epub');
const env={...process.env,APP_ENV:'testing',DATABASE_PATH:path.join(work,'test.sqlite'),STORAGE_PATH:path.join(work,'storage')};
const origin='http://127.0.0.1:8247';
const route=origin+'/admin/drm-sociale.php';
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
let server, chrome, ws;const pending=new Map();let seq=0;
function php(code,args=[]){const r=spawnSync('php',['-r',code,...args],{cwd:root,env,encoding:'utf8'});assert.equal(r.status,0,r.stderr||r.stdout);return r.stdout;}
async function wait(fn,label,timeout=22000){const end=Date.now()+timeout;while(Date.now()<end){try{const x=await fn();if(x)return x;}catch(_){}await sleep(150);}throw Error('Délai : '+label);}
function token(html){const found=html.match(/name="csrf" value="([a-f0-9]+)"/);assert(found,'Jeton CSRF absent');return found[1];}
function cookieFrom(response){const items=response.headers.getSetCookie();const s=items.find(x=>x.startsWith('PHPSESSID='));assert(s,'Session de recette absente');return s.split(';')[0];}
function form(csrf,action,file,extras={}){const f=new FormData();f.set('csrf',csrf);f.set('action',action);if(file)f.set('epub',new Blob([fs.readFileSync(file)],{type:'application/epub+zip'}),'fixture.epub');for(const [key,value] of Object.entries(extras))f.set(key,value);return f;}
function send(method,params={}){return new Promise((resolve,reject)=>{const id=++seq;const timeout=setTimeout(()=>{pending.delete(id);reject(Error('CDP expiré : '+method));},12000);pending.set(id,{resolve:v=>{clearTimeout(timeout);resolve(v);},reject:e=>{clearTimeout(timeout);reject(e);}});ws.send(JSON.stringify({id,method,params}));});}
async function evaluate(expression){const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(result.exceptionDetails)throw Error(result.exceptionDetails.text);return result.result?.value;}
function browserExecutable(){for(const b of [process.env.CHROME_BIN,'google-chrome','google-chrome-stable','chromium','chromium-browser'].filter(Boolean)){const p=b.includes('/')?b:spawnSync('which',[b],{encoding:'utf8'}).stdout.trim();if(p&&fs.existsSync(p))return p;}throw Error('Chromium introuvable');}
async function browserChecks(session){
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
  await send('Emulation.setDeviceMetricsOverride',{width:320,height:900,deviceScaleFactor:1,mobile:true});
  await send('Page.navigate',{url:route});
  await wait(()=>evaluate("!!document.querySelector('#drm-issue')&&document.readyState==='complete'"),'page administration DRM');
  const geometry=`(()=>{const form=document.querySelector('#drm-issue');const cards=[...document.querySelectorAll('.drm-card')];const box=e=>{const b=e.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,bottom:b.bottom,height:b.height}};return {width:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth-document.documentElement.clientWidth,cards:cards.map(box),controls:[...document.querySelectorAll('.drm-form input:not([type=hidden]):not([type=checkbox]),.drm-form button,.drm-check')].map(box),css:[...document.styleSheets].some(s=>s.href?.includes('verger-social-drm.css?v=1')),result:document.querySelector('#drm-result')?box(document.querySelector('#drm-result')):null};})()`;
  for(const width of [320,375,390,430,768,1280]){
    await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});await sleep(100);
    const g=await evaluate(geometry);assert(g.css&&g.cards.length===2,'Feuille CSS ou cartes absentes');assert(g.scroll<=3,'Débordement horizontal à '+width+' px : '+JSON.stringify(g));
    assert([...g.cards,...g.controls].every(b=>b.left>=-3&&b.right<=width+3),'Contrôle hors fenêtre à '+width+' px');
    assert(g.controls.every(b=>b.height>=43),'Cible tactile trop petite à '+width+' px');
    if(width<=800)assert(g.cards[0].bottom<=g.cards[1].top+4,'Cartes mobiles non empilées');else assert(Math.abs(g.cards[0].top-g.cards[1].top)<=4,'Cartes desktop non alignées');
    await evaluate("document.querySelector('#drm-issue-title').scrollIntoView({block:'start'})");
    const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(artifacts,'form-'+width+'.png'),Buffer.from(shot.data,'base64'));
    console.log('Verger UI '+width+' px : cartes, cibles tactiles, CSS et largeur OK');
  }
  // Interaction avec un EPUB de test, pas de dépôt ni de transaction réel.
  await send('DOM.enable');const doc=await send('DOM.getDocument');const node=await send('DOM.querySelector',{nodeId:doc.root.nodeId,selector:'#drm-copy'});
  await send('DOM.setFileInputFiles',{nodeId:node.nodeId,files:[marked]});
  await evaluate("document.querySelector('#drm-verify button').click();true");
  await wait(()=>evaluate("document.querySelector('#drm-result')?.textContent.includes('Exemplaire enregistré')"),'vérification EPUB par navigateur');
  for(const width of [320,430,1280]){
    await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width<800});await sleep(100);
    const g=await evaluate(geometry);assert(g.result&&g.result.left>=-3&&g.result.right<=width+3&&g.scroll<=3,'Résultat de vérification hors fenêtre');
    await evaluate("document.querySelector('#drm-result').scrollIntoView({block:'start'})");const shot=await send('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});fs.writeFileSync(path.join(artifacts,'verified-'+width+'.png'),Buffer.from(shot.data,'base64'));
  }
}
async function main(){
  php(`[$config,$pdo]=require 'src/bootstrap.php'; require 'tests/fixtures/VergerEpubFixture.php'; vergerFixture($argv[1]); $token=AdminAccounts::setupToken($pdo); AdminAccounts::createFirst($pdo,$token,'fixture-admin@example.invalid','fixture-only-very-strong-password');`,[fixture]);
  server=spawn('php',['-d','upload_max_filesize=52M','-d','post_max_size=55M','-S','127.0.0.1:8247','-t','public'],{cwd:root,env,stdio:'ignore'});
  await wait(async()=>{const r=await fetch(route,{redirect:'manual'});return r.status===303;},'serveur PHP');
  let r=await fetch(route,{redirect:'manual'});assert.equal(r.status,303);assert.equal(r.headers.get('location'),'/admin/connexion.php');
  r=await fetch(route,{method:'POST',body:form('x','issue',fixture,{order_reference:'FIXTURE-ORDER',attest:'1'}),redirect:'manual'});assert.equal(r.status,303);
  r=await fetch(origin+'/admin/connexion.php');let cookie=cookieFrom(r);let csrf=token(await r.text());
  r=await fetch(origin+'/admin/connexion.php',{method:'POST',redirect:'manual',headers:{Cookie:cookie},body:new URLSearchParams({action:'login',email:'fixture-admin@example.invalid',password:'fixture-only-very-strong-password',csrf})});assert.equal(r.status,303,'Connexion de recette');cookie=cookieFrom(r);
  const fetchAdmin=(body)=>fetch(route,{method:'POST',headers:{Cookie:cookie},body,redirect:'manual'});
  r=await fetch(route,{headers:{Cookie:cookie}});assert.equal(r.status,200);const html=await r.text();assert(html.includes('DRM sociale Verger de l’Utile™'));csrf=token(html);
  r=await fetchAdmin(form('bad','issue',fixture,{order_reference:'FIXTURE-ORDER',attest:'1'}));assert.equal(r.status,403,'CSRF non bloqué');
  r=await fetchAdmin(form(csrf,'issue',fixture,{order_reference:'FIXTURE-ORDER'}));assert.equal(r.status,422,'Attestation non exigée');
  r=await fetchAdmin(form(csrf,'issue',fixture,{order_reference:'FIXTURE-ORDER',attest:'1',visible:'1'}));assert.equal(r.status,200);assert.equal(r.headers.get('content-type'),'application/epub+zip');assert.match(r.headers.get('content-disposition'),/^attachment; filename="verger-VLU1-[a-f0-9]{40}\.epub"$/);assert.match(r.headers.get('cache-control'),/no-store/);fs.writeFileSync(marked,Buffer.from(await r.arrayBuffer()));
  r=await fetchAdmin(form(csrf,'verify',marked));assert.equal(r.status,200);const checked=await r.text();assert(checked.includes('Exemplaire enregistré')&&checked.includes('FIXTURE-ORDER'),'Vérification HTTP du registre');
  r=await fetchAdmin(form(csrf,'issue',marked,{order_reference:'FIXTURE-ORDER-2',attest:'1'}));assert.equal(r.status,422,'EPUB marqué accepté en source');
  assert.equal(php(`[$config,$pdo]=require 'src/bootstrap.php'; require 'src/VergerSocialDrm.php'; $r=(new VergerSocialDrm($pdo))->verify($argv[1]); echo $r['status'].'|'.$pdo->query('SELECT COUNT(*) FROM verger_drm_issues')->fetchColumn();`,[marked]),'exact|1');
  if(fs.existsSync(env.STORAGE_PATH))assert.equal(fs.readdirSync(env.STORAGE_PATH).length,0,'EPUB conservé dans le stockage du site');
  console.log('Verger HTTP : accès admin, CSRF, attestation, téléchargement, réimport, rejet double marque et registre OK');
  await browserChecks(cookie);
}
main().catch(e=>{console.error('[Verger DRM]',e.stack||e);process.exitCode=1;}).finally(()=>{try{ws?.close();}catch{}for(const task of pending.values())task.reject(Error('Fermeture'));pending.clear();try{chrome?.kill('SIGTERM');}catch{}try{server?.kill('SIGTERM');}catch{}try{fs.rmSync(work,{recursive:true,force:true});}catch{}});
