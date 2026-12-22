# Revolut Pay for Coreshop

`core45/coreshop-revolut` adds **Revolut Pay** to a Coreshop shop, as payment method **ID 14**.

This guide starts from zero. You do not need a Revolut account to begin. You can build and test everything with pretend money first, and open the real account in the meantime.

**Which part do you need?**

| You are here | Go to |
|---|---|
| I have no Revolut account | [Register with Revolut](#register-with-revolut) |
| I want to test without real money | [Create a sandbox account](#create-a-sandbox-account) |
| I already have keys | [Quick start](#quick-start) |
| My tests passed and I want real payments | [Go live](#go-live) |
| I need to refund a customer | [Refund a payment](#refund-a-payment) |
| Something does not work | [Troubleshooting](#troubleshooting) |

## Contents

1. [What you get](#what-you-get)
2. [Quick start](#quick-start)
3. [Register with Revolut](#register-with-revolut)
4. [Create a sandbox account](#create-a-sandbox-account)
5. [Get the keys](#get-the-keys)
6. [Install](#install)
7. [Configure](#configure)
8. [Test a payment in the sandbox](#test-a-payment-in-the-sandbox)
9. [Go live](#go-live)
10. [Daily use](#daily-use)
11. [How it works](#how-it-works)
12. [Troubleshooting](#troubleshooting)
13. [Reference](#reference)

## What you get

The customer chooses Revolut Pay at checkout and lands on a payment page in your shop. The page shows the amount and one Revolut Pay button. The customer pays with a Revolut account, or with a card as a guest. The shop then asks Revolut whether the money arrived, and only then marks the order as paid.

<!-- SCREENSHOT: docs/images/payment-page.png -->

| Included | Not included |
|---|---|
| Payment by Revolut account or card, through Revolut Pay | Saved cards and subscriptions |
| Full and partial refunds from the admin panel | Reserving money now and taking it later (pre-authorisation) |
| Automatic check for missed payments every 15 minutes | Fast checkout (Revolut collecting the delivery address) |
| Texts in English and Polish | Payments at a till (POS) |

**Currencies:** PLN, EUR, USD, GBP, CHF, CZK, DKK, HUF, NOK, RON and SEK. Your Revolut account must accept the currency too. See [Revolut's currency page](https://help.revolut.com/en-PL/business/help/merchant-accounts/payments/in-which-currencies-can-i-accept-payments/).

**Requirements:**

- a Coreshop shop on PHP 8.4 or newer and Laravel 13;
- `core45/coreshop-payments-core` 1.2 or newer;
- a public `https` address, so that Revolut can reach the shop;
- someone who can run commands in the shop folder and edit its `.env` file.

This package works only inside a Coreshop shop. It is not a general Laravel package.

## Quick start

For readers who already have **sandbox** keys and a shop with a public `https` address. Everyone else: start at [Register with Revolut](#register-with-revolut).

Use a test copy of the shop, not the live one. In sandbox mode anyone can "pay" with a public test card.

1. Install the package. Run this in the shop folder:

   ```bash
   composer config repositories.coreshop-payments-core vcs https://github.com/core45/coreshop-payments-core
   composer config repositories.coreshop-revolut vcs https://github.com/core45/coreshop-revolut
   composer require core45/coreshop-payments-core:^1.2 core45/coreshop-revolut:^1.0
   php artisan migrate
   ```

2. Add this to `.env`, with your own two keys:

   ```dotenv
   REVOLUT_ENABLED=false
   REVOLUT_SANDBOX=true
   REVOLUT_SECRET_KEY=your-sandbox-secret-key
   REVOLUT_PUBLIC_KEY=your-sandbox-public-key
   REVOLUT_WEBHOOK_SECRET=
   ```

3. Check that `APP_URL` in `.env` is the public `https` address of this shop.
4. Load the new settings and register the webhook:

   ```bash
   php artisan config:clear
   php artisan revolut:webhook
   ```

5. The command prints a line that starts with `REVOLUT_WEBHOOK_SECRET=`. Copy it over the empty line in `.env`.
6. Switch the method on: set `REVOLUT_ENABLED=true`.
7. Run `php artisan config:clear` again.
8. Place an order, choose **Revolut Pay**, then **Checkout as a guest**. Pay with card `4929420573595709`, any three-digit CVV and any future date.

**It worked if** the shop shows its order confirmation page and the order is marked **Paid** in the admin panel. If not, go to [Troubleshooting](#troubleshooting).

## Register with Revolut

You need **two approvals** from Revolut, one after the other:

| | What it is | Where |
|---|---|---|
| 1 | **Revolut Business account**: the account of your company | <https://business.revolut.com/signup> |
| 2 | **Merchant account**: the permission to take payments from customers | <https://business.revolut.com/merchant> |

Revolut Pay needs the Merchant account. A Business account alone is not enough.

> **You do not have to wait.** Send the application, then build and test in the sandbox while Revolut reviews it.

### Step 1: Check that you can apply

- Freelancer accounts are not supported in Revolut Business.
- Revolut limits Merchant accounts by country and by industry. Read [who can apply for a Merchant account](https://help.revolut.com/business/help/merchant-accounts/setting-up-a-merchant-account/who-can-apply-for-a-merchant-account/) and the [list of prohibited and restricted industries](https://help.revolut.com/help/merchant-accounts/setting-up-a-merchant-account/prohibited-and-restricted-industries-business-models-for-a-merchant-account/business/). A restricted industry may need extra documents.
- Check the cost on [Revolut's price page](https://www.revolut.com/en-PL/business/accept-payments-pricing/). The link opens the page for Poland, so choose your own country there. This guide gives no fees, because they change.

### Step 2: Open the Business account

1. Open <https://business.revolut.com/signup>.
2. Follow the form. Revolut asks about the company and the people behind it. Its page on [onboarding information](https://help.revolut.com/en-US/business/help/setting-up-an-account/onboarding/additional-information-needed-for-onboarding/) shows what it may ask for. The list differs by country.
3. Wait until the account is fully verified.

**It worked if** you can log in at <https://business.revolut.com> and Revolut no longer asks you to finish verification.

### Step 3: Prepare your website

You give Revolut the address of your website when you apply. For an API integration like this one, expect Revolut to want a working site. Before you apply, check that it shows:

- products with descriptions and prices;
- the company name, address and contact details;
- the terms of sale, the returns policy and the privacy policy.

This list is our advice. It is not an official Revolut checklist.

### Step 4: Apply for the Merchant account

1. Log in and open <https://business.revolut.com/merchant>.
2. Enter your website, the payment volume you expect and your business category.
3. Submit. This starts Revolut's review of your business.
4. Wait for the answer. If Revolut refuses, it gives the reason. Fix it and apply again.

**It worked if** Revolut tells you by email that the application is approved. You can then create real keys.

## Create a sandbox account

The sandbox is a copy of Revolut for testing. Its money is not real. You need only an email address and a phone number, not an approved business.

1. Open the [API Console](https://developer.revolut.com/console) and create an account. Choose **Sandbox** when asked.
2. In the **Resources** widget, click **Revolut Business sandbox**.
3. Copy the email and password shown there. They are not the login of your real account.
4. Click **Open sandbox** and log in.
5. Copy the sandbox keys from the API Console.

The full guide is in **[docs/SANDBOX.md](docs/SANDBOX.md)**. It also explains how to give a shop on your own computer a public address, and describes 11 tests.

## Get the keys

The package needs three values. The sandbox and the real account each have their own set. **Never mix them.**

| Value | Where it comes from | Name in `.env` | May it be public? |
|---|---|---|---|
| **Secret key** (Revolut calls it the API key) | [API Console](https://developer.revolut.com/console) | `REVOLUT_SECRET_KEY` | **No.** It gives access to your payments |
| **Public key** (Revolut also calls it the SDK key) | [API Console](https://developer.revolut.com/console) | `REVOLUT_PUBLIC_KEY` | Yes. It is visible on the payment page |
| **Webhook secret**, starts with `wsk_` | Printed by `php artisan revolut:webhook` | `REVOLUT_WEBHOOK_SECRET` | **No.** It proves that a message is from Revolut |

A webhook is a message that Revolut sends to your shop when something happens, for example "this order is paid".

### Sandbox keys

1. Open the [API Console](https://developer.revolut.com/console).
2. Look at the account switcher in the top right corner. It must show the Sandbox account. A Sandbox banner is also visible.
3. Copy the API key. It was created for you together with the account. This is the secret key.
4. Copy the public key. Look for **Public key** or **SDK key** of the **Merchant** product.

<!-- VERIFY: exact API Console label and location of the Merchant public key -->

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
7. Decide about the two optional fields:
   - **Expiry date:** from that day the shop cannot use the key. Leave it empty, or put a reminder in your calendar to replace the key earlier.
   - **IP allowlist:** if you use it, enter the outgoing IP address of your shop's server.
8. Click **Create API key**. Revolut may ask you to confirm that it is you.
9. **Copy the key now. It is shown only once.** If you lose it, create a new one.
10. Copy the **Public key** (SDK key) of the Merchant product. It is created for you.

> **Do not add a signing key.** If you select permissions of other products, the console may require one. Revolut then expects every request to be signed, and this package does not sign requests. Merchant permissions alone do not need a signing key.

Keep secret keys in `.env` only. Never put them in an email, a chat, a screenshot or git.

## Install

Run all commands in the shop folder, where `composer.json` is.

### Install, step 1: Tell Composer where the packages are

```bash
composer config repositories.coreshop-payments-core vcs https://github.com/core45/coreshop-payments-core
composer config repositories.coreshop-revolut vcs https://github.com/core45/coreshop-revolut
```

These commands print nothing when they succeed. Both packages must be listed: Composer ignores repositories that are named inside another package. If `composer.json` already lists `coreshop-payments-core`, skip the first line.

### Install, step 2: Install the package and update the database

```bash
composer require core45/coreshop-payments-core:^1.2 core45/coreshop-revolut:^1.0
```

The output contains a line like this:

```text
  - Installing core45/coreshop-revolut (v1.0.0): Extracting archive
```

Make a backup of the database. Then create the package's table:

```bash
php artisan migrate
```

This only adds what is missing. On a live server Laravel asks you to confirm.

### Install, step 3: Check that ID 14 belongs to Revolut Pay

```bash
grep -n "= 14;" vendor/core45/coreshop-payments-core/src/Enums/PaymentMethodId.php
```

```text
38:    case Revolut = 14;
```

The line number may differ. If nothing is printed, `coreshop-payments-core` is older than 1.2. Repeat step 2.

Also open `config/payment-methods.php` in the shop. If it already uses number 14 for another method, stop and ask your developer. The number is stored in orders and must not change.

### Install, step 4: Check the routes

```bash
php artisan route:list --path=payment/revolut
```

You should see five routes:

```text
  GET|HEAD   payment/revolut/failure revolut.return.failure › Core45\Revolut\...
  GET|HEAD   payment/revolut/pay/{order} revolut.pay › Core45\Revolut\...
  POST       payment/revolut/pay/{order}/attempt revolut.attempt › Core45\Revolut\...
  GET|HEAD   payment/revolut/success revolut.return.success › Core45\Revolut\...
  POST       payment/revolut/webhook revolut.webhook › Core45\Revolut\...

                                                      Showing [5] routes
```

### Install, step 5: Do the shop duties

The shop itself must provide these things. The person who built your shop may have done them already. Every shop needs items 1 to 4. Items 5 and 6 apply only to some shops.

1. **Refund button.** The order pages must include the shared refund action. Check:

   ```bash
   grep -rn "RefundOrderAction::make" app/Filament/Resources/Orders/Pages
   ```

   You should see `EditOrder.php` and `ViewOrder.php`. If nothing is printed, add the action to `getHeaderActions()` in both files:

   ```php
   use Core45\Payments\Filament\Actions\RefundOrderAction;

   protected function getHeaderActions(): array
   {
       return [
           RefundOrderAction::make(),
           // the actions that are already there
       ];
   }
   ```

2. **Search engines.** Payment pages must stay out of search results. Check on the live shop:

   ```bash
   curl -s https://shop.example.com/robots.txt | grep "/payment/"
   ```

   You should see `Disallow: /payment/`. A line with a language in front, such as `/en/payment/`, does not cover these pages. If the line is missing, add it to `public/robots.txt`. In a shop that builds the file in code, add `'/payment/'` to the list in `app/Services/RobotsTxtService.php`. Such a shop may show the old version for up to an hour.
3. **Page scripts.** The shop layout must print the scripts that a page adds, or the button never appears. Check:

   ```bash
   grep -n "@stack('scripts')" resources/views/layouts/front.blade.php
   ```

   One line should be printed.
4. **Scheduler.** The server must run the Laravel scheduler every minute. See [Configure, step 7](#step-7-check-the-scheduler).
5. **Back button cache.** Some shops have a middleware that lets the browser keep a copy of each page. The payment page must not be kept. Check:

   ```bash
   grep -n "routeIs(" app/Http/Middleware/AllowBackForwardCache.php
   ```

   "No such file" means that your shop does not need this item. Otherwise the printed line must contain `'revolut.pay'`. If it does not, or if nothing is printed, ask your developer to exclude this page in `shouldRewriteHeaders()`:

   ```php
   if ($request->routeIs('revolut.pay')) {
       return false;
   }
   ```

6. **Content Security Policy.** This is a header that lists the addresses a page may load. Check the live shop:

   ```bash
   curl -sI https://shop.example.com | grep -i "content-security-policy"
   ```

   If nothing is printed, you are done. If a line is printed, the payment page needs at least:

   - scripts from `https://merchant.revolut.com` (sandbox: `https://sandbox-merchant.revolut.com`);
   - the script that is written into the payment page itself (an inline script).

   We found no official list of the other addresses that the Revolut window uses. Ask your developer to switch the policy to report-only on the test shop, make a sandbox payment and allow the reported Revolut addresses.

### Install, step 6: Copy the config file (optional)

Do this only if you want to change a setting that has no `.env` name.

```bash
php artisan vendor:publish --tag=revolut-config
```

This creates `config/revolut.php`.

## Configure

Replace `https://shop.example.com` with your own address everywhere.

### Step 1: Check the shop address

`APP_URL` in `.env` must be the final `https` address of the shop, exactly as customers see it. If your shop opens at `https://www.example.com`, then `https://example.com` is wrong. Revolut sends its messages to an address made from `APP_URL`. A redirect on the way can lose them.

```bash
curl -sI https://shop.example.com/payment/revolut/webhook | head -n 1
```

| First line of the answer | Meaning |
|---|---|
| Contains `404` or `405` | Good. There is no redirect. This address does not answer ordinary visits |
| Contains `301`, `302`, `307` or `308` | Wrong. The address redirects. Put the final address in `APP_URL` |
| No answer | The shop is not reachable from here |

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
| `REVOLUT_ENABLED` | `false` | Shows Revolut Pay at checkout. It stays hidden until all three keys are set |
| `REVOLUT_SANDBOX` | `true` | `true` uses the sandbox with pretend money. `false` uses real money |
| `REVOLUT_SECRET_KEY` | empty | Secret key (API key) |
| `REVOLUT_PUBLIC_KEY` | empty | Public key (SDK key) |
| `REVOLUT_WEBHOOK_SECRET` | empty | Webhook secret. You get it in step 4 |
| `REVOLUT_WEBHOOK_URL` | made from `APP_URL` | Full webhook address. Set it only if Revolut must use another address |
| `REVOLUT_API_VERSION` | `2026-10-06` | Version of the Revolut Merchant API. Do not change it without a developer |
| `REVOLUT_TIMEOUT` | `10` | How many seconds the shop waits for an answer from Revolut |

In `config/revolut.php` the same settings are called `active` and `show_on_frontend` (both from `REVOLUT_ENABLED`), `sandbox`, `secret_key`, `public_key`, `webhook_secret`, `webhook_url`, `api_version` and `timeout`. Change them in `.env`, not in that file.

### Step 3: Load the settings

```bash
php artisan config:clear
```

```text
   INFO  Configuration cache cleared successfully.
```

Do this after **every** change in `.env`. Otherwise the shop may keep using the old values.

### Step 4: Register the webhook

```bash
php artisan revolut:webhook
```

The command asks Revolut to send a message to `https://shop.example.com/payment/revolut/webhook` when an order is paid. Then it prints the line for your `.env`:

```text
Webhook registered for https://shop.example.com/payment/revolut/webhook
Add this line to your .env file:
REVOLUT_WEBHOOK_SECRET=wsk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

Copy the whole last line over the empty one in `.env`. The command never changes `.env` itself.

You can run it again at any time. If the address is already registered, it says `A webhook is already registered for ...`, creates no second one and prints the same secret again. This is how you recover a lost secret.

The command refuses an address that Revolut cannot use: one without `https`, `localhost`, an IP address, a name that ends in `.test` or `.local`, or a name with an underscore. In that case correct `APP_URL` or set `REVOLUT_WEBHOOK_URL`.

### Step 5: Switch it on

1. Set `REVOLUT_ENABLED=true` in `.env`.
2. Load the settings. On your own computer:

   ```bash
   php artisan config:clear
   ```

   On a server that uses the config cache:

   ```bash
   php artisan config:clear
   php artisan config:cache
   ```

   ```text
      INFO  Configuration cache cleared successfully.
      INFO  Configuration cached successfully.
   ```

3. Check that all three keys are loaded:

   ```bash
   php artisan tinker --execute 'var_dump(Core45\Revolut\RevolutServiceProvider::isConfigured());'
   ```

   ```text
   bool(true)
   ```

   `bool(false)` means that at least one of the three keys is empty.

> **Do not run `php artisan route:cache`** in a shop with translated addresses such as `/en/...`. It can make those pages return "not found". If it was run, `php artisan route:clear` repairs it.

**It worked if** Revolut Pay is in the list of payment methods at checkout.

### Step 6: Check that Revolut can reach the shop

This sends an empty test message without a valid signature:

```bash
curl -s -o /dev/null -w "%{http_code}\n" -X POST https://shop.example.com/payment/revolut/webhook
```

```text
400
```

**`400` is the right answer here.** It means that the message arrived and that the shop refused it, because it was not from Revolut.

| Answer | Meaning |
|---|---|
| `301`, `302`, `307`, `308` | The address redirects. See step 1 |
| `403` | A firewall or bot filter blocks the request |
| `404` | The package is not installed on this server, or an old route cache is in use |
| `000` | The shop did not answer at all |

Run the command from a computer outside the server's network. If your server has a firewall, also allow [Revolut's IP addresses](#webhook-ip-addresses).

### Step 7: Check the scheduler

If a message cannot be delivered, Revolut tries only 3 more times, 10 minutes apart. The shop therefore also asks Revolut about open payments itself, every 15 minutes. This needs one cron line on the server:

```cron
* * * * * cd /path/to/shop && php artisan schedule:run >> /dev/null 2>&1
```

Most shops already have it. `crontab -l` shows the lines of the current user. Then check that the task is planned:

```bash
php artisan schedule:list | grep revolut
```

```text
  */15 *   * * *  php artisan revolut:reconcile ........ Next Due: 7 minutes from now
```

The time at the end differs. The line appears once `REVOLUT_SECRET_KEY` is set, also while Revolut Pay is switched off.

### Settings without an `.env` name

To change these, first [copy the config file](#install-step-6-copy-the-config-file-optional), then edit `config/revolut.php`.

| Key | Default | Meaning |
|---|---|---|
| `supported_currencies` | the [11 currencies](#what-you-get) | Orders in other currencies cannot use Revolut Pay |
| `pending_expiry` | `PT30M` | An unfinished payment expires at Revolut after 30 minutes. The next click starts a new one. Allowed: `PT1M` (1 minute) to `PT720H` (30 days) |
| `reconcile_hours` | `336` | How far back the shop looks for missed payments: 14 days |
| `webhook_tolerance` | `300` | Largest accepted difference between the time of a message and the server clock, in seconds |
| `production_url`, `sandbox_url` | Revolut's addresses | Do not change |

Keep `pending_expiry` short. By default a Coreshop shop holds stock for an unpaid order for only 15 minutes.

## Test a payment in the sandbox

Check first that `REVOLUT_SANDBOX=true`.

> **Real cards do not work in the sandbox, and test cards work only there.** Never leave a public shop in sandbox mode: anyone could get goods with a test card.

1. Put a product in the cart and go to checkout.
2. Choose **Revolut Pay** and place the order. You see a payment page with the amount and the button.
3. Click the button. Revolut opens.
4. Choose **Checkout as a guest**.
5. Enter card `4929420573595709`, any three-digit CVV and any future date. Use an invented name.
6. Confirm the payment.

**It worked if** all three are true:

- the shop shows its order confirmation page;
- in the admin panel, the order has a green tick at **Paid**, and its status is **Processing** (goods to ship) or **Completed** (digital goods only);
- the payment is in the [sandbox Merchant dashboard](https://sandbox-business.revolut.com/merchant) with the same amount.

One good payment is not enough to go live. Do the other tests in **[docs/SANDBOX.md](docs/SANDBOX.md#part-c-run-the-tests)**: declined cards, cancelled payments, missed messages and refunds.

## Go live

Before you start:

- [ ] Revolut has approved the **Merchant** account.
- [ ] The sandbox tests have passed.
- [ ] The [shop duties](#install-step-5-do-the-shop-duties) are done on the live server.
- [ ] The privacy policy names Revolut. See [Customer data](#customer-data-sent-to-revolut).

If you used this same shop for sandbox tests, do [Part E of the sandbox guide](docs/SANDBOX.md#part-e-finish) first. Production keys cannot refund or check sandbox payments. After the change, do not switch this shop back to the sandbox: open payments of real customers could be missed.

Then, on the live server:

1. [Install the package](#install), including the database step, with `REVOLUT_ENABLED=false`. Check that checkout still works as before.
2. Create the [production keys](#production-keys).
3. Put them in `.env`, and leave the webhook secret empty. The sandbox secret does not work in production.

   ```dotenv
   REVOLUT_ENABLED=false
   REVOLUT_SANDBOX=false
   REVOLUT_SECRET_KEY=your-production-secret-key
   REVOLUT_PUBLIC_KEY=your-production-public-key
   REVOLUT_WEBHOOK_SECRET=
   ```

4. Run `php artisan config:clear`.
5. Run `php artisan revolut:webhook`. This registers the **production** webhook. Copy the printed line into `.env`.
6. Do the [reachability check](#step-6-check-that-revolut-can-reach-the-shop). It must print `400`.
7. Set `REVOLUT_ENABLED=true`, then run `php artisan config:clear` and `php artisan config:cache`.
8. Do the [scheduler check](#step-7-check-the-scheduler).
9. Make **one small real payment** with your own card or Revolut account. This is real money. Check the order in the admin panel and the payment in the [Merchant dashboard](https://business.revolut.com/merchant).
10. [Refund](#refund-a-payment) that payment in full. Wait until the refund is finished.
11. In the first week, look for problems every day. See [Find problems](#find-problems).

**If something goes wrong,** set `REVOLUT_ENABLED=false` and repeat the commands of step 7. New customers no longer see the method. Payments that are already made are still recorded.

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

**A customer closed the page without paying?** Send them this link. It works while the order is unpaid and not cancelled:

```text
https://shop.example.com/payment/revolut/pay/ORDER-UUID
```

The UUID is the long code of the order. You find it in the order list and on the order page. If the order is old, check the stock first.

### Where you see a paid order

Open **Orders** in the admin panel. The **Paid** column shows a green tick. The **Payment status** filter shows only paid or only unpaid orders.

Open an order with **View**, then the **Payment** tab:

| Field | Content |
|---|---|
| **Gateway Name** | `revolut` |
| **Gateway Order ID** | The Revolut order ID. Use it to find the payment at Revolut |
| **Additional Data** | Payment attempts and the confirmed payment. See [Data stored on the order](#data-stored-on-the-order) |

### Refund a payment

<!-- REFUNDS: update after the redesign -->

Before you start:

- You need permission to edit orders.
- The amount is entered in the **smallest currency unit**. `1000` means 10,00.
- **Partial refunds work only for orders in the shop's main currency.** An order in another currency can only be refunded in full.
- **A refund does not change the order status.** You change it by hand afterwards.

#### Full refund

1. Open the order and click **Refund payment**.
2. Leave the amount as it is. The order total is already filled in. For an order in another currency, this number is in the shop's main currency. Leave it too: the customer gets back everything they paid.
3. Confirm.

#### Partial refund

1. Open the order and click **Refund payment**.
2. Enter the amount to give back. For 5,00 enter `500`.
3. Confirm.

To return everything that is left, leave the filled-in total as it is. The shop refunds only what remains.

> **Before a second partial refund,** look at the payment in the [Merchant dashboard](https://business.revolut.com/merchant). Check that the first refund is there and that you really want another one.

#### Read the message

| Message | Meaning |
|---|---|
| **Refund submitted to the payment gateway.** | Revolut accepted the request. The money may still be on its way |
| **The payment gateway rejected the refund.** | Read the **second line**. It gives the reason. If the result is **unknown**, the money may already be on its way. See [Exceptions](#exceptions-and-what-to-do) |

#### Check that the refund is finished

Revolut can need up to 2 days to finish a refund. Open the payment in the [Merchant dashboard](https://business.revolut.com/merchant) and look at the refund there.

#### Change the order status

> **Set the order to Refunded only after a full refund is finished.** This status takes away the customer's access to digital products and takes back loyalty points. If you set it early and the refund fails, the customer has neither the money nor the product.

1. Open the order with **Edit**. If the page was already open, reload it first.
2. In **Order History**, click **Update Status**.
3. Choose **Refunded** and decide whether to notify the customer.

After a partial refund, keep the current status. Changing the status never sends money. Only the **Refund payment** button does.

> **Do not change Additional Data by hand.** On the Edit page it is an editable field, and saving writes back what was there when the page opened. Always reload the Edit page before you save anything.

### Exceptions and what to do

Your Merchant dashboard is at <https://business.revolut.com/merchant>. The log is explained in [Find problems](#find-problems).

| Situation | How you notice | What to check | What to do |
|---|---|---|---|
| **Refund still processing** | The refund is not finished in the Merchant dashboard | How long ago it was sent | Wait up to 2 days. Do not refund again. Do not set the order to Refunded yet |
| **Refund failed** | The rejection message, or an error in the log | The reason. `insufficient_funds` means that your Revolut Business account has too little money | Fix the cause, for example add money. Then refund again |
| **Refund result unknown** | The message says so | The payment in the Merchant dashboard: is the refund there? | Do not refund again before you have checked this |
| **Refund made in the Revolut dashboard** | You made it there | The refunded amount at Revolut | The shop counts it before the next refund, but does not show it on the order. Write a comment in **Order History**. Change the status by hand |
| **Second payment** for a paid order | Log: `second payment for an already paid order, refund it` | Both payments in the Merchant dashboard | Refund the second payment **in the Revolut dashboard**. The shop button refunds only the first one |
| **Late payment**: paid after the order was cancelled or refunded, or its stock was released | Log: `late payment recorded as paid, check the order and its stock`. The order is now paid | Is the product still in stock? Did you already tell the customer that the order was cancelled? | Ship it, or refund it in full |
| **Payment for a deleted order** | Log: `payment completed for a deleted order` | The order. The order list has a filter for deleted records | Restore the order and run `php artisan revolut:reconcile ORDER-UUID`. Or refund in the Revolut dashboard |
| **Payment does not match the order** | Log: `completed payment does not match the order, not marked paid`. The order stays unpaid | The amounts and `failed_check` in the log entry. Was the order changed after the customer started to pay? | Do not mark the order as paid. Refund in the Revolut dashboard and ask the customer to order again |
| **Payment attempt is missing on the order** | Log: `payment completed for an attempt that is no longer recorded` | The payment in the Merchant dashboard. Someone probably saved an old copy of the order | Refund in the Revolut dashboard, or ask your developer to repair the order |
| **Paid order set back to unpaid by hand** | The customer sees "We already have a payment for this order" | `revolut_payment` in **Additional Data** | Set the order back to paid. To return the money, refund it after that |

### Find problems

The shop writes problems to its log. It does not send an email about them. This command shows the latest ones:

```bash
grep -hE "\.(CRITICAL|ERROR): .*Revolut" storage/logs/laravel*.log | tail -n 20
```

No output means that nothing was found. A `CRITICAL` line always concerns money and needs a person. An `ERROR` line can be a short connection problem that the next check repairs. Lines about a refund or a late payment always need a person. Ask your developer to send critical log entries to your email or chat.

To check one order now, run `php artisan revolut:reconcile ORDER-UUID`. See [Commands](#commands).

## How it works

```mermaid
sequenceDiagram
    participant C as Customer
    participant S as Shop
    participant R as Revolut
    C->>S: Places the order, chooses Revolut Pay
    S-->>C: Payment page with the button
    C->>S: Clicks the button
    S->>R: Creates a Revolut order with the exact amount
    R-->>S: Order ID and token
    C->>R: Pays by account or card
    par Message from Revolut
        R->>S: Signed webhook, order completed
    and Return of the customer
        C->>S: Comes back to the shop
    end
    S->>R: Is this order really paid?
    R-->>S: State, amount, currency, reference
    S->>S: Checks everything, marks the order paid
    S-->>C: Order confirmation page
```

The shop never trusts the message or the browser alone. Both only make it ask Revolut. If both are missed, the check every 15 minutes asks the same question.

**An order becomes paid only when all of this is true:**

1. The Revolut order was created by this shop for this order.
2. Revolut reports it as a payment in the state `completed`.
3. The reference at Revolut is the UUID of this order.
4. The currency is the same.
5. The amount is the same, to the last cent.

**Protection against paying twice:** two browser tabs share one Revolut order, so only one payment is possible. If the order amount has changed, the old Revolut order is cancelled before a new one is created. While the shop holds a payment for an order, it never starts another one, even if the order is set back to unpaid. After a full refund the order can be paid again.

### Data stored on the order

Payments are in the existing `data` column of the `orders` table. Amounts are in the smallest currency unit.

| Key | Content |
|---|---|
| `revolut_attempts` | Each started payment, by Revolut order ID: `token`, `amount`, `currency`, `created_at` and `closed`. `closed` is `true` when the attempt can no longer pay the order, for example because it was cancelled, failed or fully refunded at Revolut |
| `revolut_payment` | The confirmed payment: `order_id`, `amount`, `currency` and `sandbox` (`true` for pretend money) |

Card numbers never reach your shop. The customer enters them at Revolut.

## Troubleshooting

Start with [Find problems](#find-problems). The log often names the cause.

### Checkout and payment page

| Symptom | Likely cause | Fix |
|---|---|---|
| **Revolut Pay is missing at checkout** | One of the three keys is empty | Run the check in [Configure, step 5](#step-5-switch-it-on). It must print `bool(true)` |
| | `REVOLUT_ENABLED` is `false`, or old settings are cached | Set it to `true`. Run `php artisan config:clear` |
| | The shop's `config/payment-methods.php` switches method 14 off | Remove the `active` and `show_on_frontend` lines of method 14 there |
| | The order currency is not supported | See the [currency list](#what-you-get) |
| **No button, and the text "Revolut Pay is not available right now"** | An ad blocker or privacy extension blocks the Revolut script | Try a private window without extensions |
| | The public key is wrong or from the other environment | Copy it again. Both keys must come from the same environment |
| | The shop sends a Content Security Policy that blocks Revolut | Open the browser console (F12). It names each blocked address. See [shop duties](#install-step-5-do-the-shop-duties), item 6 |
| **No button and no text about it** | The shop layout does not print page scripts | See [shop duties](#install-step-5-do-the-shop-duties), item 3 |
| **A click on the button shows "Revolut Pay is not available right now"** | Wrong environment: the secret key does not match `REVOLUT_SANDBOX`. The log shows status 401 | Use both sandbox keys with `true`, or both production keys with `false`. Then run `php artisan config:clear` |
| | The key lacks a permission. The log shows status 403 | Create a key with the [right permissions](#production-keys) |
| | The shop cannot reach Revolut. The log shows a connection error | Ask your hosting company to allow outgoing `https` to `merchant.revolut.com` (sandbox: `sandbox-merchant.revolut.com`) |
| | More than 20 clicks in one minute | Wait a minute |
| **"This page has expired"** | The page was open too long | Reload it |
| **"This order can no longer be paid here"** | The order was cancelled or refunded, or Revolut Pay was switched off | Open the order in the admin panel |
| **"We already have a payment for this order"** | The payment does not match the order, or staff set the order back to unpaid | See the last rows of [Exceptions](#exceptions-and-what-to-do) |

### Confirmation of payments

| Symptom | Likely cause | Fix |
|---|---|---|
| **The webhook answers 400 to Revolut** | `REVOLUT_WEBHOOK_SECRET` does not belong to this webhook, for example after a change from sandbox to production | The log shows `Revolut webhook: signature verification failed`. Run `php artisan revolut:webhook` again, copy the printed line, then run `php artisan config:clear` |
| | The server clock is wrong by more than 5 minutes | Run `date -u` and compare it with the real UTC time. Switch on time synchronisation |
| **Paid at Revolut, but unpaid in the shop** | The message did not arrive | Run `php artisan revolut:reconcile ORDER-UUID`. It should end with `confirmed 1, failed 0.` Then do the [reachability check](#step-6-check-that-revolut-can-reach-the-shop) to find out why |
| | The amount, currency or reference is different. The command prints `needs a person, see the log` | See **Payment does not match the order** in [Exceptions](#exceptions-and-what-to-do) |
| **Missed payments are not found by themselves** | The scheduler does not run | See [Configure, step 7](#step-7-check-the-scheduler) |

### Refund button

| Symptom | Likely cause | Fix |
|---|---|---|
| **The Refund payment button is missing** | The order is unpaid, already fully refunded, or was not paid with Revolut Pay | Check the **Payment** tab of the order |
| | It was paid in the sandbox and the shop now uses production, or the other way round | Refund it in the dashboard of the environment where it was paid |
| | The order was marked paid by hand | The shop knows no Revolut payment for it. Refund it in the Revolut dashboard |
| | You may not edit orders | Ask an administrator for the permission |
| | The shop does not include the refund action | See [shop duties](#install-step-5-do-the-shop-duties), item 1 |

### Commands that fail

| Symptom | Likely cause | Fix |
|---|---|---|
| **`revolut:webhook` prints `Revolut cannot call ...`** | `APP_URL` is `http`, `localhost`, an IP address, a `.test` or `.local` name, or has an underscore | Set the public `https` address. For a shop on your computer, use a [tunnel](docs/SANDBOX.md#step-6-give-the-shop-a-public-address) |
| **`revolut:webhook` prints `Revolut secret key is not configured`** | The key is empty, or old settings are cached | Fill in `REVOLUT_SECRET_KEY` and run `php artisan config:clear` |
| **`revolut:webhook` prints `Revolut listWebhooks failed: ...`** | The key is wrong or from the other environment, or the shop cannot reach Revolut | Read the text after the colon. Use the key that matches `REVOLUT_SANDBOX`, then run `php artisan config:clear` |
| **`revolut:webhook` warns that more than one webhook is registered** | The same address was registered twice at Revolut | [Delete the extra one](docs/SANDBOX.md#delete-old-webhooks), then run the command again and copy the printed line |
| **`revolut:webhook` warns that the webhook does not send `ORDER_COMPLETED`** | The address was registered at Revolut by hand, for other events | [Delete that webhook](docs/SANDBOX.md#delete-old-webhooks) and run the command again |
| **`revolut:webhook` fails and the log shows status 422** | The account may already have 10 webhooks, the maximum | List them with `php artisan revolut:webhook --list`, then [delete old ones](docs/SANDBOX.md#delete-old-webhooks) |
| **Composer cannot find the package** | One of the two repositories is missing | Repeat [Install, step 1](#install-step-1-tell-composer-where-the-packages-are) |

## Reference

### Switch Revolut Pay off

Set `REVOLUT_ENABLED=false`, then run `php artisan config:clear`. On a server that uses the config cache, also run `php artisan config:cache`.

The method disappears from checkout and nobody can start a new payment. **Keep the three keys in `.env`.** With them, the shop still records payments that customers have already started, follows open refunds and lets you make new refunds.

### Replace a key

If a secret key may have leaked, act at once:

1. Create a new key with the [same permissions](#production-keys).
2. Put it in `.env` and reload the settings.
3. Run `php artisan revolut:webhook`. It proves that the new key works and prints the current webhook secret. If the secret differs from the one in `.env`, copy the line.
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
| `php artisan revolut:reconcile` | Checks unpaid orders of the last 14 days, and refunds that are not finished. The scheduler runs it every 15 minutes |
| `php artisan revolut:reconcile --hours=24` | The same for the last 24 hours |
| `php artisan revolut:reconcile ORDER-UUID` | Checks one order, however old it is |

`revolut:reconcile` prints a line for each payment it confirms, and ends with a summary of the payments:

```text
Order ORDER-UUID confirmed (REVOLUT-ORDER-ID).
Checked 2, confirmed 1, failed 1.
```

- **Checked:** unpaid orders with an open payment.
- **Confirmed:** payments that were now recorded.
- **Failed:** orders that could not be checked, or that need a person. Look in the [log](#find-problems). The next run tries again.

If there was an unfinished refund, lines about refunds come before the last line. `--hours` limits only the payment check, not the refund check.

The command never charges a customer and never sends a refund.

### Routes

| Method and path | Name | Purpose |
|---|---|---|
| `GET payment/revolut/pay/{order}` | `revolut.pay` | Payment page. `{order}` is the order UUID |
| `POST payment/revolut/pay/{order}/attempt` | `revolut.attempt` | Starts a payment when the button is clicked. At most 20 requests a minute from one visitor |
| `GET payment/revolut/success` | `revolut.return.success` | Return after a payment. Both return pages together: at most 30 requests a minute from one visitor |
| `GET payment/revolut/failure` | `revolut.return.failure` | Return after a failed or cancelled payment |
| `POST payment/revolut/webhook` | `revolut.webhook` | Receives the messages from Revolut |

Answers of the webhook:

| Answer | Meaning |
|---|---|
| `204` | Received. Nothing more to send |
| `400` | Wrong signature, or the message is too old |
| `503` | The shop could not reach Revolut to check the order. Revolut should send the message again |

### Webhook IP addresses

Allow these in your firewall if it filters visitors:

| Environment | Addresses |
|---|---|
| Production | `35.246.21.235`, `34.89.70.170` |
| Sandbox | `35.242.130.242`, `35.242.162.241` |

Checked on 2026-12-22. The [Merchant API documentation](https://developer.revolut.com/docs/api/merchant) has the current list. The shop always checks the signature, with or without a firewall rule.

### Add a language

The package has English and Polish texts. For another language, for example German (`de`), run in the shop folder:

```bash
mkdir -p lang/vendor/revolut/de
cp vendor/core45/coreshop-revolut/resources/lang/en/*.php lang/vendor/revolut/de/
```

Then translate the values in the new files. `messages.php` is for customers, `refunds.php` is for staff. Do not change the keys on the left or words that start with a colon, such as `:amount`. Do not edit files in `vendor/`. The text on the button comes from Revolut. See its [list of languages](https://developer.revolut.com/docs/sdks/merchant-web-sdk/types/locale).

### Update

```bash
composer update core45/coreshop-payments-core core45/coreshop-revolut
php artisan migrate
php artisan config:clear
```

On a server that uses the config cache, also run `php artisan config:cache`.

### Uninstall

If you only want to stop taking payments, [switch it off](#switch-revolut-pay-off) instead. After an uninstall, the refund button is gone for old Revolut Pay orders.

1. Set `REVOLUT_ENABLED=false`, reload the settings and wait until no payment or refund is open.
2. [Delete the webhook](docs/SANDBOX.md#delete-old-webhooks) while you still have the key.
3. Remove the package:

   ```bash
   composer remove core45/coreshop-revolut
   composer config --unset repositories.coreshop-revolut
   ```

4. Delete the `REVOLUT_` lines from `.env`, and `config/revolut.php` if you copied it. Run `php artisan config:clear`.
5. Remove the key in the API Console.

Keep `core45/coreshop-payments-core`: other payment methods need it. Old orders keep their data.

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
