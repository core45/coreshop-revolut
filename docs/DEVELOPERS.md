# Developer notes

This file is for the person who builds or maintains the shop. Shop owners need only the [README](../README.md) and the [sandbox guide](SANDBOX.md).

- [Shop duties](#shop-duties)
- [How it works](#how-it-works)
- [Data stored on the order](#data-stored-on-the-order)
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

**Protection against paying twice:** two browser tabs share one Revolut order, so only one payment is possible. If the order amount has changed, the old Revolut order is cancelled before a new one is created. While the shop holds a payment for an order, it never starts another one, even if the order is set back to unpaid. After a full refund the order can be paid again.

## Data stored on the order

Payments are in the existing `data` column of the `orders` table. Amounts are in the smallest currency unit.

| Key | Content |
|---|---|
| `revolut_attempts` | Each started payment, by Revolut order ID: `token`, `amount`, `currency`, `created_at`, `closed` and `sandbox`. `closed` is `true` when the attempt can no longer pay the order, for example because it was cancelled, failed or fully refunded at Revolut. The shop asks Revolut only about attempts of the environment it uses now |
| `revolut_payment` | The confirmed payment: `order_id`, `amount`, `currency` and `sandbox` (`true` for pretend money) |

The package protects both keys: if an order is saved with an older copy of `data`, attempts and the confirmed payment are kept.

## Routes

| Method and path | Name | Purpose |
|---|---|---|
| `GET payment/revolut/pay/{order}` | `revolut.pay` | Payment page. `{order}` is the order UUID |
| `POST payment/revolut/pay/{order}/attempt` | `revolut.attempt` | Starts a payment when the button is clicked. At most 20 requests a minute from one visitor |
| `GET payment/revolut/success` | `revolut.return.success` | Return after a payment. Both return pages together: at most 30 requests a minute from one visitor |
| `GET payment/revolut/failure` | `revolut.return.failure` | Return after a failed or cancelled payment |
| `POST payment/revolut/webhook` | `revolut.webhook` | Receives the webhooks from Revolut |

Answers of the webhook:

| Answer | Meaning |
|---|---|
| `204` | Received. Nothing more to send |
| `400` | Wrong signature, or the webhook is too old |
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
| `sandbox` | `REVOLUT_SANDBOX` | Sandbox or production |
| `secret_key`, `public_key`, `webhook_secret` | `REVOLUT_SECRET_KEY`, `REVOLUT_PUBLIC_KEY`, `REVOLUT_WEBHOOK_SECRET` | The two keys and the webhook secret. Keep them in `.env` |
| `webhook_url` | `REVOLUT_WEBHOOK_URL` | Empty means `APP_URL` with `/payment/revolut/webhook` |
| `api_version` | `REVOLUT_API_VERSION` | Version of the Merchant API |
| `timeout` | `REVOLUT_TIMEOUT` | Seconds to wait for Revolut |
| `supported_currencies` | the [11 currencies](../README.md#what-you-get) | Orders in other currencies cannot use Revolut Pay |
| `pending_expiry` | `PT30M` | An unfinished payment expires at Revolut after this time. The next click starts a new one. Allowed: `PT1M` (1 minute) to `PT720H` (30 days). See [Shorten the time to pay](../README.md#optional-shorten-the-time-to-pay) |
| `reconcile_hours` | `336` | How far back the shop looks for missed payments: 14 days |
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
  Tests:    358 passed (1525 assertions)
```

These tests need no Revolut account, no keys and no internet. They use invented answers from Revolut. They do not replace the [sandbox tests](SANDBOX.md#part-c-run-the-tests).
