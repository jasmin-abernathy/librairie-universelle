'use strict';
const assert=require('node:assert/strict');
// HTTP-only enrollment for disposable fixtures. Never bypass MFA or reuse production sessions.
async function enrollFixture({origin,role,login,password,php}){
 const url=origin+(role==='admin'?'/admin/connexion.php':'/compte.php?role=seller');
 let cookie='';
 const request=async(body)=>{
  const response=await fetch(url,{redirect:'manual',headers:cookie?{Cookie:cookie}:{},...(body?{method:'POST',body:new URLSearchParams(body)}:{})});
  const session=response.headers.getSetCookie().find(x=>x.startsWith('PHPSESSID='));
  if(session)cookie=session.split(';')[0];
  return response;
 };
 const csrf=html=>{const m=html.match(/name="csrf" value="([a-f0-9]+)"/);assert(m,'CSRF missing');return m[1];};
 let r=await request();assert.equal(r.status,200);let html=await r.text();
 r=await request({operation:'login',login,password,csrf:csrf(html)});assert.equal(r.status,303,'Password step');
 assert(cookie,'Fixture session missing');
 // Password alone cannot authorize either restricted area.
 const protectedUrl=origin+(role==='admin'?'/admin/':'/declarations-vendeur.php');
 assert.equal((await fetch(protectedUrl,{redirect:'manual',headers:{Cookie:cookie}})).status,303,'MFA is mandatory');
 r=await request();assert.equal(r.status,200);html=await r.text();
 const seed=html.match(/<code class="account-secret">([A-Z2-7]{32})<\/code>/);
 assert(seed,'Fixture TOTP setup missing');
 const code=php("require 'src/SiteAccounts.php'; echo SiteAccounts::totp($argv[1],intdiv(time(),30));",[seed[1]]).trim();
 r=await request({operation:'enroll',csrf:csrf(html),code,username:'fixture-admin'});assert.equal(r.status,303,'TOTP enrollment');
 r=await request();assert.equal(r.status,200);html=await r.text();assert(html.includes('account-backup'),'Recovery codes missing');
 r=await request({operation:'done',csrf:csrf(html)});assert.equal(r.status,303,'Complete enrollment');
 return cookie;
}
module.exports={enrollFixture};
