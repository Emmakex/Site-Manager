#!/usr/bin/env node
'use strict';
// Fixed production origin; anonymous read-only browsing, no form submissions.
const fs=require('node:fs');
const assert=require('node:assert/strict');
const ORIGIN='https://emmake.com';
const ROUTES=['/','/sobre-nosotros/','/nuestras-marcas/','/servicios/','/contacto/','/blog/','/blog/emmake-vision-grupo-estrategia-tecnologia-inteligencia-artificial/'];
const OUT='artifacts/emmake-holding-responsive';
const SIZES=[{width:1440,height:900},{width:390,height:844}];
function allowed(url){try{const u=new URL(url);return u.origin===ORIGIN&&!u.username&&!u.password&&!u.pathname.startsWith('/nuevaweb/')&&!u.pathname.startsWith('/wp-admin/')&&u.pathname!=='/wp-login.php';}catch{return false;}}
function selfTest(){assert(ROUTES.every(r=>allowed(ORIGIN+r)));assert(!allowed('https://outside.test/'));assert(!allowed(ORIGIN+'/nuevaweb/'));assert(!allowed(ORIGIN+'/wp-admin/'));console.log('PASS fixed production browser contract');}
async function run(){
 const {chromium}=require('playwright');const browser=await chromium.launch({headless:true});fs.mkdirSync(OUT,{recursive:true});
 const results=[];
 try{for(const viewport of SIZES){const context=await browser.newContext({viewport,isMobile:viewport.width<500,hasTouch:viewport.width<500,deviceScaleFactor:1,serviceWorkers:'block'});
 await context.route('**/*',async r=>{const q=r.request();if(!['GET','HEAD'].includes(q.method())||!allowed(q.url()))return r.abort();return r.continue();});
 for(const route of ROUTES){const page=await context.newPage();const entry={route,viewport:viewport.width};try{
 const response=await page.goto(ORIGIN+route,{waitUntil:'domcontentloaded',timeout:25000});entry.http=response?.status()??0;
 if(new URL(page.url()).origin!==ORIGIN)throw Error('unexpected origin');
 await page.evaluate(async()=>{await Promise.race([document.fonts.ready,new Promise(r=>setTimeout(r,1500))]);});
 const read=()=>{const visible=e=>!!e&&e.getClientRects().length>0&&getComputedStyle(e).visibility!=='hidden'&&getComputedStyle(e).display!=='none'&&Number(getComputedStyle(e).opacity)>0;const box=e=>{const r=e.getBoundingClientRect();return {left:Math.round(r.left),right:Math.round(r.right),width:Math.round(r.width),height:Math.round(r.height)};};
 const h1=[...document.querySelectorAll('h1')].filter(visible);const brand=document.querySelector('.seo-geo-strategic-brand');const logo=brand?.querySelector('.seo-geo-strategic-brand__logo');const name=brand?.querySelector('.seo-geo-strategic-brand__name');
 const imgs=[...document.querySelectorAll('main img, header img')].filter(visible);
 return {width:innerWidth,document_width:document.documentElement.scrollWidth,overflow:document.documentElement.scrollWidth>innerWidth+4,h1_count:h1.length,main_present:!!document.querySelector('main'),brand_logo_visible:visible(logo),brand_name_visible:visible(name),brand_logo_bounds:visible(logo)?box(logo):null,images_visible:imgs.length,loaded_visible_images:imgs.filter(i=>i.complete&&i.naturalWidth>0).length,broken_completed_images:imgs.filter(i=>i.complete&&i.naturalWidth===0).length,forms:document.querySelectorAll('main form').length};};
 entry.initial=await page.evaluate(read);
 if(viewport.width<500){const buttons=page.locator('header button[aria-expanded], .seo-geo-strategic-header button[aria-expanded], button.wp-block-navigation__responsive-container-open');const count=await buttons.count();for(let i=0;i<Math.min(count,12);i++){const b=buttons.nth(i);if(!await b.isVisible())continue;const aria=await b.getAttribute('aria-expanded');if(aria==='true')continue;await b.click({timeout:3000});entry.menu={trigger_found:true,expanded:await b.getAttribute('aria-expanded'),...await page.evaluate(read)};await page.screenshot({path:OUT+'/'+viewport.width+'-'+(route.replace(/[^a-z0-9]+/g,'-')||'home')+'-menu.png',timeout:10000});break;}}
 await page.screenshot({path:OUT+'/'+viewport.width+'-'+(route==='/'?'home':route.replace(/[^a-z0-9]+/g,'-'))+'.png',timeout:10000});
 }catch(e){entry.error=e.name||'browser_error';}finally{await page.close();results.push(entry);}}
 await context.close();}}finally{await browser.close();}
 const report={site:'emmake-produccion',observed_at:new Date().toISOString(),wordpress_mutations:0,results};fs.writeFileSync(OUT+'/report.json',JSON.stringify(report,null,2));console.log('EMMAKE_HOLDING_RESPONSIVE',JSON.stringify(report));
}
if(process.argv[2]==='--self-test')selfTest();else if(process.argv[2]==='--run')run().catch(e=>{console.error(e.name);process.exitCode=1;});else process.exitCode=2;
