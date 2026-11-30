const assert = require('node:assert/strict');
const { chromium } = require('playwright');

(async () => {
  const base = 'http://localhost:8088';
  const browser = await chromium.launch({headless:true});
  try {
    const page = await browser.newPage({viewport:{width:1440,height:1000}});
    const errors = [];
    page.on('pageerror', err => errors.push(err.message));
    await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
    await page.goto(base+'/wp-login.php');
    await page.locator('#user_login').fill('testadmin');
    await page.locator('#user_pass').fill('ci-fixture-admin-password');
    await Promise.all([page.waitForURL(/\/wp-admin\//),page.locator('#wp-submit').click()]);
    await page.goto(base+'/wp-admin/admin.php?page=site-manager-connection',{waitUntil:'networkidle'});
    const form = page.locator('.sm-workspace');
    assert.equal(await form.locator('[name=editorial_principal]').count(),1);
    const scopes = await form.locator('input[name="scopes[]"]').evaluateAll(nodes=>nodes.map(n=>n.value));
    assert.ok(scopes.includes('site.read'));
    assert.ok(scopes.every(s=>['site.read','site.diagnostics','content.write','seo.write'].includes(s)),JSON.stringify(scopes));
    await page.goto(base+'/wp-admin/admin.php?page=site-manager-tests',{waitUntil:'networkidle'});
    assert.equal(await page.locator('script#sm-local-checks-js').count(),1,'enqueued local check script');
    assert.equal(await page.locator('.sm-workspace script, .sm-workspace style').count(),0,'no directly printed asset tags in plugin page');
    assert.ok(await page.evaluate(()=>typeof window.smLocalChecksConfig==='object'),'localized configuration');
    // Real local AJAX request, not just JavaScript syntax validation.
    const responsePromise=page.waitForResponse(r=>r.url().includes('admin-ajax.php') && (r.request().postData()||'').includes('action=site_manager_acceptance_start'));
    await page.locator('#sm-acceptance-start').click();
    const response=await responsePromise;
    assert.equal(response.status(),200);
    assert.equal((await response.json()).success,true);
    await page.waitForTimeout(500);
    assert.deepEqual(errors,[],'no uncaught browser errors');
    await page.screenshot({path:'artifacts/site-manager-admin/directory-local-check.png',fullPage:true});
    await page.goto(base+'/wp-admin/index.php',{waitUntil:'networkidle'});
    assert.equal(await page.locator('script#sm-local-checks-js,script#sm-remote-checks-js,link#site-manager-admin-css').count(),0,'no plugin assets on ordinary dashboard');
    assert.deepEqual(errors,[]);
    console.log('DIRECTORY_ADMIN_ASSETS_AND_LOCAL_AJAX=PASSED');
  } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exit(1);});
