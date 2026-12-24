# Revolut Pay for Coreshop

`core45/coreshop-revolut` adds **Revolut Pay** to a Coreshop shop, as payment method **ID 14**.

This guide is for shop owners and starts from zero. You do not need a Revolut account to begin. You can test everything with pretend money first, and open the real account in the meantime.

| You are here | Go to |
|---|---|
| I have no Revolut account | [Register with Revolut](#register-with-revolut) |
| I want to test without real money | [docs/SANDBOX.md](docs/SANDBOX.md) |
| I already have keys | [Quick start](#quick-start) |
| My tests passed and I want real payments | [Go live](#go-live) |
| I need to refund a customer | [Refund a payment](#refund-a-payment) |
| Something does not work | [Troubleshooting](#troubleshooting) |
| I am a developer | [docs/DEVELOPERS.md](docs/DEVELOPERS.md) |

## Contents

1. [What you get](#what-you-get)
2. [Quick start](#quick-start)
3. [Register with Revolut](#register-with-revolut)
4. [Get the keys](#get-the-keys)
5. [Install](#install)
6. [Configure](#configure)
7. [Test in the sandbox](#test-in-the-sandbox)
8. [Go live](#go-live)
9. [Daily use](#daily-use)
   - [Refund a payment](#refund-a-payment)
   - [Exceptions and what to do](#exceptions-and-what-to-do)
   - [Find problems](#find-problems)
10. [Troubleshooting](#troubleshooting)
11. [Reference](#reference)

## What you get

The customer chooses Revolut Pay at checkout and lands on a payment page in your shop. The page shows the amount and one Revolut Pay button. The customer pays with a Revolut account, or with a card as a guest.

When an order is paid, Revolut sends a message to your shop. This message is called a **webhook**. The shop then asks Revolut whether the money really arrived, and only then marks the order as paid. Card numbers never reach your shop.

![Payment page of the shop with the order number, the amount and the Revolut Pay button](docs/images/payment-page.png)

| Included | Not included |
|---|---|
| Payment by Revolut account or card, through Revolut Pay | Saved cards and subscriptions |
| Full and partial refunds from the admin panel | Reserving money now and taking it later (pre-authorisation) |
| Automatic check for missed payments every 15 minutes | Fast checkout (Revolut collecting the delivery address) |
| Texts in English and Polish | Payments at a till (POS) |

**Currencies:** PLN, EUR, USD, GBP, CHF, CZK, DKK, HUF, NOK, RON and SEK. Your Revolut account must accept the currency too. See [Revolut's currency page](https://help.revolut.com/en-PL/business/help/merchant-accounts/payments/in-which-currencies-can-i-accept-payments/).

**Requirements:**

- a Coreshop shop on PHP 8.4 or newer and Laravel 13. The package does not work in other Laravel shops;
- `core45/coreshop-payments-core` 1.4 or newer;
- a public `https` address, so that Revolut can reach the shop;
- someone who can run commands in the shop folder and edit its `.env` file. If that is not you, give this guide to your developer or hosting company.

## Quick start

This is the whole path on one page. Each step links to the details. Start on a [test copy of the shop](docs/SANDBOX.md#get-a-test-copy-of-the-shop), not on the live one.

1. [Create a sandbox account and copy its two keys](docs/SANDBOX.md#part-a-create-the-sandbox).
2. [Back up the database and install the package](#install-step-1-back-up-the-database).
3. [Check the shop duties](#install-step-4-check-the-shop-duties). Without them the payment button may not appear.
4. [Check the shop address](#step-1-check-the-shop-address).
5. [Put the two keys in `.env`](#step-2-fill-in-the-settings), with `REVOLUT_ENABLED=false`.
6. [Register the webhook](#step-3-register-the-webhook) and copy its secret into `.env`.
7. [Check the scheduler](#step-4-check-the-scheduler).
8. [Switch Revolut Pay on](#step-5-switch-it-on).
9. [Pay a test order](docs/SANDBOX.md#test-1-first-successful-payment).

**It worked if** the shop shows its order confirmation page and the order is marked **Paid** in the admin panel. If not, go to [Troubleshooting](#troubleshooting).

## Register with Revolut

You need **two approvals** from Revolut, one after the other:

| | What it is | Where |
|---|---|---|
| 1 | **Revolut Business account**: the account of your company | <https://business.revolut.com/signup> |
| 2 | **Merchant account**: the permission to take payments from customers | <https://business.revolut.com/merchant> |

Revolut Pay needs the Merchant account. A Business account alone is not enough.

> **You do not have to wait.** Send the application, then test in the sandbox while Revolut reviews it.

### Check that you can apply

- Freelancer accounts are not supported in Revolut Business.
- Revolut limits Merchant accounts by country and by industry. Read [who can apply for a Merchant account](https://help.revolut.com/business/help/merchant-accounts/setting-up-a-merchant-account/who-can-apply-for-a-merchant-account/) and the [list of prohibited and restricted industries](https://help.revolut.com/help/merchant-accounts/setting-up-a-merchant-account/prohibited-and-restricted-industries-business-models-for-a-merchant-account/business/). A restricted industry may need extra documents.
- Check the cost. Open [Revolut's price page](https://www.revolut.com/en-PL/business/accept-payments-pricing/) and **choose your own country**, because the link opens the page for Poland. Then ask Revolut which fee applies to **Revolut Pay** payments in your shop. This guide gives no figures, because they change.

### Open the Business account

1. Open <https://business.revolut.com/signup>.
2. Follow the form. Revolut asks about the company and the people behind it. Its page on [onboarding information](https://help.revolut.com/en-US/business/help/setting-up-an-account/onboarding/additional-information-needed-for-onboarding/) shows what it may ask for. The list differs by country.
3. Wait until the account is fully verified.

**It worked if** you can log in at <https://business.revolut.com> and Revolut no longer asks you to finish verification.

### Prepare your website

You give Revolut the address of your website when you apply. Expect Revolut to want a working site. Before you apply, check that it shows:

- products with descriptions and prices;
- the company name, address and contact details;
- the terms of sale, the returns policy and the privacy policy.

This list is our advice. It is not an official Revolut checklist.

### Apply for the Merchant account

1. Log in and open <https://business.revolut.com/merchant>.
2. Enter your website, the payment volume you expect and your business category.
3. Submit. This starts Revolut's review of your business.
4. Wait for the answer. If Revolut refuses, it gives the reason. Fix it and apply again.

**It worked if** Revolut tells you by email that the application is approved. You can then create real keys.

## Get the keys

The package needs **two keys and one webhook secret**. The sandbox and the real account each have their own set. **Never mix them.**

| Value | Where it comes from | Name in `.env` | May it be public? |
|---|---|---|---|
| **Secret key** (Revolut calls it the API key) | [API Console](https://developer.revolut.com/console) | `REVOLUT_SECRET_KEY` | **No.** It gives access to your payments |
| **Public key** (Revolut also calls it the SDK key) | [API Console](https://developer.revolut.com/console) | `REVOLUT_PUBLIC_KEY` | Yes. It is visible on the payment page |
| **Webhook secret**, starts with `wsk_` | Printed by `php artisan revolut:webhook` | `REVOLUT_WEBHOOK_SECRET` | **No.** It proves that a message is from Revolut |

Keep the secret key and the webhook secret in `.env` only. Never put them in an email, a chat, a screenshot or git.

**Sandbox keys:** see [Part A of the sandbox guide](docs/SANDBOX.md#part-a-create-the-sandbox).

### Production keys

You need the approved Merchant account and the **Manage API** permission in Revolut Business.

1. Open the [API Console](https://developer.revolut.com/console).
2. In the account switcher, top right, choose your real account. The Sandbox banner must be gone.
3. Open **API keys** and click **New**.
4. Choose the product **Merchant**.
5. Select these permissions and nothing else:

   | Resource | Read | Write |
   |---|---|---|
   | Orders | yes | yes |
   | Webhooks | yes | yes |

   Refunds are part of Orders.
6. Give the key a name, for example `Shop`.
7. Decide about the two optional fields. If you are not sure, leave both empty.
   - **Expiry date:** from that day the shop cannot use the key. If you set one, put a reminder in your calendar to replace the key earlier.
   - **IP allowlist:** only requests from these addresses are accepted. Enter the **outgoing** IP address of your shop's server. Your hosting company can tell you. You can also run `curl -s https://checkip.amazonaws.com` on the server. If the address changes later, payments stop.
8. Click **Create API key**. Revolut may ask you to confirm that it is you.
9. **Copy the key now. It is shown only once.** If you lose it, create a new one.
10. Go to **Home**. In the **SDK keys** box on the right, copy the **Merchant Public key**. It is created for you and starts with `pk_`.

> **Do not add a signing key.** If you select permissions of other products, the console may require one. Revolut then expects every request to be signed, and this package does not sign requests. Merchant permissions alone do not need a signing key.

## Install

Run all commands in the folder of the shop you are installing on, where `composer.json` is. Replace `https://shop.example.com` with the address of **that** shop everywhere.

### Install, step 1: Back up the database

Use the backup function of your hosting panel, or ask your hosting company. If the shop uses MySQL and you have a terminal, run this with your own user and database name:

```bash
mysqldump -u DB_USER -p DB_NAME > ~/shop-backup.sql
```

It asks for the database password and prints nothing more. Check that the file exists and is not empty:

```bash
ls -lh ~/shop-backup.sql
```

The file contains customer data. Keep it outside the shop folder and delete it when you no longer need it.

### Install, step 2: Install the package

1. Tell Composer where the packages are. These commands print nothing when they succeed:

   ```bash
   composer config repositories.coreshop-payments-core vcs https://github.com/core45/coreshop-payments-core
   composer config repositories.coreshop-revolut vcs https://github.com/core45/coreshop-revolut
   ```

   If `composer.json` already lists `coreshop-payments-core`, skip the first line.

2. Install:

   ```bash
   composer require core45/coreshop-payments-core:^1.4 core45/coreshop-revolut:^1.0
   ```

   The output contains a line like this:

   ```text
     - Installing core45/coreshop-revolut (v1.0.0): Extracting archive
   ```

3. Create the database table for refunds. On a live server Laravel asks you to confirm.

   ```bash
   php artisan migrate
   ```

   ```text
     2026_12_22_100000_create_revolut_refunds_table ................. 0.99ms DONE
   ```

   **Do not skip this.** Without the table, the admin pages of orders paid with Revolut Pay do not open.

### Install, step 3: Check the installation

```bash
php artisan route:list --path=payment/revolut
```

**It worked if** the last line says `Showing [5] routes`.

Then check the payment method number:

```bash
grep -n "= 14;" vendor/core45/coreshop-payments-core/src/Enums/PaymentMethodId.php
```

```text
38:    case Revolut = 14;
```

The line number may differ. If nothing is printed, `coreshop-payments-core` is older than 1.2. Repeat step 2. If `config/payment-methods.php` in the shop already uses number 14 for another method, stop and ask your developer.

### Install, step 4: Check the shop duties

The shop itself must provide a few things. The person who built it may have done them already.

| # | What the shop needs | How to check | Who can fix it |
|---|---|---|---|
| 1 | **Page scripts.** Without them there is no payment button | `grep -n "@stack('scripts')" resources/views/layouts/front.blade.php` prints one line | Developer |
| 2 | **Refund button** on the order pages | `grep -rln "RefundOrderAction::make" app/Filament/Resources/Orders` prints at least one file | Developer |
| 3 | **Scheduler**, for the check of missed payments | See [Configure, step 4](#step-4-check-the-scheduler) | You or your hosting company |
| 4 | **Search engines** stay away from payment pages | `curl -s https://shop.example.com/robots.txt \| grep "/payment/"` prints `Disallow: /payment/`. A line such as `/en/payment/` is not enough | You, if the file `public/robots.txt` exists: add the line. Otherwise the developer |
| 5 | **Back button:** browsers must not keep old payment pages | `grep -n "revolut.pay" app/Http/Middleware/AllowBackForwardCache.php` prints one line, or says "No such file" | Developer |
| 6 | **Security policy** allows Revolut, if the shop has one | `curl -sI https://shop.example.com \| grep -i "content-security-policy"` prints nothing | Developer, if a line is printed |
| 7 | **Main currency** is the same in the settings and in the list of currencies. If not, the shop can charge the right number in the wrong currency | The command below prints the same code twice, for example `PLN PLN` | Developer |

```bash
php artisan tinker --execute 'echo config("money.defaultCurrency"), " ", App\Models\Currency::where("main_currency", true)->value("code"), PHP_EOL;'
```

If a check for a developer fails, send this text:

```text
We are adding Revolut Pay (core45/coreshop-revolut) to our Coreshop shop.
Please check and fix the seven "Shop duties":
https://github.com/core45/coreshop-revolut/blob/main/docs/DEVELOPERS.md#shop-duties
These checks failed: [write the numbers here]
Please tell me when each one is done. Do not run "php artisan route:cache" on the shop.
```

## Configure

### Step 1: Check the shop address

`APP_URL` in `.env` must be the final `https` address of the shop, exactly as customers see it. If your shop opens at `https://www.example.com`, then `https://example.com` is wrong. Revolut sends its webhooks to an address made from `APP_URL`, and a redirect on the way can lose them.

Send an empty test message to the shop. Run this from a computer outside the server's network:

```bash
curl -s -o /dev/null -w "%{http_code}\n" -X POST https://shop.example.com/payment/revolut/webhook
```

| Answer | Meaning |
|---|---|
| `400` | **Good.** The message arrived. The shop refused it, because it was not from Revolut |
| `301`, `302`, `307`, `308` | The address redirects. Put the final address in `APP_URL` |
| `401`, `403` | A password, firewall or bot filter blocks the request. Allow `/payment/revolut/webhook` and [Revolut's IP addresses](#webhook-ip-addresses) |
| `404`, `419` | The package is not installed on this server, or an old route cache is in use |
| `503` | The shop is in maintenance mode. Run `php artisan up` |
| `000` | The shop did not answer at all |

Do not test this address in a browser. It accepts only messages, so a browser shows an error (`404` or `405`) even when everything is right.

### Step 2: Fill in the settings

Add this block to `.env`. Keep the method switched off for now.

```dotenv
# Revolut Pay
REVOLUT_ENABLED=false
REVOLUT_SANDBOX=true
REVOLUT_SECRET_KEY=your-secret-key
REVOLUT_PUBLIC_KEY=your-public-key
REVOLUT_WEBHOOK_SECRET=

# Optional. Remove the # only if you need to change one.
# REVOLUT_WEBHOOK_URL=
# REVOLUT_API_VERSION=2026-10-06
# REVOLUT_TIMEOUT=10
```

| Name | Default | Meaning |
|---|---|---|
| `REVOLUT_ENABLED` | `false` | Shows Revolut Pay at checkout. It stays hidden until the two keys and the webhook secret are set |
| `REVOLUT_SANDBOX` | `true` | `true` uses the sandbox with pretend money. `false` uses real money. With `true`, the shop hides Revolut Pay if `APP_ENV` is `production` |
| `REVOLUT_SECRET_KEY` | empty | Secret key (API key) |
| `REVOLUT_PUBLIC_KEY` | empty | Public key (SDK key) |
| `REVOLUT_WEBHOOK_SECRET` | empty | Webhook secret. You get it in step 3 |
| `REVOLUT_WEBHOOK_URL` | made from `APP_URL` | Full webhook address. Set it only if Revolut must use another address |
| `REVOLUT_API_VERSION` | `2026-10-06` | Version of the Revolut Merchant API. Do not change it without a developer |
| `REVOLUT_TIMEOUT` | `10` | How many seconds the shop waits for an answer from Revolut |

Then load the settings. **Do this after every change in `.env`**, or the shop may keep using the old values:

```bash
php artisan config:clear
```

On a server that uses the config cache, also run `php artisan config:cache`. If you do not know, ask your developer. In this guide, "load the settings" always means this.

> **Never run `php artisan route:cache`** in a shop with translated addresses such as `/en/...`. It can make those pages return "not found". If it was run, `php artisan route:clear` repairs it.

### Step 3: Register the webhook

```bash
php artisan revolut:webhook
```

The command asks Revolut to send a webhook when an order is paid. Then it prints the line for your `.env`:

```text
Webhook registered for https://shop.example.com/payment/revolut/webhook
Add this line to your .env file:
REVOLUT_WEBHOOK_SECRET=wsk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

1. Replace the whole `REVOLUT_WEBHOOK_SECRET=` line in `.env` with the printed one. The command never changes `.env` itself.
2. Load the settings.

You can run the command again at any time. If the address is already registered, it creates no second webhook and prints the same secret again. This is how you recover a lost secret.

### Step 4: Check the scheduler

If a webhook cannot be delivered, Revolut tries only 3 more times, 10 minutes apart. The shop therefore also asks Revolut about open payments itself, every 15 minutes. This needs one cron line on the server. On your own computer you can skip this step.

```cron
* * * * * cd /path/to/shop && php artisan schedule:run >> /dev/null 2>&1
```

1. Check that the task is planned:

   ```bash
   php artisan schedule:list | grep revolut
   ```

   ```text
     */15 *   * * *  php artisan revolut:reconcile ........ Next Due: 7 minutes from now
   ```

2. That line proves only that the task is planned. **Prove that cron really runs:** in the cron line, replace `/dev/null` with a file, for example `/path/to/shop/storage/logs/cron-check.log`. Edit it with `crontab -e` or in your hosting panel. Wait 2 minutes, then run:

   ```bash
   tail -n 5 storage/logs/cron-check.log
   ```

   **It worked if** the file exists and has text in it, for example `No scheduled commands are ready to run.` or a list of tasks. If there is no file, cron does not run. Ask your hosting company.

3. Put `/dev/null` back and delete `storage/logs/cron-check.log`.

### Step 5: Switch it on

1. Set `REVOLUT_ENABLED=true` in `.env` and load the settings.
2. Check that the two keys and the webhook secret are loaded:

   ```bash
   php artisan tinker --execute 'var_dump(Core45\Revolut\RevolutServiceProvider::isConfigured());'
   ```

   ```text
   bool(true)
   ```

   `bool(false)` means that at least one of the three is empty.

**It worked if** Revolut Pay is in the list of payment methods at checkout.

### Optional: Shorten the time to pay

By default a customer has **30 minutes** to finish a payment, but a Coreshop shop holds the stock for only **15 minutes**. A slow customer can therefore pay after the stock was given back. If everything the order needs is still available, the shop confirms the order as usual. If not, the shop holds the whole order until you decide about it, see **Late payment** in [Exceptions](#exceptions-and-what-to-do). If you sell goods with little stock, set 15 minutes here too:

1. Copy the config file into the shop:

   ```bash
   php artisan vendor:publish --tag=revolut-config
   ```

2. In `config/revolut.php`, change `'pending_expiry' => 'PT30M'` to `'pending_expiry' => 'PT15M'`.
3. Load the settings.

This makes late payments less likely, but not impossible: the 15 minutes start when the customer clicks the button. If your shop holds stock for another time, use that time. The other settings in this file are described in [docs/DEVELOPERS.md](docs/DEVELOPERS.md#all-settings).

## Test in the sandbox

Do the tests in **[docs/SANDBOX.md](docs/SANDBOX.md)** before you take real money. They cover a good payment, declined cards, cancelled payments, missed webhooks and refunds. One good payment is not enough.

> **Real cards do not work in the sandbox, and test cards work only there.** Never leave a shop that is open to customers in sandbox mode: anyone could get goods with a public test card.

## Go live

Before you start:

- [ ] Revolut has approved the **Merchant** account.
- [ ] The [sandbox tests](docs/SANDBOX.md#part-c-run-the-tests) have passed.
- [ ] The privacy policy names Revolut. See [Customer data](#customer-data-sent-to-revolut).

**Is this a new shop that you tested in the sandbox before opening it?** Do [Part D of the sandbox guide](docs/SANDBOX.md#part-d-finish) first. Production keys cannot refund or check sandbox payments. After the change, do not switch this shop back to the sandbox. While it uses the sandbox, it does not check open payments of real customers and cannot refund them.

### Prepare the live shop

Customers do not see Revolut Pay during these steps.

1. [Back up the database and install the package](#install). Check that checkout still works as before.
2. [Check the shop duties](#install-step-4-check-the-shop-duties) on the live shop.
3. [Check the shop address](#step-1-check-the-shop-address). The answer must be `400`.
4. Create the [production keys](#production-keys) and put them in `.env`. Leave the webhook secret empty: the sandbox secret does not work in production.

   ```dotenv
   REVOLUT_ENABLED=false
   REVOLUT_SANDBOX=false
   REVOLUT_SECRET_KEY=your-production-secret-key
   REVOLUT_PUBLIC_KEY=your-production-public-key
   REVOLUT_WEBHOOK_SECRET=
   ```

5. Load the settings, then [register the production webhook](#step-3-register-the-webhook) and copy its secret into `.env`.
6. [Check the scheduler](#step-4-check-the-scheduler), and prove that cron runs.

### Switch on and test with real money

> From step 1 on, **all customers can see and use Revolut Pay**. Choose a quiet hour, and do all steps in one go.

1. [Switch it on](#step-5-switch-it-on).
2. Place one small order and choose Revolut Pay. **Wait until just after a quarter hour**, for example 12:01, 12:16 or 12:31.
3. Pay with your own card or Revolut account. **Close the browser tab as soon as you confirm the payment**, before the shop appears again.
4. Open the order in the admin panel. **Within a minute it must be Paid.**

   This proves that the webhook works. The page after the payment and the check every 15 minutes can also mark an order as paid. That is why you close the tab, and why you start just after a quarter hour. If the shop appeared before you closed the tab, repeat the test.

   If the order stays unpaid, go to [Confirmation of payments](#confirmation-of-payments).
5. Check that the payment is in the [Merchant dashboard](https://business.revolut.com/merchant) with the same amount.
6. [Refund](#refund-a-payment) the payment in full. Wait until the refund is finished.
7. [Change the status](#change-the-order-status) of the test order to **Refunded**.
8. In the first week, [look for problems](#find-problems) every day.

**If something goes wrong,** set `REVOLUT_ENABLED=false` and load the settings. New customers no longer see the method. Payments that are already made are still recorded.

## Daily use

The names of buttons and fields below are the English ones. Your admin panel may show them in another language.

### What the customer sees

1. The customer chooses Revolut Pay and places the order.
2. The payment page of your shop opens, in the language of the order.
3. The customer clicks the button and pays at Revolut.
4. The customer returns to the order confirmation page.

| Situation | What the customer sees |
|---|---|
| Revolut has not confirmed the payment yet | "We are confirming your payment. Please do not pay again. This may take a few minutes." and a **Check again** link. There is no pay button |
| The payment failed, expired or was declined | "The payment was not completed. You can try again." and the button |
| The customer cancelled | "You cancelled the payment. You can try again." and the button |
| The order is already paid | The order confirmation page |
| The shop has a payment that it could not accept, or staff set a paid order back to unpaid | "We already have a payment for this order. Please contact us." There is no pay button. See [Exceptions](#exceptions-and-what-to-do) |
| The order was cancelled or refunded | The shop's normal page for a failed payment. The order can no longer be paid |

**A customer closed the page without paying?** They can open the page again from their browser history, or you send them the payment link. Each order has its own link, and the order number alone does not open the page. Print the link in the shop folder:

```bash
php artisan tinker --execute 'echo Core45\Revolut\Support\PaymentPageLink::to("revolut.pay", App\Models\Order::where("uuid", "ORDER-UUID")->firstOrFail());'
```

The UUID is the order number, for example `261222-A1B-C2D`. You find it in the order list and on the order page. Copy the whole link, with everything after the `?`. The link belongs to the customer of this order: it also leads to the order page, so send it to nobody else. It works while the order is unpaid and not cancelled. If the order is old, check the stock first.

### Where you see a paid order

Open **Orders** in the admin panel. The **Paid** column shows a green tick. The **Payment status** filter shows only paid or only unpaid orders.

Open an order with **View**, then the **Payment** tab:

| Field | Content |
|---|---|
| **Gateway Name** | `revolut` |
| **Gateway Order ID** | The Revolut order ID. Use it to find the payment at Revolut |
| **Additional Data** | Payment attempts and the confirmed payment, but no refunds. See [Data stored on the order](docs/DEVELOPERS.md#data-stored-on-the-order) |

### Refund a payment

Before you start:

- You need permission to edit orders.
- **Reload the order page before every refund.**
- The amount is entered in the **smallest currency unit**. `1000` means 10,00.
- **Partial refunds work only for payments in the shop's main currency.** A payment in another currency can only be refunded in full.
- **A refund does not change the order status.** You change it by hand afterwards.

#### Full refund

1. Open the order and click **Refund payment**.
2. Leave the amount as it is. The order total is already filled in. For an order in another currency, this number is in the shop's main currency. Leave it too: the customer gets back everything they paid.
3. Confirm.
4. [Read the message](#read-the-message).

#### Partial refund

1. Open the order and click **Refund payment**.
2. Enter the amount to give back. For 5,00 enter `500`.
3. Confirm.
4. [Read the message](#read-the-message).

To return everything that is left after a partial refund, leave the filled-in total as it is. The shop refunds only what remains.

> **Every partial refund sends more money.** Before a second one, reload the page and look at the payment in the [Merchant dashboard](https://business.revolut.com/merchant). Check that the first refund is there and that you really want another one. Do this also if your browser showed no message after the first one.

#### Read the message

| Message | Meaning |
|---|---|
| **Refund submitted to the payment gateway.** | Revolut accepted the request. The money may still be on its way |
| **The payment gateway rejected the refund.** | Do not trust this line alone. **Read the second line.** It says what happened |

Find the second line here. The messages call the Merchant dashboard "the Revolut panel".

| The second line says | What to do |
|---|---|
| **Another refund for this order is running now** | Wait a minute, reload the page and try again |
| **This order has no Revolut Pay payment that can be refunded with the current Revolut keys** | See [Refund button](#refund-button) |
| **The amount must be higher than zero** | Enter a higher number |
| **Only a full refund is possible** | The customer paid in another currency. Enter the number from the message |
| **Only ... of this payment can still be refunded** | Enter the number from the message, or a lower one |
| **The whole payment is already refunded, or the refund is on its way** | Nothing. There is no money left to refund |
| **Revolut could not be asked about this payment** | Nothing was sent. Try again later |
| **The result of an earlier refund ... is still unknown, and Revolut could not be asked about it right now** | Nothing was sent. Wait a few minutes and try again. Do not make the refund in the Merchant dashboard. The message also says: "If this message is still here tomorrow, contact the person who runs the shop's server." That person repairs the [refund lookup](#refund-button) |
| **Revolut declined the refund**, or **did not accept the refund** | The customer did not get the money. See **Refund failed** in [Exceptions](#exceptions-and-what-to-do) |
| **The result of the refund ... is unknown** | The money may already be on its way. [Follow these steps](#if-the-result-of-a-refund-is-unknown) |
| **Reload the page first**, or **it is too late to repeat it safely**, or **The shop could not find out what happened** | An earlier refund is still unknown. [Follow these steps](#if-the-result-of-a-refund-is-unknown) |
| **The earlier refund ... has reached Revolut, so do not repeat it** | The earlier refund worked. You are finished. If you want to refund the same amount once more, wait until the time in the message. A different amount works at once |

#### If the result of a refund is unknown

This happens when the connection to Revolut breaks during a refund. The shop remembers that refund, and makes no other refund of this payment until the result is known.

**Do not make the refund in the Merchant dashboard, unless the shop tells you to.** The customer could get the money twice.

1. Reload the order page.
2. **Is the Refund payment button gone?** Revolut has the refund. You are finished.
3. Click **Refund payment** and enter the number from the message. For a full refund, this number is the order total. It can differ from the amount in the message. Do this within 24 hours. The shop first asks Revolut about the earlier refund, so the money is not sent twice.
4. Read the new message.

**More than 24 hours have passed?** The shop no longer repeats the refund, but it asks Revolut about it every 15 minutes. Wait until the time in the message. That is 4 days (96 hours) after the refund. The message names the time zone, for example `UTC`. Then click **Refund payment** again and read the message:

| Result after 4 days | What to do |
|---|---|
| **Refund submitted to the payment gateway.** | You are finished. The customer gets the money once |
| **The earlier refund ... has reached Revolut, so do not repeat it** | You are finished. The earlier refund worked |
| **The shop could not find out what happened** | Open the payment in the [Merchant dashboard](https://business.revolut.com/merchant). Was the money returned? If not, make the refund there. Make every later refund of this payment there too |

#### Check that the refund is finished

Revolut can need up to 2 days to finish a refund. Open the payment in the [Merchant dashboard](https://business.revolut.com/merchant) and look at the refund there.

A refund can also fail later. The shop checks this every 15 minutes and writes it to the [log](#find-problems).

#### Change the order status

> **Set the order to Refunded only after a full refund is finished.** This status takes away the customer's access to digital products and takes back loyalty points. If you set it early and the refund fails, the customer has neither the money nor the product.

1. Open the order with **Edit**. If the page was already open, reload it first.
2. In **Order History**, click **Update Status**.
3. Choose **Refunded** and decide whether to notify the customer.

After a partial refund, keep the current status. Changing the status never sends money. Only the **Refund payment** button does.

> **Do not change Additional Data by hand.** In some shops it is an editable field on the Edit page, but the shop needs its content for refunds.

### Exceptions and what to do

Your Merchant dashboard is at <https://business.revolut.com/merchant>. The log is explained in [Find problems](#find-problems).

| Situation | How you notice | What to check | What to do |
|---|---|---|---|
| **Refund still processing** | The refund is not finished in the Merchant dashboard | How long ago it was sent | Wait up to 2 days. Do not refund again. Do not set the order to Refunded yet |
| **Refund failed** | The rejection message, or log: `refund failed, the customer did not get the money` | The reason. `insufficient_funds` means that your Revolut Business account has too little money | Fix the cause, for example add money. Then refund again |
| **Refund result unknown** | The message says so. After 4 days also the log: `the result of a refund is still unknown` | How the log entry ends | `check it in the Revolut panel` (written once), or no log entry yet: follow [these steps](#if-the-result-of-a-refund-is-unknown). `repair the lookup, do not refund by hand` (at most once a day while the lookup fails): first repair the [refund lookup](#refund-button). After the repair, the other entry can still follow |
| **Refund made in the Revolut dashboard** | You made it there | The refunded amount at Revolut | The shop counts it before the next refund, but does not show it on the order. Write a comment in **Order History**. Change the status by hand |
| **Second payment** for a paid order | Log: `second payment for an already paid order, refund it` | Both payments in the Merchant dashboard | Refund the second payment **in the Revolut dashboard**. The shop button refunds only the first one |
| **Order marked paid in another way**, and then a Revolut payment arrives. For example: someone used the **Paid** switch, or the customer also paid with another method | Log: `payment completed for an order that was marked paid in another way` | Is it the same money? Look for a second payment in the Merchant dashboard, at the other payment provider and in your bank account | Paid twice: refund the Revolut payment **in the Revolut dashboard**. Paid once: do not refund |
| **Payment method changed** on an unpaid order after the customer opened Revolut | The order is paid. **Gateway Name** is `revolut`, but the payment method is another one | The payment in the Merchant dashboard | Handle the order as paid. To refund, use the Revolut dashboard: the shop button follows the payment method of the order |
| **Order changed during the payment** | Log: `the order changed while its payment was being recorded, compare the amounts`. The order is paid | `order_amount` and `paid_amount` in the log entry | Refund the difference, or ask the customer for the rest |
| **Late payment**: paid after the order was cancelled or refunded, or after its stock was given back and the order can no longer be confirmed | Log: `late payment held for review, accept or refund the order`. The order is paid and its status is **Needs review**. No stock was taken | Is the product still in stock? Did you already tell the customer that the order was cancelled? | Open the order in the admin panel. Accept it, so that its stock is taken and it can be shipped, or refuse it and refund it in full |
| **Payment for a deleted order** | Log: `payment completed for a deleted order` | The order. The order list has a filter for deleted records | Restore the order. The next check, within 15 minutes, records the payment. `php artisan revolut:reconcile ORDER-UUID` does it at once, and is needed if the payment was started more than 14 days ago. Or leave the order deleted and refund in the Revolut dashboard |
| **Payment does not match the order** | Log: `completed payment does not match the order, not marked paid`. The order stays unpaid | The amounts and `failed_check` in the log entry. Was the order changed after the customer started to pay? | Do not mark the order as paid. Refund in the Revolut dashboard and ask the customer to order again |
| **Payment attempt is missing on the order** | Log: `payment completed for an attempt that is no longer recorded` | The payment in the Merchant dashboard | Refund in the Revolut dashboard, or ask your developer to repair the order |
| **Paid order set back to unpaid by hand** | The customer sees "We already have a payment for this order" | `revolut_payment` in **Additional Data** | Set the order back to paid. To return the money, refund it after that |

### Find problems

The shop writes problems to its log. It does not send an email about them. This command shows the latest ones:

```bash
grep -hE "\.(CRITICAL|ERROR|WARNING): .*Revolut" storage/logs/laravel*.log | tail -n 20
```

| Level | Meaning |
|---|---|
| `CRITICAL` | Concerns money and needs a person. See [Exceptions](#exceptions-and-what-to-do) |
| `ERROR` | Often a short connection problem that the next check repairs. Lines about a refund or a late payment always need a person |
| `WARNING` | `signature verification failed` once is harmless: your own test in [Configure, step 1](#step-1-check-the-shop-address) causes it. If it appears after real payments, the [webhook secret is wrong](#confirmation-of-payments). It is written at most once a minute. `no matching order` is harmless after a refund that you made in the Revolut dashboard. `belongs to another environment` means that a sandbox payment reached a shop with production keys, or the other way round. It also appears for sandbox payments when `APP_ENV` is `production` |

**No output does not prove that all is well.** The shop may write its log somewhere else, or leave out warnings. To find out, do the test in [Configure, step 1](#step-1-check-the-shop-address) once more, wait a minute and run the command again. If there is no new line with `signature verification failed`, ask your developer where the log is.

Ask your developer to send critical log entries to your email or chat.

## Troubleshooting

Start with [Find problems](#find-problems). The log often names the cause.

### Checkout and payment page

| Symptom | Likely cause | Fix |
|---|---|---|
| **Revolut Pay is missing at checkout** | One of the two keys or the webhook secret is empty | Run the check in [Configure, step 5](#step-5-switch-it-on). It must print `bool(true)` |
| | `REVOLUT_ENABLED` is `false`, or old settings are cached | Set it to `true` and load the settings |
| | The shop's `config/payment-methods.php` switches method 14 off | Remove the `active` and `show_on_frontend` lines of method 14 there |
| | `REVOLUT_SANDBOX` is `true` and `APP_ENV` is `production`. The shop hides the method then. `php artisan revolut:reconcile` prints `sandbox mode is on in a production app`, and the log has the same warning at most once a day | On a live shop, use the [production keys](#production-keys) and `REVOLUT_SANDBOX=false`. On a test shop, set `APP_ENV=staging`. Then load the settings |
| | The order currency is not supported | See the [currency list](#what-you-get) |
| **No button, and the text "Revolut Pay is not available right now"** | An ad blocker or privacy extension blocks the Revolut script | Try a private window without extensions |
| | The public key is wrong or from the other environment | Copy it again. Both keys must come from the same environment |
| | The shop sends a Content Security Policy that blocks Revolut | Open the browser console (F12). It names each blocked address. See [shop duties](#install-step-4-check-the-shop-duties), number 6 |
| **No button and no text about it** | The shop layout does not print page scripts | See [shop duties](#install-step-4-check-the-shop-duties), number 1 |
| **A click on the button shows "Revolut Pay is not available right now"** | Wrong environment: the secret key does not match `REVOLUT_SANDBOX`. The log shows status 401 | Use both sandbox keys with `true`, or both production keys with `false`. Then load the settings |
| | The key lacks a permission. The log shows status 403 | Create a key with the [right permissions](#production-keys) |
| | The shop cannot reach Revolut. The log shows a connection error | Ask your hosting company to allow outgoing `https` to `merchant.revolut.com` (sandbox: `sandbox-merchant.revolut.com`) |
| | More than 20 clicks in one minute | Wait a minute |
| **The Revolut window says "Missing persistent Revolut Pay token"** | Revolut's own sign-in data is missing in the browser. We saw it in the sandbox, in the first payment after a card was saved | Close the window and click the button again |
| **"This page has expired"** | The page was open too long | Reload it |
| **"This order can no longer be paid here"** | The order was cancelled or refunded, or Revolut Pay was switched off | Open the order in the admin panel |
| **"We already have a payment for this order"** | The payment does not match the order, or staff set the order back to unpaid | See the last rows of [Exceptions](#exceptions-and-what-to-do) |

### Confirmation of payments

**Paid at Revolut, but unpaid in the shop.** A customer says they have paid, but the order is unpaid. Do this:

1. Open the [Merchant dashboard](https://business.revolut.com/merchant) and look for the payment, by time and amount. The **Gateway Order ID** in the **Payment** tab of the order helps.
2. **Is it missing, or not completed?** Then the order is not paid. Ask the customer to pay again with the [payment link](#what-the-customer-sees).
3. **Is it completed?** Ask Revolut again from the shop, with the order number:

   ```bash
   php artisan revolut:reconcile ORDER-UUID
   ```

4. Read the result:

   | Output | Meaning |
   |---|---|
   | `confirmed 1` | The order is now paid. The webhook was missed. Use the table below to find out why |
   | `paid too late, held for review` | The payment is recorded, but the order waits for your decision. See **Late payment** in [Exceptions](#exceptions-and-what-to-do) |
   | `needs a person, see the log` | The payment does not match the order, or the order was already paid. See [Exceptions](#exceptions-and-what-to-do) |
   | `payment check failed` | The shop could not ask Revolut. The reason is in the same line |
   | `Checked 0` | The shop found no open payment to ask about. The payment is already recorded, is closed, or was made with the keys of the other environment. Reload the order. If it is still unpaid and the dashboard shows a completed payment, send the order UUID and the Revolut order ID to your developer |

   A line about a refund is not about this payment.

> **Do not use the Paid switch on the Edit page instead.** It does not record the Revolut payment. The order then has no **Refund payment** button, the goods are not taken out of stock and the status does not change. The next check also reports the payment as a possible second one.

| Symptom | Likely cause | Fix |
|---|---|---|
| **The log shows `signature verification failed` after a payment**, or Revolut reports answer 400 | `REVOLUT_WEBHOOK_SECRET` does not belong to this webhook, for example after a change from sandbox to production | Run `php artisan revolut:webhook` again, replace the line in `.env`, then load the settings |
| | The server clock is wrong by more than 5 minutes | Run `date -u` and compare it with the real UTC time. Switch on time synchronisation |
| **Webhooks do not arrive** | The address redirects or is blocked | [Check the shop address](#step-1-check-the-shop-address) |
| **Missed payments are not found by themselves** | The scheduler does not run | [Check the scheduler](#step-4-check-the-scheduler) |

### Refund button

| Symptom | Likely cause | Fix |
|---|---|---|
| **The Refund payment button is missing** | The order is unpaid, already fully refunded, or was not paid with Revolut Pay | Check the **Payment** tab of the order |
| | It was paid in the sandbox and the shop now uses production, or the other way round | Refund it in the dashboard of the environment where it was paid |
| | The order was marked paid by hand | The shop knows no Revolut payment for it. Refund it in the Revolut dashboard |
| | You may not edit orders | Ask an administrator for the permission |
| | The shop does not include the refund action | See [shop duties](#install-step-4-check-the-shop-duties), number 2 |
| **The refund lookup keeps failing**: staff read for a day that Revolut could not be asked about an earlier refund | The secret key is wrong, or the shop cannot reach Revolut | Look in the [log](#find-problems) for `Revolut findOrders failed` or `Revolut getOrder failed`. Repair the key or the connection. Then try the refund again and read the new message. No such entry? Send the log to your developer |

### Commands that fail

| Symptom | Likely cause | Fix |
|---|---|---|
| **`revolut:reconcile` or the page of a paid order fails, and the error names the table `revolut_refunds`** | The table is missing | Run `php artisan migrate` |
| **`revolut:webhook` prints `Revolut cannot call ...`** | `APP_URL` is `http`, `localhost`, an IP address, a `.test` or `.local` name, or has an underscore | Set the public `https` address. For a shop on your computer, use a [tunnel](docs/SANDBOX.md#step-6-give-the-shop-a-public-address) |
| **`revolut:webhook` prints `Revolut secret key is not configured`** | The key is empty, or old settings are cached | Fill in `REVOLUT_SECRET_KEY` and load the settings |
| **`revolut:webhook` prints `Revolut listWebhooks failed: ...`** | The key is wrong or from the other environment, or the shop cannot reach Revolut | Read the text after the colon. Use the key that matches `REVOLUT_SANDBOX`, then load the settings |
| **`revolut:webhook` warns that more than one webhook is registered** | The same address was registered twice at Revolut | [Delete the extra one](docs/SANDBOX.md#delete-old-webhooks), then run the command again and replace the line in `.env` |
| **`revolut:webhook` warns that the webhook does not send `ORDER_COMPLETED`** | The address was registered at Revolut by hand, for other events | [Delete that webhook](docs/SANDBOX.md#delete-old-webhooks) and run the command again |
| **`revolut:webhook` fails and the log shows status 422** | The account may already have 10 webhooks, the maximum | List them with `php artisan revolut:webhook --list`, then [delete old ones](docs/SANDBOX.md#delete-old-webhooks) |
| **Composer cannot find the package** | One of the two repositories is missing | Repeat [Install, step 2](#install-step-2-install-the-package) |

## Reference

### Switch Revolut Pay off

Set `REVOLUT_ENABLED=false` and load the settings.

The method disappears from checkout and nobody can start a new payment. **Keep the two keys and the webhook secret in `.env`.** With them, the shop still records payments that customers have already started, follows open refunds and lets you make new refunds.

### Replace a key

If a secret key may have leaked, act at once:

1. Create a new key with the [same permissions](#production-keys).
2. Put it in `.env` and load the settings.
3. Run `php artisan revolut:webhook`. It proves that the new key works and prints the current webhook secret. If the secret differs from the one in `.env`, replace the line and load the settings again.
4. Remove the old key in the API Console.

### Customer data sent to Revolut

Name Revolut in your privacy policy as a recipient of this data. When the customer clicks the button, the shop sends:

| Data | When |
|---|---|
| Email address | Always |
| Order lines: product names, quantities and prices, delivery cost | Always |
| Order amount, currency and order UUID | Always |
| Delivery address: street, city, postcode, country | Only when goods are shipped and the address is complete |

The shop does not send the customer's name or phone number. The payment page also loads a script from Revolut, so the customer's browser connects to Revolut when the page opens. What the customer enters at Revolut goes to Revolut directly.

Revolut asks shops that sell physical goods to send delivery details. Its documentation says that leaving them out may trigger additional scrutiny.

### Commands

| Command | What it does |
|---|---|
| `php artisan revolut:webhook` | Registers the webhook and prints its secret. Safe to repeat |
| `php artisan revolut:webhook --list` | Lists the registered webhooks: ID, address and events. It shows no secrets |
| `php artisan revolut:reconcile` | Checks open payments that were started in the last 14 days, and refunds that are not finished. The scheduler runs it every 15 minutes |
| `php artisan revolut:reconcile --hours=24` | The same, but only for payments that were started in the last 24 hours. Unfinished refunds do not depend on it |
| `php artisan revolut:reconcile ORDER-UUID` | Checks one order, however old its payments are |

`revolut:reconcile` prints a line for each payment it confirms, and ends with a summary of the payments:

```text
Order ORDER-UUID confirmed (REVOLUT-ORDER-ID).
Checked 2, confirmed 1, failed 1.
```

- **Checked:** orders with an open payment, also orders that are already paid, deleted or moved to another payment method. `0` is normal when nobody is paying.
- **Confirmed:** payments that were now recorded. A late payment counts too; its line says `paid too late, held for review`.
- **Failed:** orders that could not be checked, or that need a person, for example because of a second payment or a payment for a deleted order. Look in the [log](#find-problems). The next run tries again.

If there was an unfinished refund, lines about refunds come before the summary of the payments:

```text
Order ORDER-UUID: refund of 100,00 PLN is completed.
Refunds checked 1, completed 1, failed 0.
Checked 0, confirmed 0, failed 0.
```

| The refund is | Meaning |
|---|---|
| `completed` | The money was returned |
| `processing` | Revolut is working on it. Wait up to 2 days |
| `failed` | The customer did not get the money. See [Exceptions](#exceptions-and-what-to-do) |
| `requested` | The result is still unknown. See [If the result of a refund is unknown](#if-the-result-of-a-refund-is-unknown) |

The command never charges a customer and never sends a refund.

### Webhook IP addresses

Allow these in your firewall if it filters visitors:

| Environment | Addresses |
|---|---|
| Production | `35.246.21.235`, `34.89.70.170` |
| Sandbox | `35.242.130.242`, `35.242.162.241` |

Checked on 2026-12-22. The [Merchant API documentation](https://developer.revolut.com/docs/api/merchant) has the current list. The shop always checks the signature, with or without a firewall rule.

### Update

1. [Back up the database](#install-step-1-back-up-the-database).
2. Run:

   ```bash
   composer update core45/coreshop-payments-core core45/coreshop-revolut
   php artisan migrate
   ```

3. Load the settings.

### Uninstall

If you only want to stop taking payments, [switch it off](#switch-revolut-pay-off) instead. After an uninstall, the refund button is gone for old Revolut Pay orders.

1. Set `REVOLUT_ENABLED=false`, load the settings and wait until no payment or refund is open.
2. [Delete the webhook](docs/SANDBOX.md#delete-old-webhooks) while you still have the key.
3. Remove the package:

   ```bash
   composer remove core45/coreshop-revolut
   composer config --unset repositories.coreshop-revolut
   ```

4. Delete the `REVOLUT_` lines from `.env`, and `config/revolut.php` if you copied it. Load the settings.
5. Remove the key in the API Console.

Keep `core45/coreshop-payments-core`: other payment methods need it. Old orders keep their data, and the table `revolut_refunds` stays in the database.

### Official Revolut pages

- [Merchant API](https://developer.revolut.com/docs/api/merchant)
- [Get started with a Merchant account](https://developer.revolut.com/docs/guides/merchant/get-started)
- [Create an API key](https://developer.revolut.com/docs/guides/api-console/create-key)
- [Go live](https://developer.revolut.com/docs/guides/merchant/test-and-go-live/go-live)
- [Test cards](https://developer.revolut.com/docs/guides/merchant/test-and-go-live/testing/test-cards)
- [Reasons for declined payments](https://developer.revolut.com/docs/guides/merchant/reference/error-codes/decline-reasons)

Problems with this package: [open an issue](https://github.com/core45/coreshop-revolut/issues). Never include keys, webhook secrets or customer data.

## License

BSD-2-Clause. See [LICENSE](LICENSE).
