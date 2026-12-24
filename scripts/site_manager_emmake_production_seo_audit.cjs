#!/usr/bin/env node
'use strict';
// Fixed-origin, read-only production SEO/GEO readback. Never retain HTML or credentials.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const ORIGIN = 'https://emmake.com';
const EDITORIAL = '/blog/automatizacion-ia-pymes-como-empezar-medir-retorno/';
const EDITORIAL_ALT = 'Tres profesionales revisan gráficos y procesos de trabajo junto a un ordenador portátil.';
const HOLDING_EDITORIAL = ["/blog/emmake-vision-grupo-estrategia-tecnologia-inteligencia-artificial/","/blog/kairoseth-ingenieria-software-productos-tecnologicos/","/blog/ia-empleado-chatbot-agente-inteligencia-artificial-empresarial/","/blog/gobernar-wordpress-ia-control-editorial-site-manager/","/blog/seo-geo-grupos-empresariales-autoridad-entre-marcas/"];
const ROUTES = [EDITORIAL, ...HOLDING_EDITORIAL, '/', '/servicios/', '/sobre-nosotros/', '/nuestras-marcas/', '/blog/', '/blog-transformacion-digital/', '/contacto/', '/trabaja-con-nosotros/', '/asistentes-virtuales-de-voz/', '/politica-de-privacidad/'];
const ROBOTS_PROBES = ['/robots.txt', '/?robots=1', '/index.php?robots=1'];
const DISCOVERY = [...ROBOTS_PROBES, '/wp-sitemap.xml', '/sitemap_index.xml', '/llms.txt', '/wp-sitemap-posts-post-1.xml', '/post-sitemap.xml'];
const APPROVED = 'Impulsa tu negocio con Emmake: estrategia y transformación digital, desarrollo de soluciones, automatización, marketing y analítica de datos.';
const OUT = 'artifacts/emmake-seo/production-public-seo.json';
function decode(s) {
  return s.replace(/&(#x[\da-f]+|#\d+|amp|quot|apos|lt|gt|nbsp);/gi, (m,v) => {
    const named = {amp:'&',quot:'"',apos:"'",lt:'<',gt:'>',nbsp:' '};
    if (v[0] !== '#') return named[v.toLowerCase()] ?? m;
    const n = v[1].toLowerCase() === 'x' ? parseInt(v.slice(2),16) : Number(v.slice(1));
    return Number.isInteger(n) && n > 0 && n <= 0x10ffff ? String.fromCodePoint(n) : m;
  });
}
function attrs(tag) {
  return Object.fromEntries([...tag.matchAll(/([\w:-]+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/g)].map(a=>[a[1].toLowerCase(),decode(a[2]??a[3]??a[4])]));
}
function inspectEditorial(html, route) {
  const hasClass = (tag, name) => (attrs(tag).class||'').split(/\s+/).includes(name);
  if (route === '/blog/') {
    const card = [...html.matchAll(/<li\b[^>]*>[\s\S]*?<\/li>/gi)]
      .find(x => hasClass(x[0].match(/^<li\b[^>]*>/i)[0], 'post-54410'));
    return {editorial_card_identified:!!card,
      editorial_card_link:!!card && [...card[0].matchAll(/<a\b[^>]*>/gi)].some(x=>[ORIGIN+EDITORIAL,EDITORIAL].includes(attrs(x[0]).href)),
      editorial_card_img_count:card ? (card[0].match(/<img\b/gi)||[]).length : null,
      editorial_card_featured_block:card ? [...card[0].matchAll(/<figure\b[^>]*>/gi)].some(x=>hasClass(x[0],'wp-block-post-featured-image')) : null};
  }
  if (route === EDITORIAL) {
    const images = [...html.matchAll(/<img\b[^>]*>/gi)].map(x=>attrs(x[0]));
    const matching = images.filter(x=>x.alt===EDITORIAL_ALT);
    const schema = [...html.matchAll(/<script\b[^>]*type\s*=\s*['"]application\/ld\+json['"][^>]*>([\s\S]*?)<\/script>/gi)];
    const parsed = schema.map(x=>{try{return JSON.parse(x[1]);}catch{return null;}});
    function articleType(x) {
      if (Array.isArray(x)) return x.some(articleType);
      if (!x || typeof x !== 'object') return false;
      const types = Array.isArray(x['@type'])?x['@type']:[x['@type']];
      return types.some(t=>['Article','BlogPosting','NewsArticle','https://schema.org/Article','https://schema.org/BlogPosting'].includes(t)) || articleType(x['@graph']);
    }
    return {editorial_alt_match_count:matching.length,editorial_image_src_present:matching.some(x=>!!x.src),
      editorial_image_srcset_present:matching.some(x=>!!x.srcset),
      editorial_og_image_present:[...html.matchAll(/<meta\b[^>]*>/gi)].map(x=>attrs(x[0])).some(x=>x.property==='og:image'&&!!x.content),
      valid_jsonld_count:parsed.filter(x=>x!==null).length,article_schema_present:parsed.some(articleType)};
  }
  return {};
}
function inspectHolding(html, route) {
  const anchors=[...html.matchAll(/<a\b[^>]*>/gi)].map(x=>attrs(x[0]));
  const navs=[...html.matchAll(/<nav\b[^>]*>[\s\S]*?<\/nav>/gi)].map(x=>[...x[0].matchAll(/<a\b[^>]*>/gi)].map(a=>attrs(a[0]).href).filter(Boolean));
  const links=anchors.map(a=>a.href).filter(Boolean);
  const sameOriginPath=h=>{try{const u=new URL(h,ORIGIN);return u.origin===ORIGIN?u.pathname:null;}catch{return null;}};
  const known=['/','/sobre-nosotros/','/nuestras-marcas/','/servicios/','/blog/','/contacto/'];
  const brandHosts=['kairoseth.com','iaempleado.com','gslhub.com','fliparas.com','eduardoyauriluna.com'];
  const hosts=links.map(h=>{try{return new URL(h,ORIGIN).hostname.replace(/^www\./,'');}catch{return ''; }});
  const imageTags=[...html.matchAll(/<img\b[^>]*>/gi)].map(x=>attrs(x[0]));
  const hasText=t=>decode(html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')).includes(t);
  return {staging_link_count:links.filter(h=>sameOriginPath(h)?.startsWith('/nuevaweb/')).length,
    nav_link_counts:navs.map(n=>n.length),
    corporate_nav_coverage:known.filter(p=>navs.some(n=>n.some(h=>sameOriginPath(h)===p))),
    ...(route==='/'?{holding_home_copy_present:hasText('De la oportunidad al desarrollo empresarial')&&hasText('Ideas para construir el futuro empresarial'),
      strategic_brand_logo_present:html.includes('seo-geo-strategic-brand__logo'),
      strategic_brand_name_present:html.includes('seo-geo-strategic-brand__name')}:{}),
    ...(['/nuestras-marcas/','/sobre-nosotros/','/servicios/'].includes(route)?{linked_brand_hosts:brandHosts.filter(h=>hosts.includes(h))}:{}),
    ...(route==='/contacto/'?{form_count:(html.match(/<form\b/gi)||[]).length,contact_form_fields_present:/<textarea\b/i.test(html)&&/<input\b[^>]*type\s*=\s*['"]?email\b/i.test(html)}:{}),
    ...(HOLDING_EDITORIAL.includes(route)?{image_count:imageTags.length,images_with_alt_count:imageTags.filter(a=>!!a.alt).length}:{}),
  };
}
function inspectHtml(html, route, header) {
  const metas=[...html.matchAll(/<meta\b[^>]*>/gi)].map(x=>attrs(x[0]));
  const links=[...html.matchAll(/<link\b[^>]*>/gi)].map(x=>attrs(x[0]));
  const desc=metas.filter(x=>x.name?.toLowerCase()==='description');
  const canonical=links.filter(x=>x.rel?.toLowerCase()==='canonical');
  const robots=metas.filter(x=>['robots','googlebot','bingbot'].includes(x.name?.toLowerCase()));
  return {...inspectEditorial(html,route),...inspectHolding(html,route),title_present:!!html.match(/<title\b[^>]*>\s*[^<\s]/i),
    description_count:desc.length,description_length:desc[0]?.content?.length??0,
    ...(route==='/servicios/'?{approved_description_exact:desc.length===1&&desc[0].content===APPROVED}:{}),
    canonical_count:canonical.length,canonical_exact:canonical.length===1&&canonical[0].href===ORIGIN+route,
    noindex:robots.some(x=>/\bnoindex\b/i.test(x.content??''))||/\bnoindex\b/i.test(header),
    h1_count:(html.match(/<h1(?:\s|>)/gi)||[]).length,
    jsonld_count:(html.match(/<script\b[^>]*type\s*=\s*['"]application\/ld\+json['"][^>]*>/gi)||[]).length,
    og_title_present:metas.some(x=>x.property==='og:title'&&!!x.content),
    og_description_present:metas.some(x=>x.property==='og:description'&&!!x.content)};
}
function inspectDiscovery(body,route) {
  if(ROBOTS_PROBES.includes(route)){
    let agents=[],rules=false,blocked=false;
    for(const line of body.split(/\r?\n/)){
      const m=line.replace(/#.*/,'').trim().match(/^([^:]+):\s*(.*)$/);
      if(!m)continue;
      const key=m[1].toLowerCase(),v=m[2].trim();
      if(key==='user-agent'){if(rules){agents=[];rules=false;}agents.push(v);}
      if(['allow','disallow'].includes(key)){rules=true;if(key==='disallow'&&v==='/'&&agents.includes('*'))blocked=true;}
    }
    return {robots_directives_present:/^\s*user-agent\s*:/im.test(body),wildcard_disallow_root:blocked,sitemap_directive_present:/^sitemap:\s*https:\/\/emmake\.com\//im.test(body)};
  }
  if(route==='/llms.txt')return {nonempty:!!body.trim(),markdown_like:/^#{1,3}\s+/m.test(body),contains_staging_link:/https:\/\/emmake\.com\/nuevaweb\//i.test(body)};
  return {editorial_url_present:[...body.matchAll(/<loc\b[^>]*>\s*([^<]+?)\s*<\/loc>/gi)].some(x=>decode(x[1])===ORIGIN+EDITORIAL),sitemap_like:/<(?:sitemapindex|urlset)\b/i.test(body),contains_staging_link:/https:\/\/emmake\.com\/nuevaweb\//i.test(body)};
}
async function request(route){
  const c=new AbortController(),timer=setTimeout(()=>c.abort(),18000);
  try{
    const r=await fetch(ORIGIN+route,{method:'GET',redirect:'manual',signal:c.signal,headers:{accept:'text/html,application/xml,text/plain;q=0.9'}});
    const result={route,http_status:r.status,content_type:(r.headers.get('content-type')||'').split(';')[0]};
    if(r.status!==200){const loc=r.headers.get('location');if(loc){try{const u=new URL(loc,ORIGIN);result.redirect_same_origin=u.origin===ORIGIN;result.redirect_to_robots=u.origin===ORIGIN&&u.pathname==='/robots.txt';}catch{result.redirect_same_origin=false;}}await r.body?.cancel();return result;}
    const reader=r.body.getReader(),chunks=[];let total=0;
    for(;;){const {done,value}=await reader.read();if(done)break;total+=value.byteLength;if(total>3000000){await reader.cancel();return {...result,error:'body_limit'};}chunks.push(Buffer.from(value));}
    const body=Buffer.concat(chunks).toString('utf8');
    return {...result,...(ROUTES.includes(route)?inspectHtml(body,route,r.headers.get('x-robots-tag')||''):inspectDiscovery(body,route))};
  }catch(e){return {route,http_status:0,error:e.name==='AbortError'?'timeout':'request_failed'};}
  finally{clearTimeout(timer);}
}
function selfTest(){
  assert.equal(ROUTES.length,16);assert.equal(new Set([...ROUTES,...DISCOVERY]).size,24);
  assert.deepEqual(inspectHolding('<nav><a href="/contacto/">Contacto</a></nav><a href="/nuevaweb/blog/">Staging</a>', '/').corporate_nav_coverage,['/contacto/']);
  assert.equal(inspectHolding('<a href="/nuevaweb/blog/">Staging</a>', '/').staging_link_count,1);
  assert(inspectHolding('<p>De la oportunidad al desarrollo empresarial</p><p>Ideas para construir el futuro empresarial</p>','/').holding_home_copy_present);
  assert([...ROUTES,...DISCOVERY].every(r=>/^\/[a-z0-9/._-]*$/.test(r)||ROBOTS_PROBES.includes(r)));
  const html='<title>Servicios</title><meta name="description" content="'+APPROVED.replace('ó','&#243;')+'"><link rel="canonical" href="'+ORIGIN+'/servicios/"><h1>Servicios</h1>';
  const good=inspectHtml(html,'/servicios/','');assert(good.approved_description_exact&&good.canonical_exact&&!good.noindex&&good.h1_count===1);
  assert(!inspectHtml(html.replace('Impulsa','Otro'),'/servicios/','').approved_description_exact);
  assert(inspectHtml(html,'/servicios/','noindex').noindex);
  assert(inspectDiscovery('User-agent: *\nDisallow: /','/robots.txt').wildcard_disallow_root);
  assert(inspectDiscovery('User-agent: *\nDisallow: /wp-admin/','/?robots=1').robots_directives_present);
  assert(!inspectDiscovery('<html>Not found</html>','/index.php?robots=1').robots_directives_present);
  assert(!inspectDiscovery('User-agent: GPTBot\nDisallow: /\nUser-agent: *\nDisallow: /wp-admin/','/robots.txt').wildcard_disallow_root);
  assert(inspectDiscovery('<urlset></urlset>','/wp-sitemap.xml').sitemap_like);
  const card='<li class="wp-block-post post-54410"><figure class="wp-block-post-featured-image"><a href="'+ORIGIN+EDITORIAL+'"><img src="a.webp"></a></figure></li>';
  assert(inspectEditorial(card,'/blog/').editorial_card_featured_block);
  assert(inspectEditorial(card,'/blog/').editorial_card_link);
  assert.equal(inspectEditorial(card,'/blog/').editorial_card_img_count,1);
  assert.equal(inspectEditorial('<li class="post-54410"><h3>Title</h3></li>','/blog/').editorial_card_img_count,0);
  assert.equal(inspectEditorial('<li class="post-10"><img src="a.webp"></li>','/blog/').editorial_card_img_count,null);
  assert(inspectEditorial('<img src="a.webp" alt="'+EDITORIAL_ALT+'"><script type="application/ld+json">{"@graph":[{"@type":"BlogPosting"}]}</script>',EDITORIAL).article_schema_present);
  assert(inspectDiscovery('<urlset><url><loc>'+ORIGIN+EDITORIAL+'</loc></url></urlset>','/wp-sitemap-posts-post-1.xml').editorial_url_present);
  assert(!inspectDiscovery('<urlset><url><loc>'+ORIGIN+EDITORIAL+'extra</loc></url></urlset>','/wp-sitemap-posts-post-1.xml').editorial_url_present);
  console.log('PASS production fixed-origin SEO/GEO readback contract');
}
async function run(){
  const results=[];const routes=[...ROUTES,...DISCOVERY];for(let i=0;i<routes.length;i+=3)results.push(...await Promise.all(routes.slice(i,i+3).map(request)));
  const report={site:'emmake-produccion',observed_at:new Date().toISOString(),wordpress_mutations:0,results};
  fs.mkdirSync(path.dirname(OUT),{recursive:true});fs.writeFileSync(OUT,JSON.stringify(report,null,2)+'\n');
  console.log(JSON.stringify(report));
}
if(process.argv[2]==='--self-test')selfTest();else if(process.argv[2]==='--run')run().catch(()=>{process.exitCode=1;});else process.exitCode=2;
