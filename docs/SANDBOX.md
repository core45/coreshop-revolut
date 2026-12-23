# Create a Revolut sandbox and test your shop

**The money in the sandbox is not real, and real cards do not work there.** The sandbox is a separate copy of Revolut, made for testing. Nothing you do in it can cost you or a customer anything.

This guide is for someone who has never used a payment sandbox. You need no approved Revolut business account.

**You need:**

- an email address and a phone number;
- a **test copy** of your shop, on your own computer or on a test server. See the next section;
- the package installed in that copy. Do [Install](../README.md#install) in the README, including the shop duties.

> **Do not use a shop that is open to customers.** In sandbox mode anyone can "pay" with a public test card, and the shop treats the order as paid. A new shop that is not open yet is fine, but set `APP_ENV=staging` until you finish: with `production` the shop hides Revolut Pay in sandbox mode.

## Get a test copy of the shop

A test copy is a second installation of the shop. It must never touch the real shop, its customers or its money. If you have none, send this text to your developer or hosting company:

```text
Please make a test copy of our Coreshop shop, on a test server with its own public
https address (or on my computer).
- It needs its own database, not the one of the live shop.
- No emails to customers: set MAIL_MAILER=log.
- No live keys: remove the live keys of payment, delivery, invoice and other services.
- Its own APP_URL.
- APP_ENV must not be "production". Use "staging" (or "local" on my computer).
- Not open to search engines.
- If it is behind a password, leave /payment/revolut/webhook open. Revolut has no password.
Please give me an admin login, and a way to edit .env and run commands.
```

> **A copied database contains real customers.** Protect it like the live shop, and delete it when you no longer need it. Better: ask for a copy without customers and orders.

## Contents

- [Get a test copy of the shop](#get-a-test-copy-of-the-shop)
- [Part A: Create the sandbox](#part-a-create-the-sandbox)
- [Part B: Connect the shop](#part-b-connect-the-shop)
- [Part C: Run the tests](#part-c-run-the-tests)
- [Part D: Finish](#part-d-finish)

## Part A: Create the sandbox

### Step 1: Create the account

1. Open the [API Console](https://developer.revolut.com/console).
2. Create an account with your email address.
3. When asked which environment you want, choose **Sandbox**.

**You should see** the home screen of the API Console with a Sandbox banner. The account switcher in the top right corner shows the Sandbox account.

Revolut has now created a test company and a test key for you.

### Step 2: Open the test bank

The sandbox has its own Revolut Business website. You will look up test payments there.

1. In the API Console, look at the bottom of the menu on the left.
2. Click **Business Sandbox**. A pop-up shows an email and a password.
3. Copy both.
4. Click **Open sandbox** and log in with them.

These are not the login details of a real Revolut account. Save them in your password manager, and name them "Revolut sandbox".

**You should see** the Revolut Business website of your test company. Open its Merchant dashboard at <https://sandbox-business.revolut.com/merchant> and bookmark it.

### Step 3: Only if you already have a sandbox account

Skip this step if you did steps 1 and 2.

Revolut also has a [direct sign-up page](https://sandbox-business.revolut.com/signup) for the sandbox. **Use the API Console instead.** The keys come only from there, and we could not confirm that a directly created account appears in it.

If you signed up directly before, open the [API Console](https://developer.revolut.com/console) and look in the account switcher, top right. If your Sandbox account is there, go to step 4. If it is not, do steps 1 and 2. They give you a new sandbox account with a key. Use only that one from now on.

### Step 4: Copy the two keys

1. Go back to the [API Console](https://developer.revolut.com/console).
2. Check that the Sandbox banner is visible.
3. Click **Home**. Both keys are in the column on the right.
4. In the box **Sandbox full access API key**, click the copy icon. This is your **secret key**. It starts with `sk_`.
5. In the box **SDK keys**, click the copy icon next to **Merchant Public key**. This is your **public key**. It starts with `pk_`.

Do not use the two **signing key** downloads. The shop does not need them.

> The example command in the middle of the home screen shows your full secret key. Hide it before you share your screen or take a screenshot.

**You should have** two values. You will put them in the shop in the next step.

## Part B: Connect the shop

Run all commands in the folder of your **test** shop. In the examples, replace the shop address with your own.

A **webhook** is a message that Revolut sends to your shop when an order is paid. The shop needs your two keys and one **webhook secret**, which proves that a webhook is really from Revolut.

### Step 5: Fill in the settings

1. Make a copy of your settings, so that you can go back later:

   ```bash
   cp -n .env .env.backup
   ```

   This prints nothing. It does not overwrite an older copy.

2. Open `.env` and add this block. If the names are already there, change their values instead.

   ```dotenv
   # Revolut Pay, sandbox
   REVOLUT_ENABLED=false
   REVOLUT_SANDBOX=true
   REVOLUT_SECRET_KEY=your-sandbox-secret-key
   REVOLUT_PUBLIC_KEY=your-sandbox-public-key
   REVOLUT_WEBHOOK_SECRET=
   ```

   Leave the last line empty. You get the webhook secret in step 7.

3. Check the name of the environment. In sandbox mode the shop hides Revolut Pay if it is `production`.

   ```bash
   php artisan config:clear
   php artisan env
   ```

   ```text
      INFO  The application environment is [staging].
   ```

   `staging` and `local` are both fine. If you see `production`, change `APP_ENV` in `.env` to `staging` and run both commands again.

### Step 6: Give the shop a public address

Revolut must be able to send webhooks to your shop. It cannot reach an address that exists only on your computer, such as `https://myshop.test`. It also refuses `localhost` and plain IP addresses.

**Is your test shop on a test server, with its own `https` address?** Put that address in `APP_URL` in `.env`, run `php artisan config:clear` and go to [step 7](#step-7-register-the-webhook). You need no tunnel.

**Is your test shop on your own computer?** Use a tunnel. A tunnel gives your computer a temporary public address. This example uses Cloudflare's free tunnel, which needs no account.

> While the tunnel runs, anyone who knows the address can open your test shop, including its admin login and every file in its `public` folder. Use test data only, and stop the tunnel when you finish.

**Before you start the tunnel,** switch off detailed error pages. They can show passwords and keys from your `.env` file to strangers. In `.env`, set:

```dotenv
APP_DEBUG=false
```

Then run `php artisan config:clear`.

1. Install the tunnel program. On a Mac with Homebrew:

   ```bash
   brew install cloudflared
   ```

   For other systems, see [Cloudflare's downloads](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/downloads/).

2. Open a terminal in the shop folder and start the shop. Leave this window open.

   ```bash
   php artisan serve --port=8000
   ```

   ```text
      INFO  Server running on [http://127.0.0.1:8000].
   ```

   Do this even if you normally use Herd, Valet or Docker. The tunnel needs an address that accepts any host name.

3. Open a **second** terminal and start the tunnel. Leave this window open too.

   ```bash
   cloudflared tunnel --url http://127.0.0.1:8000
   ```

   After a few seconds it prints your public address:

   ```text
   INF +--------------------------------------------------------------------------------------------+
   INF |  Your quick Tunnel has been created! Visit it at (it may take some time to be reachable):  |
   INF |  https://random-words-here.trycloudflare.com                                               |
   INF +--------------------------------------------------------------------------------------------+
   ```

4. Put that address in `.env`. Change these two lines. If one is missing, add it:

   ```dotenv
   APP_URL=https://random-words-here.trycloudflare.com
   TRUSTED_PROXIES=127.0.0.1
   ```

   `APP_URL` gives Revolut the address for its webhooks. `TRUSTED_PROXIES` tells the shop that visitors arrive through the tunnel over `https`. Without it, the return links may start with `http://`. In [Part D](#part-d-finish) you put the old values back.

5. Open a **third** terminal, for all other commands, and load the settings:

   ```bash
   php artisan config:clear
   ```

   ```text
      INFO  Configuration cache cleared successfully.
   ```

6. Open the `https://...trycloudflare.com` address in your browser.

**You should see** your shop. From now on, **always use this address**, not the old local one.

| Problem | Fix |
|---|---|
| The page has no styling, or it never finishes loading | Stop `npm run dev` if it is running. Run `npm run build` once |
| An error page from Cloudflare | Check that `php artisan serve` is still running in the first window |
| "Site not found" right after the start | The new address is not known everywhere yet. This usually takes a minute, but it took 8 minutes in one of our tests. Wait and reload |

**The address changes every time you start the tunnel.** After a restart, repeat points 4 and 5 and then step 7. You get a new webhook secret too.

### Step 7: Register the webhook

1. Register it:

   ```bash
   php artisan revolut:webhook
   ```

   ```text
   Webhook registered for https://your-test-shop-address/payment/revolut/webhook
   Add this line to your .env file:
   REVOLUT_WEBHOOK_SECRET=wsk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
   ```

   If you see an error instead, see [Commands that fail](../README.md#commands-that-fail).

2. In `.env`, replace the whole `REVOLUT_WEBHOOK_SECRET=` line with the last printed line. After a tunnel restart the line is not empty: replace the old secret.
3. In `.env`, switch the method on:

   ```dotenv
   REVOLUT_ENABLED=true
   ```

4. Load the settings again:

   ```bash
   php artisan config:clear
   ```

### Step 8: Checkpoint

1. [Check the shop address](../README.md#step-1-check-the-shop-address) with your test address. The answer must be `400`. Then check that the keys are loaded, as in [Switch it on](../README.md#step-5-switch-it-on), point 2. The answer must be `bool(true)`.
2. Open the shop at its public address, put a product in the cart and go to checkout.

   **You should see** Revolut Pay in the list of payment methods. If not, see [Revolut Pay is missing at checkout](../README.md#checkout-and-payment-page).

3. Choose Revolut Pay and place the order.

   **You should see** a page with the amount and a Revolut Pay button. If the button is missing, see [there is no button](../README.md#checkout-and-payment-page).

Leave this page open. You will use this order in test 1.

## Part C: Run the tests

### Before you begin

**Where to look after each test:**

| Place | Address | What to look at |
|---|---|---|
| Your shop | The public address | What the customer sees |
| Admin panel | The public address with `/admin`, then **Orders** | The **Paid** and **Status** columns |
| Sandbox Merchant dashboard | <https://sandbox-business.revolut.com/merchant> | The payment and its amount |
| **Request log** | See below | Each request to the shop, including `/payment/revolut/webhook` |

**Where is the request log?**

- **Own computer:** the first terminal window, with `php artisan serve`.
- **Test server:** the access log of the web server. Look for **Access log** in the hosting panel, or ask the hosting company. If you cannot see it, skip the checks of the request log. The other checks are enough.

**Test cards.** Use any three-digit CVV and any future date.

| Card number | Result |
|---|---|
| `4929420573595709` | Visa, success |
| `5281438801804148` | Mastercard, success |
| `4929573638125985` | Declined: not enough money |
| `4532336743874205` | Declined: expired card |

**Tips:**

- Use your own email address in test orders. If the test shop sends emails, they come to you.
- Write down the number of every test order. You need the list in [Part D](#part-d-finish).
- A payment in PLN is usually confirmed within seconds. In our tests, payments in EUR and USD took 3 to 4 minutes. Until then the shop says "We are confirming your payment".
- Now and then the sandbox leaves a payment or a refund in `processing` for much longer, in our tests for more than 45 minutes. This is not a fault of your shop. Continue with the next test and run `php artisan revolut:reconcile` later.
- For success tests, avoid order totals from 10.01 to 10.05. Some of them trigger a planned decline.
- "Paid status" below means **Processing** for an order with goods to ship, and **Completed** for digital goods only.

### Overview

Do the tests in this order. The steps for each one are below the table. The last test makes the shop unreachable for a moment.

| # | Test | The customer sees | Admin panel | Sandbox Merchant dashboard |
|---|---|---|---|---|
| 1 | [First successful payment](#test-1-first-successful-payment) | Order confirmation page | Paid: green tick. Paid status | One completed payment, same amount |
| 2 | [Create a test customer](#test-2-create-a-test-customer) | Order confirmation page | Paid: green tick. Paid status | One completed payment |
| 3 | [Pay from a Revolut account](#test-3-pay-from-a-revolut-account) | Order confirmation page | Paid: green tick. Paid status | One completed payment |
| 4 | [Declined card, then retry](#test-4-declined-card-then-retry) | An error, then the order confirmation page | Not paid after the decline. Paid once after the retry | One completed payment. The declined try may be listed too |
| 5 | [Customer cancels](#test-5-the-customer-cancels) | The payment page again, with a message | Not paid, status Pending. Paid after the retry | One completed payment after the retry |
| 6 | [Declined account payment](#test-6-declined-account-payment) | An error, and the chance to pay again | Not paid, status Pending | No completed payment |
| 7 | [Webhook without a return](#test-7-the-webhook-arrives-but-the-customer-does-not-return) | Nothing, the tab is closed | Paid: green tick. Paid status | One completed payment |
| 8 | [Two tabs](#test-8-two-tabs) | First tab: order confirmation page. Second tab: no second payment | Paid once | **One** completed payment, not two |
| 9 | [Refunds](#test-9-refunds) | Nothing | Refund messages. The order status does not change | The refunds, with the full amount returned |
| 10 | [Find a refund again](#test-10-find-a-refund-again) | Nothing | The shop refuses to send the same refund twice | **One** refund of 5,00, not two |
| 11 | [Every currency](#test-11-every-shop-currency) | Order confirmation page, correct currency | Paid: green tick, for each order | One completed payment in each currency |
| 12 | [Missed webhook](#test-12-the-webhook-is-missed) | The return page does not load | Not paid, then paid after the command | One completed payment |

The dashboard may use other words for these states. What counts is the number of payments and their amounts.

### Test 1: First successful payment

1. On the payment page, click the Revolut Pay button.
2. Choose **Checkout as a guest**.
3. Enter card `4929420573595709`, a future date, CVV `123` and any postcode.
4. Enter an invented first name and last name, and an email address.
5. Switch **off** the option **Securely save my card information**. It is on by default, and it belongs to test 2.
6. Click the **Pay** button.

**Expected:** the shop shows the order confirmation page. The order is paid. The request log shows a request to `/payment/revolut/webhook`.

If the order stays unpaid, stop here and see [Confirmation of payments](../README.md#confirmation-of-payments). The other tests need this one to work.

Repeat the test with the Mastercard number if you like.

### Test 2: Create a test customer

This creates a pretend Revolut customer. You need it for tests 3 and 6.

1. Place a new order and click the Revolut Pay button.
2. Choose **Checkout as a guest**.
3. Enter card `4929420573595709`, any CVV and a future date.
4. Enter an invented first name, last name and email address.
5. Leave the option **Securely save my card information** switched on.
6. Click the button that starts with **Save card and pay**.
7. Choose the country and enter an invented phone number that nobody has used before. **Write it down.** Numbers from `+1 201 555 0100` to `+1 201 555 0199` are reserved for invented use, and one of them worked in our test. Switch off the marketing option if you do not want it.
8. Click **Send verification code**. No SMS arrives.
9. Click the **Fill with** button, top right. It enters the code for you.
10. Finish the payment.

**Expected:** the order is paid, and you have a phone number that works as a test Revolut account.

If the number is refused, somebody has already used it. Try another one.

The number must look like a real one. In our test, this step accepted a number from the reserved British range `07700 900...`, but the sign-in in test 3 then refused it.

### Test 3: Pay from a Revolut account

1. Place a new order and click the Revolut Pay button.
2. Click **continue in browser**, enter the phone number from test 2 and click **Continue**. If Revolut shows a picture puzzle, solve it.
3. Enter the passcode `124455`.
4. Click **Autofill code**.
5. Under **Pay with**, check that **Revolut account** is selected.
6. Click the **Pay** button.
7. If you see a request to approve, click **Approve**.

**Expected:** the order is paid. There is no test version of the Revolut phone app, so everything happens in the browser.

The test account is in GBP, so the button may show the amount in pounds. The payment is still recorded in the currency of the order.

**Does the Revolut window say "Missing persistent Revolut Pay token"?** Close it and click the Revolut Pay button again. We saw this twice, each time in the first payment after a card was saved in test 2. The message comes from Revolut's own window, and the second click worked.

### Test 4: Declined card, then retry

1. Place a new order and click the Revolut Pay button.
2. Choose **Checkout as a guest**.
3. Pay with card `4929573638125985`. It has no money.
4. Look at the messages. The Revolut window shows the reason for a few seconds, for example "Insufficient funds". Then it closes, and the payment page of the shop says "The payment was not completed. You can try again."
5. In the admin panel, check that the order is **not** paid.
6. Go back to the payment page if you are not there, click the button again and pay with `4929420573595709`.

**Expected:** the first try fails and the second succeeds. The order is paid **once**.

### Test 5: The customer cancels

1. Place a new order and click the Revolut Pay button.
2. Close the Revolut window, or use its cancel or back button. Do not pay.

   **Expected:** you are back on the payment page of the shop, and the button is still there. The page also says "You cancelled the payment. You can try again." In the admin panel the order is not paid and its status is **Pending**.

3. Click the button again and pay with `4929420573595709`.

**Expected:** the order is paid.

If you closed the whole tab, open the payment page again from the history of your browser, or print its address with the command in [What the customer sees](../README.md#what-the-customer-sees). The command needs the order number, for example `261223-NRF-TTD`. It is in the order list of the admin panel.

### Test 6: Declined account payment

Revolut declines account payments with certain amounts on purpose. **Revolut documents these amounts for GBP only.** In other currencies the payment may simply succeed: in our test, an order of 10.02 PLN was paid. That is not a fault of your shop.

| Order total | Revolut declines it because of |
|---|---|
| 10.01 | No reason given |
| 10.02 | Not enough money |
| 10.03 | Suspected fraud |
| 10.04 | Withdrawal limit reached |
| 10.05 | Refused by the bank |

1. In the admin panel, set the price of a test product so that the **whole order**, with delivery, costs exactly 10.02. A digital product without delivery is easiest.
2. Order it and click the Revolut Pay button.
3. Sign in with the phone number from test 2, as in test 3. Revolut may remember you and skip this step.
4. Pay with **Revolut account**, not with a card.

**Expected in GBP:** the payment is refused. The order is not paid, and the customer can try again.

If your shop does not use GBP, do the test in your currency and note what happened. Test 4 already proves that the shop handles a refusal.

### Test 7: The webhook arrives, but the customer does not return

Many customers close the browser right after paying. The order must become paid anyway.

1. Place a new order. If the scheduler runs on this shop, wait until just after a quarter hour, for example 12:01 or 12:16. Otherwise its check could confirm the payment instead of the webhook. Then click the Revolut Pay button.
2. Pay with `4929420573595709`. **Close the browser tab as soon as you confirm the payment,** before the shop appears.
3. Wait a minute.
4. Look at the request log. You should see a request to `/payment/revolut/webhook`.
5. Open the order in the admin panel.

**Expected:** the order is paid, although nobody returned to the shop.

If you closed the tab too early, there is no payment in the Merchant dashboard. Repeat the test. If the shop appeared before you closed the tab, repeat it too.

### Test 8: Two tabs

A customer could open the payment page twice and pay twice. The shop must prevent this.

1. Place a new order. Copy the whole address of the payment page.
2. Open the same address in a second tab. You see the same page twice.
3. In the **first** tab, click the button and pay with `4929420573595709`.
4. In the **second** tab, click the button without reloading the page.

**Expected:** the second tab offers no second payment and takes you to the order confirmation page. If Revolut is still working on the first payment, the second tab says "We are confirming your payment. Please do not pay again." Wait a few seconds and click again. The Merchant dashboard has exactly **one** completed payment for this order.

### Test 9: Refunds

Use a paid order in the shop's **main currency** with a total above 10,00.

**First, a partial refund:**

1. In the admin panel, open the order with **View**.
2. Click **Refund payment**.
3. Enter `500`. The amount is in the smallest unit, so this means 5,00.
4. Confirm.

**Expected:** the message **Refund submitted to the payment gateway.** The Merchant dashboard shows a refund of 5,00. The order status has not changed.

**Then the rest:**

5. Reload the page. Click **Refund payment** again.
6. Leave the filled-in amount as it is. It is the full total, but the shop refunds only what is left.
7. Confirm.

**Expected:** the same message. Together, the two refunds equal the amount paid, not more.

**Check that both are finished:**

8. Run the check that normally runs every 15 minutes:

   ```bash
   php artisan revolut:reconcile
   ```

   The last line is about payments. No payment is open, so its numbers are usually zero:

   ```text
   Checked 0, confirmed 0, failed 0.
   ```

   If a refund was still open, lines about refunds come before it. They are explained in [Commands](../README.md#commands).

9. Reload the order, and open the payment in the Merchant dashboard.

**Expected:** the dashboard shows two finished refunds. On the order, the **Refund payment** button is gone. If a refund is not finished, wait and repeat point 8. Revolut can need up to 2 days.

Now change the order status by hand, as described in [Change the order status](../README.md#change-the-order-status).

### Test 10: Find a refund again

If the connection breaks during a refund, the shop asks Revolut whether the refund arrived. This test proves that Revolut can answer. It needs a person who can use the terminal.

**Do this only in the test shop.** Point 5 changes a refund record in its database.

1. Place a new order in the main currency, with a total above 10,00, and pay with `4929420573595709`.
2. Refund `500`, as in test 9.
3. In the shop folder, print the reference of this refund:

   ```bash
   php artisan tinker --execute='echo Core45\Revolut\Models\RevolutRefund::latest("id")->value("idempotency_key"), PHP_EOL;'
   ```

   ```text
   f1374e7f-e1cc-4360-9737-021f30a38d87
   ```

4. Ask Revolut for it. First enter your sandbox secret key. Nothing appears while you paste it.

   ```bash
   read -rs REVOLUT_KEY
   ```

   Then replace `REFUND-REFERENCE` with the reference from point 3:

   ```bash
   curl -s "https://sandbox-merchant.revolut.com/api/orders?merchant_order_data_reference=REFUND-REFERENCE" \
     -H "Authorization: Bearer $REVOLUT_KEY" \
     -H "Revolut-Api-Version: 2026-10-06"
   ```

   **Expected:** one order with `"type": "refund"`, `"amount": 500` and your reference. It should also have a `related_order_id`: the ID of the payment. The shop needs it to recognise the refund. In our tests the refund was in the list within a second.

5. Make the shop forget the answer, as if the connection had broken:

   ```bash
   php artisan tinker --execute='Core45\Revolut\Models\RevolutRefund::latest("id")->first()->update(["state" => "requested", "refund_id" => null]);'
   ```

6. Let the shop look for the refund. Use the number of this order:

   ```bash
   php artisan revolut:reconcile ORDER-NUMBER
   ```

   ```text
   Order ORDER-NUMBER: refund of 5,00 PLN is completed.
   Refunds checked 1, completed 1, failed 0.
   Checked 0, confirmed 0, failed 0.
   ```

   **Expected:** the refund is `completed` or `processing`. `requested` or `refund check failed` means that the shop did not find it. If only the last line appears, the scheduler was faster and has already found it. That is fine.

7. Reload the order, click **Refund payment** and enter `500` again.

   **Expected:** **The payment gateway rejected the refund.** The second line says that the earlier refund has reached Revolut. The Merchant dashboard shows only one refund of 5,00.

8. Remove the key from the terminal:

   ```bash
   unset REVOLUT_KEY
   ```

**The list is still empty after 10 minutes, or the shop does not find the refund?** The test failed. [Open an issue](https://github.com/core45/coreshop-revolut/issues) before you go live. Leave out the key.

### Test 11: Every shop currency

Skip this test if your shop has one currency.

For each active currency:

1. Switch the shop to that currency.
2. Place an order and pay with `4929420573595709`.
3. Compare the amount and currency on the payment page, in the Revolut window and in the Merchant dashboard. They must be the same.

**Expected:** every order is paid.

Then refund one order in a **foreign** currency:

1. Enter `500`. **Expected:** the shop refuses. The second line says that only a full refund is possible, and which number to enter.
2. Reload the page, click **Refund payment**, leave the filled-in amount and confirm. **Expected:** the full amount goes back in the foreign currency.

### Test 12: The webhook is missed

Sometimes a webhook is lost, for example when the server is down. The shop must find the payment later. In this test you make the shop unreachable on purpose. Do it last.

1. Place a new order. Write down its order number. The payment page shows it.
2. Click the Revolut Pay button and fill in card `4929420573595709`, but **do not confirm yet**.
3. Make the shop unreachable:

   - **Own computer:** in the second terminal window, press `Ctrl+C`. The tunnel stops.
   - **Test server:** run `php artisan down`. The shop now answers every visitor and every webhook with error 503.

4. Confirm the payment.

   **Expected:** Revolut accepts the payment. The return page shows an error, because the shop is unreachable.

5. In the shop folder, run this with your order number. It works although the shop is unreachable:

   ```bash
   php artisan revolut:reconcile ORDER-NUMBER
   ```

   ```text
   Order ORDER-NUMBER confirmed (REVOLUT-ORDER-ID).
   Checked 1, confirmed 1, failed 0.
   ```

   **Expected:** `confirmed 1`. The order was unpaid until now, and the command found the payment.

6. **Test server:** run `php artisan up`. Do not forget this, or the shop stays closed.
7. Open the order in the admin panel. On your own computer, use `http://127.0.0.1:8000/admin`. If you cannot log in there, skip this point. The output in point 5 is enough.

**Expected:** the order is paid.

If the command shows `Checked 0`, reload the order. It was probably paid before the shop became unreachable. Repeat the test.

To continue testing on your own computer, start the tunnel again. It has a new address, so repeat points 3 to 6 of [step 6](#step-6-give-the-shop-a-public-address), and then [step 7](#step-7-register-the-webhook).

## Part D: Finish

Do these steps in this order.

### Close open sandbox payments

Do this first, before you cancel orders or change to production keys. Production keys cannot see sandbox payments, so anything still open would stay unfinished.

1. Wait 30 minutes after your last test. Unfinished payments expire at Revolut in that time.
2. Run:

   ```bash
   php artisan revolut:reconcile
   ```

**Expected:** the last line ends with `failed 0.` If a line says that a refund is `processing` or `requested`, wait and run the command again.

### Clean up the test orders

1. In the admin panel, open **Orders** and search for the email address you used in the tests.
2. Compare the result with your list of test orders. **Work on one order at a time.** Never use a bulk delete.
3. For each order, click **Edit**. In **Order History**, click **Update Status** and choose **Cancelled**. Leave the option to notify the customer off.
4. Check the stock of the products you used. Paid test orders reduced it. Correct it by hand if this copy of the shop matters to you.
5. Set the price of the test product from test 6 back.

### Switch the method off

1. In `.env`, set `REVOLUT_ENABLED=false`.
2. If you used a tunnel, set `APP_URL` and `TRUSTED_PROXIES` back to their old values. They are in `.env.backup`. If `TRUSTED_PROXIES` is not in that file, delete the line from `.env`.
3. If you changed `APP_ENV` or `APP_DEBUG`, put the old values back. Stop the tunnel (point 5) before you switch `APP_DEBUG` on again.
4. Run `php artisan config:clear`.
5. If you used a tunnel, stop it and `php artisan serve` with `Ctrl+C` in their windows.
6. Delete `.env.backup` when you no longer need it. It contains secrets.

**Expected:** Revolut Pay is no longer shown at checkout.

### Delete old webhooks

Each new shop address, also each new tunnel address, adds a webhook to your sandbox account. Revolut allows at most 10. The package lists them but does not delete them.

1. See the list:

   ```bash
   php artisan revolut:webhook --list
   ```

   It prints a table with the columns `ID`, `URL` and `Events`. Copy the ID of a webhook that you no longer need. If the list is empty, it prints `No webhooks are registered.`

2. Enter your secret key. Nothing appears while you paste it, and it is not saved in the command history.

   ```bash
   read -rs REVOLUT_KEY
   ```

   Paste the key and press Enter.

3. Delete the webhook. Replace `WEBHOOK-ID`:

   ```bash
   curl -s -o /dev/null -w "%{http_code}\n" -X DELETE \
     https://sandbox-merchant.revolut.com/api/webhooks/WEBHOOK-ID \
     -H "Authorization: Bearer $REVOLUT_KEY" \
     -H "Revolut-Api-Version: 2026-10-06"
   ```

   A number that starts with `2` means success. `401` means a wrong key. `404` means a wrong ID.

   For a production webhook, use `https://merchant.revolut.com` and the production key. **Do not delete the webhook of your live shop**, or it gets no more webhooks.

4. Remove the key from the terminal:

   ```bash
   unset REVOLUT_KEY
   ```

5. Run the list again. The webhook is gone.

### Checklist

| # | Test | Passed | Failed | Not needed |
|---|---|---|---|---|
| 1 | First successful payment | ☐ | ☐ | |
| 2 | Create a test customer | ☐ | ☐ | |
| 3 | Pay from a Revolut account | ☐ | ☐ | |
| 4 | Declined card, then retry | ☐ | ☐ | |
| 5 | The customer cancels | ☐ | ☐ | |
| 6 | Declined account payment | ☐ | ☐ | ☐ no GBP |
| 7 | The webhook arrives without a return | ☐ | ☐ | |
| 8 | Two tabs | ☐ | ☐ | |
| 9 | Refunds | ☐ | ☐ | |
| 10 | Find a refund again | ☐ | ☐ | |
| 11 | Every shop currency | ☐ | ☐ | ☐ one currency |
| 12 | The webhook is missed | ☐ | ☐ | |

**Everything passed?** Continue with [Go live](../README.md#go-live).

**Something failed?** Find the symptom in [Troubleshooting](../README.md#troubleshooting). Do not go live before tests 1, 4, 7, 8, 9, 10 and 12 pass.
