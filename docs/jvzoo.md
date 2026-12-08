# JVZoo products

## Products

| Product ID | Gives |
| --- | --- |
| 466053 | The app (FE) |
| 466059 | FE + Reseller |
| 467205 | FE + Reseller + the white label tool (the White-Label Enterprise License), 30 Proven Affiliate Offers, New Feature Request Privilege, VIP Campaign Activation Session, Campaign Blueprint Vault |
| 467187, 467189 | Reseller |
| 467211 | DFY Agency Accelerator |

The list is in `config/billing.php`. The upgrade pages are in `resources/js/pages/upgrades/`.
467205 switches on the white label tool itself. *Licenses for everyone → Remove from everyone* in **Admin → Users** removes
it from these buyers too.

## IPN

In JVZoo, set each product's **JVZIPN URL** to:

```
https://YOUR-APP-DOMAIN/webhooks/jvzoo
```

Use the app's own domain, never a customer's white-label domain. The secret key in your JVZoo account
must match `JVZOO_SECRET` on the server.

A sale creates the account (or adds to an existing one). A welcome email with the password and login
link is sent to new accounts only. **A refund (`RFND`) deletes the whole account**, whichever product
was refunded.

## Email (Resend)

```env
MAIL_MAILER=resend
RESEND_API_KEY=your-key
MAIL_FROM_ADDRESS=hello@your-verified-domain.com
```

The domain of the from address must be verified in Resend. A failed welcome email is logged as
`[JVZoo] Welcome email failed`; the sale still goes through.

## Switching from the old products (once, after deploying)

```bash
php artisan config:cache
php artisan billing:reset-to-fe          # shows what would change, changes nothing
php artisan billing:reset-to-fe --force  # applies it
```

It removes old product IDs, then sets every account to FE plus whatever it bought from the products
above. Platform admins are not touched. White label and AI Calling switches are kept.

Do not run plain `php artisan db:seed` in production: it creates demo accounts.
