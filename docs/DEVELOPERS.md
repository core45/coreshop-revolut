# Developer notes

This file is for the person who builds or maintains the shop. Shop owners need only the [README](../README.md) and the [sandbox guide](SANDBOX.md).

- [Shop duties](#shop-duties)
- [How it works](#how-it-works)
- [Data stored on the order](#data-stored-on-the-order)
- [Refunds](#refunds)
- [Routes](#routes)
- [All settings](#all-settings)
- [Add a language](#add-a-language)
- [Automated tests](#automated-tests)

## Shop duties

The package cannot do these things itself. The numbers are the same as in the [table in the README](../README.md#install-step-4-check-the-shop-duties). Never edit files in `vendor/`.

### 1. Page scripts

The payment page adds its script to a Blade stack. The layout `resources/views/layouts/front.blade.php` must print it, before `</body>`:

```blade
@stack('scripts')
```

### 2. Refund button

Add the shared refund action to `getHeaderActions()` in `EditOrder.php` and `ViewOrder.php`, both in `app/Filament/Resources/Orders/Pages`:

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

If you call `refund()` of the payment method from your own code, **never do it inside a database transaction**: a rollback would delete the record of a refund that is already on its way, and the next try could send the money twice.

### 3. Scheduler

The package schedules `revolut:reconcile` every 15 minutes itself, whenever `REVOLUT_SECRET_KEY` is set. Add nothing to `routes/console.php`. The server needs only the normal Laravel cron line. See [Check the scheduler](../README.md#step-4-check-the-scheduler).

### 4. robots.txt

It must contain this line. The payment pages have no language prefix, so a line such as `/en/payment/` does not cover them.

```text
Disallow: /payment/
```

If the shop builds the file in code, add `'/payment/'` to the list in `app/Services/RobotsTxtService.php`. The shop may serve the old version from its cache for up to an hour.

### 5. Back/forward cache

This applies only if the shop has `app/Http/Middleware/AllowBackForwardCache.php`. That middleware replaces the `no-store` header of public pages. The payment page must keep its own header. Add this to `shouldRewriteHeaders()`:

```php
if ($request->routeIs('revolut.pay')) {
    return false;
}
```

### 6. Content Security Policy

This applies only if the shop sends a `Content-Security-Policy` header. The payment page needs at least:

- scripts from `https://merchant.revolut.com` (sandbox: `https://sandbox-merchant.revolut.com`);
- its own inline script.

We found no official list of the other hosts that the Revolut window uses. Switch the policy to report-only on the test shop, make a sandbox payment and allow the reported Revolut hosts.

### 7. Main currency

`money.defaultCurrency` must be the code of the main currency in the `currencies` table (`main_currency`). `orders.total` is in the main currency, and the package charges that number when the currency of the order equals `money.defaultCurrency`. If the two differ, a foreign order is charged with the number of the main currency. The setting is in `config/money.php`, usually read from `DEFAULT_CURRENCY` in `.env`.

### Do not cache routes

In a shop with localised routes, `php artisan route:cache` can succeed and still make every localised address return 404. `php artisan route:clear` repairs it.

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
    par Webhook from Revolut
        R->>S: Signed webhook, order completed
    and Return of the customer
        C->>S: Comes back to the shop
    end
    S->>R: Is this order really paid?
    R-->>S: State, amount, currency, reference
    S->>S: Checks everything, marks the order paid
    S-->>C: Order confirmation page
```

The shop never trusts the webhook or the browser alone. Both only make it ask Revolut. If both are missed, the check every 15 minutes asks the same question.

**An order becomes paid only when all of this is true:**

1. The Revolut order was created by this shop for this order.
2. Revolut reports it as a payment in the state `completed`.
3. The reference at Revolut is the UUID of this order.
4. The currency is the same.
5. The amount is the same, to the last cent.

If check 3, 4 or 5 fails, or the order was deleted, a critical log entry names it in `failed_check`: `order_deleted`, `reference`, `attempt_currency`, `attempt_amount`, `order_currency` or `order_amount`. The scheduled check writes this entry once for each payment, not at every run. `php artisan revolut:reconcile ORDER-UUID` writes it again.

**Other payments that need a person** are logged as critical, once for each payment:

| Log entry | When |
|---|---|
| `second payment for an already paid order, refund it` | The order has another recorded Revolut payment |
| `payment completed for an order that was marked paid in another way` | The order is paid, but without a recorded Revolut payment: by hand or by another gateway |
| `payment completed for a deleted order, refund it or restore the order` | The order was deleted. Found by the webhook or by `revolut:reconcile`. The payment is not recorded. After the order is restored, the next check confirms it |
| `the order changed while its payment was being recorded, compare the amounts` | The order was edited between the check of the amount and the save. It stays paid |

"Once" is remembered in the cache for 30 days, so clearing the cache can repeat an entry.

**Late payments** are recorded, but they fulfil nothing. `MarkOrderAsPaid` in `core45/coreshop-payments-core` decides what is late, sets the order to `NEEDS_REVIEW` and takes no stock. This package only reports it, once: the error `late payment held for review, accept or refund the order`. Its `condition` is the reason stored in `orders.data`, under `payment_review.reason`:

| `condition` | Meaning |
|---|---|
| `order_cancelled` | The order was cancelled before the payment arrived |
| `order_refunded` | The order was refunded before the payment arrived |
| `stock_reservation_released` | The shop reserves stock, the order no longer has a reservation, and at least one of its products is no longer available in the needed quantity, or the shop refuses the order for another reason |

A payment of an order whose reservation has ended is not late when every product is still available and the shop finds nothing else missing. The order is then confirmed as usual.

The reason stays on the order after staff decide. It is not logged for a later payment of the same order that arrives on time. `revolut:reconcile` counts a held payment as confirmed and prints `paid too late, held for review`. If the `OrderStatus` of the shop has no `NEEDS_REVIEW` case, the core confirms a late payment as usual and logs an error of its own.

An unpaid order that was moved to another payment method can still be paid by its open Revolut attempt. It keeps the other payment method, and its refund button follows that method.

**The missed-payment check** (`revolut:reconcile`) looks at orders with an open attempt of the environment in use, also when they are paid, deleted or moved to another payment method. The time limit counts from the start of the attempt. The recorded payment of an order is not checked again.

**Sandbox on a live shop:** with `sandbox` on and `APP_ENV=production`, the method is hidden and no payment is confirmed. `revolut:reconcile` prints a warning at every run and logs it at most once a day: `sandbox mode is on in a production app, so Revolut Pay is hidden and live payments are not checked. Set REVOLUT_SANDBOX=false.` Nothing else reports it, and the scheduler runs the command only when a secret key is set.

**Protection against paying twice:** two browser tabs share one Revolut order, so only one payment is possible. If the order amount has changed, the old Revolut order is cancelled before a new one is created. While the shop holds a payment for an order, it never starts another one, even if the order is set back to unpaid. After a full refund the order can be paid again.

## Data stored on the order

Payments are in the existing `data` column of the `orders` table. Amounts are in the smallest currency unit.

| Key | Content |
|---|---|
| `revolut_attempts` | Each started payment, by Revolut order ID: `token`, `amount`, `currency`, `created_at`, `closed` and `sandbox`. `closed` is `true` when the attempt can no longer pay the order, for example because it was cancelled, failed or fully refunded at Revolut. The shop asks Revolut only about attempts of the environment it uses now |
| `revolut_payment` | The confirmed payment: `order_id`, `amount`, `currency` and `sandbox` (`true` for pretend money) |

The package protects both keys: if an order is saved with an older copy of `data`, attempts and the confirmed payment are kept. A stored attempt can be closed, but not changed. The protection is complete only for a save inside a transaction. Without one, a change made at the same moment can still be lost. Refunds are not in this column.

**Deleted orders are saved quietly.** When the package closes an attempt of a deleted order, it uses `saveQuietly()`, so observers and other listeners on the order model do not run for that save. Otherwise a listener that gives customers access to paid products could give it back for the deleted order.

## Refunds

The code is in `src/Actions/RefundRevolutPayment.php`. Every refund is saved before it is sent, so a refund whose answer is lost is still known.

### Table `revolut_refunds`

`php artisan migrate` creates it.

| Column | Content |
|---|---|
| `order_id` | The order. No foreign key: the record stays when the order is deleted for good |
| `payment_id` | The Revolut order the money goes back from. Indexed. The shop adds up refunds by this column alone |
| `refund_id` | The Revolut order of the refund. Empty until Revolut has named it. Indexed |
| `idempotency_key` | A UUID. It is sent as `Idempotency-Key` and as `merchant_order_data.reference`, so the refund has this reference at Revolut, not the order UUID |
| `amount`, `currency` | The amount, in the smallest unit of `currency` |
| `is_full` | Staff asked for everything that was left |
| `sandbox` | The environment of the payment |
| `state` | See below |
| `reason` | Why the refund failed |
| `was_unknown` | The result was unknown at first and had to be found out |
| `sent_at`, `resolved_at` | When it was saved for sending, and when the state stopped being `requested` |
| `reported_at` | When the log entry `check it in the Revolut panel` was written. A failed lookup does not set it. From then on, `updated_at` is the time of the last check |

| State | Meaning |
|---|---|
| `requested` | Saved, but there is no clear answer. The result is unknown |
| `processing` | Revolut accepted it and is working on it |
| `completed` | The money was returned |
| `failed` | No money was sent |

### Which amount is sent

- The amount from the form is in the shop's main currency. The order total or more means a full refund: everything that is left, but never more than the confirmed amount.
- For a payment in another currency, only a full refund is possible. It sends everything that is left.
- "Left" is the payment minus the refunds known to the shop, or minus the refunded amount at Revolut, whichever is higher.

### Unknown results

A timeout, a 5xx, 408 or 409 answer, or an answer the shop cannot read leaves the refund in `requested`. Any other 4xx answer to the first request means `failed`. On a repeat it proves nothing about the first request, so the refund stays `requested`.

The shop looks for such a refund with `GET /api/orders?merchant_order_data_reference=IDEMPOTENCY-KEY` and reads each match again by its ID. It does this in `revolut:reconcile` and before every new refund of the payment. A match counts only if:

- its type is `refund`;
- `related_order_id` is our payment;
- amount and currency are the same;
- its reference is our key, or is missing.

A refund that is already saved in another row is passed over. If nothing else is found, the answer is "not found", unless Revolut returned more money than the completed refunds explain. That case, any other match and any answer the shop cannot read count as "could not ask". Then nothing is sent, and staff are told to try again in a few minutes.

| Time | What happens |
|---|---|
| Up to 24 hours after `sent_at` | If Revolut does not know the refund, staff can repeat it. The same request goes out with the original key. Revolut does not document how long it remembers a key, so the shop does not do this later |
| 24 to 96 hours | Nothing is sent. The shop only looks |
| After 96 hours | If Revolut does not know the refund, and reports no more refunded money than the completed refunds explain, it becomes `failed`. Otherwise it stays `requested`. If the lookup works, one error that ends with `check it in the Revolut panel` is logged once, and staff are sent to the Merchant dashboard. If the lookup fails, an error that ends with `repair the lookup, do not refund by hand` is logged at most once a day, and `error` names the cause. After the repair, the first entry can still follow |
| 24 hours after an unknown refund was found or repeated | The same amount is refused, because staff were told to repeat it. Other amounts work |

While a refund is `requested`, no other refund of that payment is sent. Revolut documents the filter for refunds, but not how soon a new refund appears in the list. [Sandbox test 10](SANDBOX.md#test-10-find-a-refund-again) checks it.

### What `revolut:reconcile` does with refunds

It checks every `requested` and `processing` refund of the environment in use, however old, also when the order is unpaid or deleted. After `reported_at` is set, it checks that refund only once a day, or when you give the order UUID. While the lookup fails and `reported_at` is empty, it checks at every run. It never sends a refund.

Revolut can send `ORDER_COMPLETED` for the refund itself. For a refund made by the shop, the webhook writes the info `a refund made by the shop is completed`. For one made in the Merchant dashboard it writes the warning `no matching order`. It answers 204 both times. The state in the table changes with the next check.

## Routes

| Method and path | Name | Purpose |
|---|---|---|
| `GET payment/revolut/pay/{order}` | `revolut.pay` | Payment page. `{order}` is the order UUID. Needs the signed reference of the order. At most 30 requests a minute from one visitor |
| `POST payment/revolut/pay/{order}/attempt` | `revolut.attempt` | Starts a payment when the button is clicked. Needs the signed reference of the order. At most 20 requests a minute from one visitor |
| `GET payment/revolut/success` | `revolut.return.success` | Return after a payment. Both return pages together: at most 30 requests a minute from one visitor |
| `GET payment/revolut/failure` | `revolut.return.failure` | Return after a failed or cancelled payment |
| `POST payment/revolut/webhook` | `revolut.webhook` | Receives the webhooks from Revolut. No limit |

The signed reference is the query parameters `order` and `order_signature` of `OrderReturnReference` in `core45/coreshop-payments-core`. Build links to the first two routes with `Core45\Revolut\Support\PaymentPageLink::to('revolut.pay', $order)`, not with `route()` alone. Without a valid reference for the order in the path, both routes answer as for an unknown order.

Answers of the webhook:

| Answer | Meaning |
|---|---|
| `204` | Received. Nothing more to send |
| `400` | Wrong signature, or the webhook is too old. The warning is logged at most once a minute |
| `413` | The message is larger than 64 KB |
| `503` | The shop could not reach Revolut to check the order. Revolut should send the webhook again |

In a browser the webhook address returns 404 or 405, because it accepts only POST. If the package is not installed, a POST returns 404 or 419, depending on the shop's own routes.

## All settings

Copy the config file only if you want to change a setting without an `.env` name:

```bash
php artisan vendor:publish --tag=revolut-config
```

This creates `config/revolut.php`. Run `php artisan config:clear` after a change.

| Key | Default | Meaning |
|---|---|---|
| `active`, `show_on_frontend` | `REVOLUT_ENABLED` | Switch the method on and show it at checkout |
| `sandbox` | `REVOLUT_SANDBOX` | Sandbox or production. The sandbox does not work with `APP_ENV=production` |
| `secret_key`, `public_key`, `webhook_secret` | `REVOLUT_SECRET_KEY`, `REVOLUT_PUBLIC_KEY`, `REVOLUT_WEBHOOK_SECRET` | The two keys and the webhook secret. Keep them in `.env` |
| `webhook_url` | `REVOLUT_WEBHOOK_URL` | Empty means `APP_URL` with `/payment/revolut/webhook` |
| `api_version` | `REVOLUT_API_VERSION` | Version of the Merchant API |
| `timeout` | `REVOLUT_TIMEOUT` | Seconds to wait for Revolut |
| `supported_currencies` | the [11 currencies](../README.md#what-you-get) | Orders in other currencies cannot use Revolut Pay |
| `pending_expiry` | `PT30M` | An unfinished payment expires at Revolut after this time. The next click starts a new one. Allowed: `PT1M` (1 minute) to `PT720H` (30 days). See [Shorten the time to pay](../README.md#optional-shorten-the-time-to-pay) |
| `reconcile_hours` | `336` | How far back the shop looks for missed payments, from the start of the payment: 14 days |
| `webhook_tolerance` | `300` | Largest accepted difference between the time of a webhook and the server clock, in seconds |
| `production_url`, `sandbox_url` | Revolut's addresses | Do not change |

## Add a language

The package has English and Polish texts. For another language, for example German (`de`), run in the shop folder:

```bash
mkdir -p lang/vendor/revolut/de
cp vendor/core45/coreshop-revolut/resources/lang/en/*.php lang/vendor/revolut/de/
```

Then translate the values in the new files. `messages.php` is for customers, `refunds.php` is for staff. Do not change the keys on the left or words that start with a colon, such as `:amount`. Do not edit files in `vendor/`. The text on the button comes from Revolut. See its [list of languages](https://developer.revolut.com/docs/sdks/merchant-web-sdk/types/locale).

## Automated tests

The package itself contains no tests. Some shops have their own tests for it. Check:

```bash
ls tests/Feature/Payments/Revolut*Test.php
```

**"No such file" or "no matches found"?** Your shop has none.

If files are listed:

1. Check that the tests use a temporary database, and not your real one:

   ```bash
   grep -E 'DB_(CONNECTION|DATABASE)' phpunit.xml
   ```

   ```text
           <env name="DB_CONNECTION" value="sqlite"/>
           <env name="DB_DATABASE" value=":memory:"/>
   ```

   **If you do not see `:memory:`, stop.** Tests can delete everything in the database they use.

2. Clear the config cache. Do not skip this: with a cached config the tests ignore the file you just checked.

   ```bash
   php artisan config:clear
   ```

3. Run the tests:

   ```bash
   php artisan test --compact tests/Feature/Payments --filter=Revolut
   ```

**A pass** ends with a line that contains only `passed`. The numbers change over time:

```text
  Tests:    463 passed (2161 assertions)
```

These tests need no Revolut account, no keys and no internet. They use invented answers from Revolut. They do not replace the [sandbox tests](SANDBOX.md#part-c-run-the-tests).
