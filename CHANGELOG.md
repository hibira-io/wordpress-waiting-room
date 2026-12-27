# Changelog

## Unreleased

- Setup steps: a waiting room no longer needs a Hibira app first. The first room made at hibira.io gives the App ID, key and secret.

## 0.2.1

- Fixed: on stores that keep orders in WordPress posts (High-Performance Order Storage off), every shopper was refused at checkout with "This place in line has already been used" once the store had any paid order.
- Fixed: a place in line that has paid for one order can no longer pay for another unpaid order made with the same place, on the order-pay page or through the Store API.

## 0.2.0

- New rule "Let shoppers in if the waiting room can't be reached" (off by default). Before sending a shopper without a pass to the waiting page, the plugin checks the room's public status (1.5 s timeout, one check per room every 15 seconds). A timeout, network error or 5xx lets the shopper in, including at add to cart and checkout. Filter `hibira_wr_fail_open_timeout`, action `hibira_wr_fail_open`.

## 0.1.1

- Waiting page look in WooCommerce → Waiting room: logo, brand colour, message, light/dark theme, and hiding "Powered by Hibira" on paid waiting room plans. Saved on the Hibira room.
- The settings page shows a small Hibira header.

## 0.1.0

- First release: send shoppers through a Hibira waiting room on chosen products and categories, checkout only, or the whole shop.
- The pass is checked again at add to cart and at checkout (classic checkout and the checkout block), and each place in line can check out once.
- Tested on WordPress 7.1 and WooCommerce 11.2 (block checkout) with an end-to-end run.
- WooCommerce → Waiting room shows the room's live counters and lets you open, pause, close and let shoppers in.
