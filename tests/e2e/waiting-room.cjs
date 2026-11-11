// End-to-end run against a real WordPress + WooCommerce site and a local Hibira server.
//
//   node tests/e2e/waiting-room.cjs [screenshot dir]
//
// Needs: WordPress on http://127.0.0.1:8090 (admin / admin-local-pass) with
// WooCommerce (store country Singapore, so the address has no state), cash on delivery, this plugin active, a product with slug
// winter-drop-sneaker in the category "Limited drops" and an unprotected
// product with slug everyday-tee; pusher-server on http://127.0.0.1:6001 with
// the app wp-local / wp-local-key / wp-local-secret-0123456789abcdef.
const { chromium } = require('playwright');

const SITE = process.env.WP_URL || 'http://127.0.0.1:8090';
const HIBIRA = process.env.HIBIRA_URL || 'http://127.0.0.1:6001';
const OUT = process.argv[2] || '.';
const ROOM = process.env.ROOM || 'winter-drop-' + Date.now().toString(36);
const PRODUCT = SITE + '/product/winter-drop-sneaker/';
const LOGO = process.env.LOGO || SITE + '/wp-content/uploads/demo/northwind-logo.png';

function expect(ok, what) {
  if (!ok) throw new Error('expected: ' + what);
  console.log('ok -', what);
}

async function shot(page, name) {
  await page.screenshot({ path: `${OUT}/${name}.png`, fullPage: false });
}

async function placeOrder(page) {
  await page.goto(SITE + '/checkout/');
  await page.waitForSelector('.wc-block-checkout', { timeout: 30000 });
  const fill = async (sel, v) => {
    const el = page.locator(sel).first();
    if ((await el.count()) && (await el.isVisible())) await el.fill(v);
  };
  await fill('#email', 'shopper@example.com');
  for (const kind of ['shipping', 'billing']) {
    await fill(`#${kind}-first_name`, 'Mei');
    await fill(`#${kind}-last_name`, 'Lin');
    await fill(`#${kind}-address_1`, '1 Market St');
    await fill(`#${kind}-city`, 'Singapore');
    await fill(`#${kind}-postcode`, '018989');
  }
  await page.waitForTimeout(1500);
  await page.locator('.wc-block-components-checkout-place-order-button').click();
}

let current = null;

(async () => {
  const browser = await chromium.launch();
  const admin = await (await browser.newContext({ viewport: { width: 1280, height: 900 } })).newPage();
  admin.on('pageerror', (e) => console.log('admin pageerror', e.message));

  await admin.goto(SITE + '/wp-login.php');
  await admin.fill('#user_login', 'admin');
  await admin.fill('#user_pass', 'admin-local-pass');
  await admin.click('#wp-submit');
  await admin.waitForURL(/wp-admin/);

  // Settings: app, room, the "Limited drops" category, turned on.
  await admin.goto(SITE + '/wp-admin/admin.php?page=hibira-waiting-room');
  await admin.fill('#hibira-wr-app', 'wp-local');
  await admin.fill('#hibira-wr-key', 'wp-local-key');
  await admin.fill('#hibira-wr-secret', 'wp-local-secret-0123456789abcdef');
  await admin.fill('#hibira-wr-host', HIBIRA);
  await admin.fill('#hibira-wr-room', ROOM);
  await admin.check('input[name="hibira_wr_scope"][value="products"]');
  await admin.evaluate(() => {
    const s = document.querySelector('#hibira-wr-cats');
    for (const o of s.options) o.selected = o.textContent === 'Limited drops';
    window.jQuery && window.jQuery(s).trigger('change');
  });
  await admin.check('input[name="hibira_wr_enabled"]');
  await admin.click('form[action="options.php"] #submit');
  await admin.waitForSelector('text=This room does not exist on Hibira yet');

  // Create the room on Hibira, then pause it so shoppers queue.
  await admin.fill('#hibira-wr-title', 'Winter Drop');
  await admin.fill('#hibira-wr-rate', '30');
  await admin.click('text=Create the waiting room');
  await admin.waitForSelector('.hibira-wr-state-open');
  await admin.click('button:has-text("Pause")');
  await admin.waitForSelector('.hibira-wr-state-paused');
  expect(true, 'room created and paused from the admin page');

  // The waiting page's look, saved on Hibira through the room form.
  await admin.fill('#hibira-wr-logo', LOGO);
  await admin.waitForSelector('.wp-picker-container');
  await admin.evaluate(() => window.jQuery('#hibira-wr-color').wpColorPicker('color', '#2f6fed'));
  await admin.fill('#hibira-wr-message', 'Winter Drop sneakers: 2 pairs per order. Thanks for waiting!');
  await admin.check('input[name="theme"][value="light"]');
  await admin.check('input[name="hide_powered_by"]');
  await admin.click('text=Save room');
  await admin.waitForSelector('.notice-success');
  const look = await admin.evaluate(() => ({
    logo: document.querySelector('#hibira-wr-logo').value,
    color: document.querySelector('#hibira-wr-color').value,
    theme: document.querySelector('input[name="theme"]:checked').value,
    hide: document.querySelector('input[name="hide_powered_by"]').checked,
  }));
  expect(look.logo === LOGO && look.color === '#2f6fed' && look.theme === 'light' && look.hide, 'look saved on Hibira and read back (' + JSON.stringify(look) + ')');
  expect((await admin.locator('h1.hibira-wr-title img').count()) === 1, 'settings page has the Hibira header');
  await shot(admin, 'admin-look');

  // Shopper A and B open the drop and land in the queue.
  const ctxA = await browser.newContext({ viewport: { width: 1280, height: 860 } });
  const a = await ctxA.newPage();
  current = a;
  await a.goto(PRODUCT);
  await a.waitForURL((u) => u.href.startsWith(HIBIRA + '/wait/wp-local-key/' + ROOM));
  expect(new URL(a.url()).searchParams.get('return') === PRODUCT, 'redirected to the waiting page with return = product URL');
  await a.waitForTimeout(2500);
  const page = await a.evaluate(() => ({ img: [...document.images].map((i) => i.src), text: document.body.innerText }));
  expect(page.img.includes(LOGO) && page.text.includes('2 pairs per order') && !/Powered by/i.test(page.text), 'waiting page shows the logo and message, without Powered by');
  await shot(a, 'waiting-page-en-desktop');

  const ctxB = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true });
  const b = await ctxB.newPage();
  await b.goto(PRODUCT);
  await b.waitForURL((u) => u.href.startsWith(HIBIRA + '/wait/'));
  await b.waitForTimeout(2500);
  await shot(b, 'waiting-page-en-mobile');
  // Same browser, so the stored ticket keeps B's place; only the language changes.
  const zhUrl = new URL(b.url());
  zhUrl.searchParams.set('lang', 'zh-TW');
  await b.emulateMedia({ colorScheme: 'dark' });
  await b.goto(zhUrl.toString());
  await b.waitForTimeout(2500);
  await shot(b, 'waiting-page-zh-TW-mobile-dark');

  await admin.reload();
  await admin.waitForSelector('.hibira-wr-stats');
  const waiting = await admin.textContent('.hibira-wr-stats div:first-child dd');
  expect(waiting.trim() === '2', 'admin shows 2 waiting (got ' + waiting.trim() + ')');
  await shot(admin, 'admin-room-paused');

  // Let one shopper in: A comes back to the product page with a pass.
  await admin.fill('.hibira-wr-admit input[name="count"]', '1');
  await admin.click('.hibira-wr-admit button');
  await admin.waitForSelector('.notice-success');
  await a.waitForURL((u) => u.href === PRODUCT, { timeout: 30000 });
  const cookies = await ctxA.cookies(SITE);
  expect(cookies.some((c) => c.name === 'hibira_wr_' + ROOM && c.httpOnly), 'pass stored in an HttpOnly cookie, URL cleaned');
  await shot(a, 'product-after-wait');
  expect(b.url().startsWith(HIBIRA), 'shopper B still waiting');

  // A buys.
  await a.click('button[name="add-to-cart"], .single_add_to_cart_button');
  await a.waitForLoadState('networkidle');
  await placeOrder(a);
  await a.waitForURL(/order-received/, { timeout: 30000 });
  expect(true, 'shopper A placed an order');
  const orderId = a.url().match(/order-received\/(\d+)/)[1];

  // The same pass cannot buy twice.
  await a.goto(PRODUCT);
  await a.click('.single_add_to_cart_button');
  await a.waitForLoadState('networkidle');
  await placeOrder(a);
  const err = a.locator('text=already been used for an order');
  await err.first().waitFor({ timeout: 30000 });
  expect(true, 'second order with the same place in line refused');
  await shot(a, 'checkout-second-order-refused');

  // A shopper without a pass cannot add the drop to the cart by URL.
  const c = await (await browser.newContext({ viewport: { width: 1280, height: 860 } })).newPage();
  await c.goto(SITE + '/product/everyday-tee/?add-to-cart=' + process.env.DROP_ID);
  const notice = (await c.locator('.woocommerce-error, .wc-block-components-notice-banner.is-error').allTextContents()).join(' ');
  expect(/waiting room/.test(notice), 'add to cart by URL without a pass shows the waiting room notice');
  const back = new URL(await c.locator('.woocommerce-error a, .wc-block-components-notice-banner.is-error a').first().getAttribute('href'));
  expect(back.searchParams.get('return') === PRODUCT, 'the notice links to the queue with the drop as the return page');
  await shot(c, 'add-to-cart-refused');
  const cart = await (await c.request.get(SITE + '/wp-json/wc/store/v1/cart')).json();
  expect(cart.items.length === 0, 'cart is still empty');
  const viaApi = await c.request.post(SITE + '/wp-json/wc/store/v1/cart/add-item', {
    headers: { Nonce: (await c.request.get(SITE + '/wp-json/wc/store/v1/cart')).headers()['nonce'] },
    data: { id: Number(process.env.DROP_ID), quantity: 1 },
  });
  const apiBody = await viaApi.text();
  expect(viaApi.status() >= 400 && /waiting room/.test(apiBody), 'Store API add-item without a pass is refused (' + viaApi.status() + ')');
  // ...but can still buy an unprotected product.
  await c.goto(SITE + '/product/everyday-tee/');
  expect(c.url().startsWith(SITE), 'unprotected product opens without waiting');

  // A search engine can read the drop page.
  const bot = await (await browser.newContext({ userAgent: 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' })).newPage();
  await bot.goto(PRODUCT);
  expect(bot.url() === PRODUCT, 'search engine reads the product page');

  // The order shows the place in line.
  await admin.goto(SITE + '/wp-admin/admin.php?page=wc-orders&action=edit&id=' + orderId);
  await admin.waitForSelector('text=Waiting room: place #1');
  expect(true, 'order shows the place in line');
  await shot(admin, 'admin-order');

  await admin.goto(SITE + '/wp-admin/admin.php?page=hibira-waiting-room');
  await admin.waitForSelector('.hibira-wr-stats');
  await admin.screenshot({ path: `${OUT}/admin-settings-full.png`, fullPage: true });

  await browser.close();
  console.log('all passed');
})().catch(async (e) => {
  console.error('FAIL', e.message);
  if (current) await current.screenshot({ path: `${OUT}/failure.png`, fullPage: true }).catch(() => {});
  process.exit(1);
});
