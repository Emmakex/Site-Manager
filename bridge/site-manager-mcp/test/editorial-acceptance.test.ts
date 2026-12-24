import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { loadConfig } from '../src/config.js';
import { SiteManagerClient } from '../src/site-manager-client.js';
import { validateEditorialAcceptance, EDITORIAL_SCOPE, type EditorialAcceptanceInput } from '../src/editorial-acceptance.js';

const token='a'.repeat(64), connectionId='smc_'+'b'.repeat(32);
const config={restBase:new URL('http://localhost:8088/wp-json/site-manager/v1/'),token,connectionId,timeoutMs:5000,editorialAcceptanceEnabled:true};
const bytes=Buffer.from('524946460400000057454250','hex');
const input: EditorialAcceptanceInput={
  manifest:{run_id:'fixture-run-001',language:'es',title:'Fixture',slug:'fixture-post',
    content:'<h2>Contexto</h2><p>Fixture.</p>',excerpt:'Resumen',alt:'Imagen',
    image:{filename:'fixture.webp',mime:'image/webp',sha256:createHash('sha256').update(bytes).digest('hex'),
      bytes:bytes.length,width:1,height:1}},
  image_base64:bytes.toString('base64'),
};
const identity={connection_id:connectionId,enabled:true,generation:3,scopes:[EDITORIAL_SCOPE]};
const receipt={acceptance_only:true,site_url:'http://localhost:8088/',connection_id:connectionId,generation:3,
  reservation_id:1,post_id:4,attachment_id:5,status:'published_public_verification_incomplete',
  native_published:true,public_verified:false,phase:'public_readback',
  completed_phases:['create_draft','upload_image','apply_alt','assign_featured','publish']};

function fixture(connection:unknown=identity, result:unknown=receipt, status=200) {
  const calls:Array<{path:string;method:string;auth:string|null;body:unknown;redirect:RequestRedirect|undefined}>=[];
  const fetcher=(async (target: URL|RequestInfo, init?:RequestInit)=>{
    const u=new URL(String(target));
    calls.push({path:u.pathname,method:init?.method??'',auth:new Headers(init?.headers).get('authorization'),
      body:typeof init?.body==='string'?JSON.parse(init.body):null,redirect:init?.redirect});
    const isConnection=u.pathname.endsWith('/connection');
    return new Response(JSON.stringify({data:isConnection?connection:result}),{status:isConnection?200:status});
  }) as typeof fetch;
  return {calls,fetcher};
}
test('editorial acceptance is disabled by default and rejects nonlocal configuration',()=>{
  const env={SITE_MANAGER_REST_BASE:'http://localhost:8088/wp-json/site-manager/v1/',SITE_MANAGER_TOKEN:token,SITE_MANAGER_CONNECTION_ID:connectionId};
  assert.equal(loadConfig(env).editorialAcceptanceEnabled,false);
  assert.throws(()=>loadConfig({...env,SITE_MANAGER_REST_BASE:'https://example.test/wp-json/site-manager/v1/',SITE_MANAGER_EDITORIAL_ACCEPTANCE_ENABLED:'true'}),/loopback/);
});
test('strict editorial request and authenticated fixed-route dispatch',async()=>{
  assert.equal(validateEditorialAcceptance(input),true);
  const {calls,fetcher}=fixture(identity,{...receipt,extra_secret:token});
  const result=await new SiteManagerClient(config,fetcher).editorialAcceptance(input);
  assert.deepEqual(result,receipt);
  assert.deepEqual(calls.map(x=>[x.method,x.path]),[
    ['GET','/wp-json/site-manager/v1/connection'],['POST','/wp-json/site-manager/v1/acceptance/editorial/daily']]);
  assert.ok(calls.every(x=>x.auth==='Bearer '+token&&x.redirect==='error'));
  assert.deepEqual(calls[1]?.body,{site_url:receipt.site_url,connection_id:connectionId,generation:3,...input});
  assert.equal(JSON.stringify(result).includes(token),false);
});
test('disabled, foreign target, arbitrary fields and altered bytes never dispatch',async()=>{
  const {calls,fetcher}=fixture();
  await assert.rejects(()=>new SiteManagerClient({...config,editorialAcceptanceEnabled:false},fetcher).editorialAcceptance(input));
  await assert.rejects(()=>new SiteManagerClient({...config,restBase:new URL('https://example.test/wp-json/site-manager/v1/')},fetcher).editorialAcceptance(input));
  const client=new SiteManagerClient(config,fetcher);
  for(const bad of [{...input,confirmed:true},{...input,manifest:{...input.manifest,post_id:1}},
    {...input,image_base64:'AAAA'},{...input,manifest:{...input.manifest,image:{...input.manifest.image,sha256:'f'.repeat(64)}}}]) {
    assert.equal(validateEditorialAcceptance(bad),false);
    await assert.rejects(()=>client.editorialAcceptance(bad));
  }
  assert.equal(calls.length,0);
});
test('fresh scope and receipt identity are mandatory; failed writes are not retried',async()=>{
  for(const bad of [{...identity,enabled:false},{...identity,scopes:['content.write']},{...identity,connection_id:'other'}]){
    const {calls,fetcher}=fixture(bad);
    await assert.rejects(()=>new SiteManagerClient(config,fetcher).editorialAcceptance(input));
    assert.equal(calls.length,1);
  }
  for(const bad of [{...receipt,public_verified:true},{...receipt,generation:4},{...receipt,attachment_id:4}]){
    const {calls,fetcher}=fixture(identity,bad);
    await assert.rejects(()=>new SiteManagerClient(config,fetcher).editorialAcceptance(input),/uncertain/);
    assert.equal(calls.length,2);
  }
  const {calls,fetcher}=fixture(identity,{message:token},409);
  await assert.rejects(()=>new SiteManagerClient(config,fetcher).editorialAcceptance(input),/HTTP 409/);
  assert.equal(calls.length,2);
});

 test('exact replay receipt preserves native identity without claiming new publication',async()=>{
  const replay={...receipt,status:'readback_only'};
  const {calls,fetcher}=fixture(identity,replay);
  assert.deepEqual(await new SiteManagerClient(config,fetcher).editorialAcceptance(input),replay);
  assert.equal(calls.length,2);
});
