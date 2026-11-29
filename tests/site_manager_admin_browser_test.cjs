const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const { chromium } = require('playwright');

(async () => {
  const base = 'http://localhost:8088';
  const output = 'artifacts/site-manager-admin';
  await fs.mkdir(output,{recursive:true});
  const browser = await chromium.launch({headless:true});
  try {
    const page = await browser.newPage({viewport:{width:1440,height:1000}});
    await page.route('**/*',route=>{
      const url=new URL(route.request().url());
      return url.origin===base ? route.continue() : route.abort();
    });
    await page.goto(base+'/wp-login.php',{waitUntil:'domcontentloaded'});
    await page.locator('#user_login').fill('testadmin');
    await page.locator('#user_pass').fill('ci-fixture-admin-password');
    await Promise.all([page.waitForURL(/\/wp-admin\//),page.locator('#wp-submit').click()]);
    for (const [mode,width,height] of [['desktop',1440,1000],['mobile',390,844]]) {
      await page.setViewportSize({width,height});
      for (const [name,slug] of [['dashboard','site-manager'],['connection','site-manager-connection'],['diagnostics','site-manager-diagnostics'],['tests','site-manager-tests']]) {
        const response=await page.goto(base+'/wp-admin/admin.php?page='+slug,{waitUntil:'networkidle'});
        assert.equal(response.status(),200);
        const workspace=page.locator('.sm-workspace');
        assert.equal(await workspace.count(),1,name+' workspace');
        assert.equal(await workspace.locator('h1').count(),1,name+' heading');
        assert.equal(await workspace.locator('nav [aria-current="page"]').count(),1,name+' navigation');
        assert.equal(await page.locator('link#site-manager-admin-css').count(),1,name+' local stylesheet');
        const result=await workspace.evaluate(el=>({width:el.clientWidth,scrollWidth:el.scrollWidth,
          viewport:window.innerWidth,right:el.getBoundingClientRect().right,
          navDisplay:getComputedStyle(el.querySelector('.sm-workspace-nav')).display}));
        assert.equal(result.navDisplay,'flex',name+' applied local style');
        assert.ok(result.right<=width+2&&result.scrollWidth<=result.width+2,JSON.stringify({name,mode,...result}));
        if(name==='dashboard'){
          assert.equal(await workspace.locator('.sm-service').count(),4);
          assert.equal(await workspace.locator('code').count(),0,'no technical data in normal dashboard');
          assert.equal(await workspace.locator('.sm-connection-state').count(),1);
          assert.equal(await workspace.locator('form input[name="action"][value="site_manager_refresh"]').count(),1);
          assert.equal(await workspace.locator('form input[name="_wpnonce"]').count(),1);
        }
        if(name==='connection'){
          assert.equal(await workspace.locator('button[value="generate"]').count(),1);
          assert.equal(await workspace.locator('code:visible').count(),0,'connection identifiers collapsed by default');
          assert.ok(await workspace.locator('input[name="scopes[]"]').count()>0);
        }
        if(name==='tests') assert.equal(await workspace.locator('#sm-acceptance-start').count(),1);
        if(name==='diagnostics') assert.equal(await workspace.locator('code:visible').count(),0,'support information collapsed by default');
        await page.screenshot({path:output+'/'+name+'-'+mode+'.png',fullPage:true});
        console.log('ADMIN_UI_VERIFIED',name,mode,JSON.stringify(result));
      }
    }
    await page.goto(base+'/wp-admin/index.php',{waitUntil:'domcontentloaded'});
    assert.equal(await page.locator('link#site-manager-admin-css').count(),0,'stylesheet must not affect WordPress admin globally');
    console.log('SITE_MANAGER_ADMIN_UI=PASSED');
  } finally { await browser.close(); }
})().catch(err=>{console.error(err.message);process.exit(1);});
