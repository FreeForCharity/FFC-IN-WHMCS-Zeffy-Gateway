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

3. **Nothing guessed.** A payment from an unknown email, an email shared by two clients, or an
   amount that matches no invoice is written to the Gateway Log as "Needs review" for a person to
   handle.

## Install

1. Copy `modules/gateways/zeffy.php`, `modules/gateways/zeffy/` and `includes/hooks/zeffy.php` into
   your WHMCS root.
2. In **System Settings > Payment Gateways > All Payment Gateways**, activate **Zeffy**.
3. Fill in:
   - **Zeffy form URL**: the public Zeffy page clients pay on.
   - **Zeffy API key**: Zeffy > Settings > Integrations (read-only key). Optional; without it the
     module only shows the button.
   - **Campaign IDs** (optional): limit matching to specific Zeffy campaigns.
   - **Reconciliation mode**: start with **Report only**, check **Billing > Gateway Log**, then
     switch to **Apply**.
4. Untick **Show on Order Form** if you only want existing clients moved to Zeffy.
5. Set each service's payment method to Zeffy, and its billing cycle to match the client's Zeffy
   plan (monthly or yearly), so one Zeffy payment matches one invoice.

Requires WHMCS 8.x or 9.x and PHP 8.1+ with cURL.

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
