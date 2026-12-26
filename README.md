# Hibira Waiting Room for WooCommerce

A fair virtual queue for product drops and flash sales on WooCommerce. Shoppers
without a pass wait their turn on a [Hibira](https://hibira.io) waiting page,
come back with a pass signed with your app secret, and the pass is checked
again at add to cart and at checkout.

![Waiting page](docs/waiting-page.png)
![WooCommerce > Waiting room](docs/admin.png)

## How it works

```
shopper ──► protected page (no valid pass) ──► 302 to https://ws.hibira.io/wait/KEY/ROOM?return=…
waiting page ──► place in line, live updates ──► your turn: back to the page with ?hibira_pass=…
plugin ──► checks the HMAC with the app secret, stores an HttpOnly cookie, redirects to the clean URL
add to cart / checkout ──► pass checked again; the order records the place in line (once per place)
```

- `includes/class-hibira-wr-pass.php`: offline pass check (format in
  pusher-server `docs/waiting-rooms.md`).
- `includes/class-hibira-wr-gate.php`: the redirect on product, shop, cart and
  checkout pages (`template_redirect`).
- `includes/class-hibira-wr-checkout.php`: add to cart (classic and Store API)
  and checkout (classic and block) checks, one order per place.
- `includes/class-hibira-wr-admin.php`: WooCommerce → Waiting room, room
  controls and the waiting page look (logo, brand colour, message, theme,
  hiding "Powered by Hibira" on paid plans) through the signed API.

Fail open: with the "Let shoppers in if the waiting room can't be reached" rule
(`hibira_wr_fail_open`), the gate checks `GET /waitroom/KEY/ROOM` (1.5 s,
`hibira_wr_fail_open_timeout`) before redirecting, caches the answer for 15 s in
a transient, and lets the shopper in on a timeout, network error or 5xx. The
action `hibira_wr_fail_open` fires for each shopper let in this way.

Filters: `hibira_wr_bypass`, `hibira_wr_protected_request`,
`hibira_wr_waiting_page_url`, `hibira_wr_secrets` (add the old secret during a
rotation), `hibira_wr_client`.

## Develop

```sh
php tests/run.php                                         # unit tests
HIBIRA_TEST_HOST=http://127.0.0.1:6001 php tests/run.php  # plus a round trip against a local pusher-server
```

Local server: `STANDALONE_MODE=true ENVIRONMENT=development SERVER_ADDR=127.0.0.1:6001 PUSHER_APP_ID=wp-local PUSHER_APP_KEY=wp-local-key PUSHER_APP_SECRET=wp-local-secret-0123456789abcdef pusher serve`.
`tests/e2e/waiting-room.cjs` drives a real WordPress + WooCommerce site with
Playwright (setup in the header of the file): queue, admit from the admin
page, pass cookie, block checkout, one order per place, add to cart refused
without a pass (classic and Store API), search engines and unprotected
products not affected.
`tests/e2e/one-order-per-place.php` (`wp eval-file`) checks one order per place
with both ways WooCommerce stores orders; run it after any change there.

Release: bump `Version` in `hibira-waiting-room.php` and `Stable tag` in
`readme.txt`, update `CHANGELOG.md`, then publish a GitHub Release tagged
`v<version>`; `release` attaches `hibira-waiting-room.zip` and
`wporg-deploy` publishes trunk, the tag and `.wordpress-org/` assets to
WordPress.org over SVN (repository secret `SVN_PASSWORD`, once the plugin is
approved).

After testing a new WordPress release, raise `Tested up to` in `readme.txt`
and run `wporg-deploy` by hand with **tested_up_to_only**: it changes that header
on the published version, with no new version and no code.

## 中文摘要

WooCommerce 排隊等候室外掛：搶購、限量開賣時，沒有通行證（pass）的顧客會被導到 Hibira 的託管等候頁排隊，
輪到時帶著用 app secret 簽名的 pass 回到商店；外掛在伺服器端驗證 pass、存成 HttpOnly cookie，並在加入購物車與結帳
（傳統結帳與區塊結帳）時再驗一次，每個排隊號碼只能下一張已付款訂單。可設定只保護指定商品/分類、只保護結帳或整個商店；
在「WooCommerce → 等候室」可看即時人數、開啟/暫停/關閉、設定開始時間與手動放行，也能設定等候頁的 Logo、品牌色、說明文字、淺色/深色主題，付費方案可隱藏「Powered by Hibira」。
勾選「等候室連不上時讓顧客直接進入」後，導去等候頁前會先檢查房間狀態（1.5 秒逾時、每個房間 15 秒最多檢查一次），逾時、網路錯誤或 5xx 時直接放行，避免網路問題讓商品頁打不開。預設關閉。
