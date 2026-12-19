# Zeffy Payments for WHMCS

A free, open-source payment method that lets nonprofits on [WHMCS](https://www.whmcs.com) collect
payments through [Zeffy](https://www.zeffy.com), the 100% free fundraising and payments platform.
Built and maintained by [Free For Charity](https://freeforcharity.org).

> Not affiliated with or endorsed by Zeffy.

## What it does

Zeffy's public API is read-only, so no module can charge a card through Zeffy. This one works with
that:

1. **Pay with Zeffy button.** Each invoice that uses the Zeffy payment method shows a button that
   opens your organization's own Zeffy page, such as a membership, ticketing or donation form.
2. **Automatic reconciliation.** Once a day on the WHMCS cron, the module reads new Zeffy payments
   with your organization's API key and matches each one to an unpaid Zeffy invoice:
   - by the payer's email (client, contact or user login email), and
   - by amount equal to the invoice balance, oldest invoice first.

   A match is recorded with WHMCS's `AddInvoicePayment`, using the Zeffy payment ID as the
   transaction ID, so a Zeffy payment is never applied twice.

3. **Product links.** Tell the module which Zeffy rate pays which WHMCS product. Invoices for a
   linked product then show that product's Zeffy page, and only a payment for one of its rates can
   pay them (see below).
4. **Run now from the dashboard.** A "Zeffy payments" admin dashboard widget shows the last run
   (what was paid, what would be paid in Report only mode, and what needs review) and has a
   **Run Zeffy reconcile now** button.
5. **Webhooks (optional).** With a webhook set up in Zeffy, an invoice is marked paid within
   moments of the payment instead of at the next daily run. The daily run keeps going as a safety
   net. See [Webhooks](#webhooks).
6. **Nothing guessed.** A payment from an unknown email, an email shared by two clients, or an
   amount that matches no invoice is written to the Gateway Log as "Needs review" for a person to
   handle.

## Install

1. Copy `modules/gateways/zeffy.php`, `modules/gateways/zeffy/`, `modules/gateways/callback/zeffy.php`
   and `includes/hooks/zeffy.php` into your WHMCS root.
2. In **System Settings > Payment Gateways > All Payment Gateways**, activate **Zeffy**.
3. Fill in:
   - **Zeffy form URL**: the public Zeffy page clients pay on.
   - **Zeffy API key**: Zeffy > Settings > Integrations (read-only key). WHMCS stores it encrypted.
     Optional; without it the module only shows the button.
   - **Product links** (optional, recommended when you sell more than one thing on Zeffy).
   - **Campaign IDs** (optional, recommended): limit matching to the Zeffy campaigns that bill
     WHMCS services, so a donation of the same amount never pays an invoice.
   - **Zeffy webhook signing secret** (optional, recommended): see [Webhooks](#webhooks).
   - **Reconciliation mode**: start with **Report only**, check **Billing > Gateway Log**, then
     switch to **Apply**.
4. Untick **Show on Order Form** if you only want existing clients moved to Zeffy.
5. Set each service's payment method to Zeffy, and its billing cycle to match the client's Zeffy
   plan (monthly or yearly), so one Zeffy payment matches one invoice.

Requires WHMCS 8.x or 9.x and PHP 8.1+ with cURL.

## Product links

One link per line: `WHMCS product ID | Zeffy rate | Zeffy page URL`. The rate is the rate's title
as it appears in Zeffy (case and extra spaces are ignored) or its Zeffy rate ID. The URL is optional.

```text
# hosting, monthly and yearly rates on the same Zeffy page
40 | Legacy - Website Hosting and Support Membership (Monthly) | https://www.zeffy.com/en-US/ticketing/legacy-hosting
40 | Legacy - Website Hosting and Support Membership (Yearly)
127 | Legacy - Social Media Management (Monthly) | https://www.zeffy.com/en-US/ticketing/social-media
```

How payments are matched once links exist:

| Zeffy payment                     | Invoice                              | Result                                        |
| --------------------------------- | ------------------------------------ | --------------------------------------------- |
| Rate linked to product 127, $100  | Bills product 127, balance $100      | Paid                                          |
| Rate linked to product 127, $100  | Bills product 40, balance $100       | Needs review: amount matches, product doesn't |
| Rate not linked to anything, $100 | Bills only unlinked products, $100   | Paid (email and amount, as without links)     |
| Rate not linked to anything, $100 | Bills a linked product               | Not paid                                      |
| One checkout, hosting + social    | One invoice billing both, same total | Paid in one payment                           |
| One checkout, hosting + social    | Two invoices, one per product        | Each item pays its own invoice                |

An item applied on its own is recorded with transaction ID `<Zeffy payment ID>:<item ID>`. Refunded
payments are skipped. On the invoice, a client with several linked products sees one button per
Zeffy page; with no links (or no link for that product) they see the default Zeffy form URL.

## Client links and the Zeffy panel

Each WHMCS client can be linked to one Zeffy contact. The link lives in an admin-only client
custom field (default name **Zeffy contact ID**, set in the gateway's "Client field for Zeffy contact ID" setting).

- **Matching.** When a payment's Zeffy contact is linked to a client, the reconciler uses that
  client even if the payer used a different email. If no client is linked, it falls back to the
  email. A contact linked to more than one client is flagged for review.
- **Saving links.** Tick **Save contact links automatically** and every run stores the Zeffy contact ID on a
  client whose email matched exactly one Zeffy payer. It creates the field if it is missing and
  never overwrites a different ID (that is logged as "Needs review"). This works in Report only
  mode too and changes no invoices.
- **Client page panel.** The admin client summary page shows a Zeffy panel: the contact's total
  paid, payment count and last payment date, any recurring plan with its paid-through date, and
  the five latest payments with the WHMCS invoice each one paid (or "not recorded"). When the
  client is not linked, it lists Zeffy contacts with the client's email and a **Link this contact**
  button (needs the Edit Clients Details permission). Results are cached for 10 minutes.

## Webhooks

Zeffy can call your WHMCS the moment a payment is made or changes (events `payment.completed`,
`payment.created`, `payment.updated` and `payment.deleted`; contact events are ignored).

1. In Zeffy, the account Owner opens **Settings > Integrations** and adds a webhook to
   `https://<your WHMCS>/modules/gateways/callback/zeffy.php`, with the payment events.
2. Copy the webhook's signing secret from the same dialog (it starts with `whsec_`) and paste it into
   the gateway's **Zeffy webhook signing secret** setting. Webhooks stay off while it is blank.
3. Make a test payment while the mode is **Report only** and check **Billing > Gateway Log** for a
   "Would apply" line within a minute.

How a delivery is handled:

- **Zeffy's signature is checked first.** Every delivery must carry a `Zeffy-Signature` header
  (`t=<unix seconds>,v1=<hex HMAC-SHA256 of "{t}.{raw body}" keyed with the signing secret>`), as
  [Zeffy documents](https://www.zeffy.com/api/docs). The module checks it against the raw body with a
  constant-time comparison and refuses it (401) if it is missing, wrong, or more than 5 minutes from
  the server's clock, so a captured delivery can't be replayed later. Keep the WHMCS server's clock
  synced (NTP).
- **Only the payment ID is taken from Zeffy's message.** The payment is read again from the Zeffy API
  with your key and goes through the same matching as the daily run, in the same mode (Off, Report
  only or Apply). Even a signed delivery can at most make the module re-check a real payment.
- **Never twice.** A Zeffy payment ID is recorded once (transaction ID check), and webhooks, the cron
  and **Run now** share one database lock. If a run is already going, the endpoint answers 503 so
  Zeffy delivers again.
- **Refunds and disputes** arrive as `payment.updated`. If the payment was already recorded on an
  invoice, it is logged once as "Needs review: refunded in Zeffy after it was recorded in WHMCS",
  with the refunded amount. The module never reverses a WHMCS payment itself.
- **Deleted payments** that were recorded are logged as "Needs review" the same way.
- **Unknown message shape.** If the message carries no payment ID the module recognizes, or Zeffy
  doesn't return the payment by ID, it reconciles the usual look-back window instead, so the invoice
  is still paid right away.
- **Zeffy unreachable.** The endpoint answers 503 so Zeffy retries, and the daily run catches up.

Anyone who has the signing secret can forge deliveries. If it ever leaks, regenerate it in Zeffy
(the old one stops working at once) and paste the new one into WHMCS.

## Tips

- Ask clients to pay on Zeffy with the same email address they use in WHMCS. If they can't, add
  that email as a contact on their WHMCS account.
- Zeffy emails its own receipt, so the WHMCS payment confirmation email is off by default.

## Development

```bash
php tests/php/run.php        # module tests
pnpm install && pnpm test    # project page tests
```

## Project page

The project page (a Next.js static site with the Free For Charity footer) lives in `src/` and
is built from FFC's Footer Only template. See `TEMPLATE_CUSTOMIZATION.md` for how it is
configured.

## License

Apache License 2.0, the same as the rest of this repository. See [LICENSE](LICENSE).
