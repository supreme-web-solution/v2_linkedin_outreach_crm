# White label

An account with white label switched on can run the app under its own name, logo, colour and web
address. Settings are under **White label** in the sidebar (`/reseller/white-label`).

## Who gets it

Off by default. Buying JVZoo product 467205 switches it on; a reseller licence or the older Bundle
does not. A platform admin (who always has it) can also switch it on in **Admin → Users**: tick **White label** under *Licenses*,
or select several rows, choose **White label** and press **Give license** or **Remove license**, or use
**Licenses for everyone** beside *New user* to change every account at once. Switching it off closes the settings page and
stops the account's domain at once; the saved branding is kept.

White label does not grant reseller access: without it the account can invite teammates but cannot
create client accounts.

## How it works

- `ResolveBrand` runs on every request. If the `Host` is a verified customer domain, that brand is applied.
- One brand per account. Its users are the owner, the accounts they created, the people in
  those accounts' workspaces, and people they have invited. Nobody else can sign in on that domain.
- On a platform admin's own brand domain, the admin pages work as usual. On anyone else's domain
  `admin/*` and Horizon are closed and their links are hidden.
- On any brand domain these are closed (404): `api/*`, webhooks, the licence
  signup pages and open registration (invited teammates can still register).
- Emails, password reset links, booking links and team invites use the user's own brand and domain.
  The sending **address** stays yours; the sender **name** and reply-to are the brand's.
- The main domain behaves as before. The extension and all provider webhooks stay on it.

## One-time Cloudflare setup (platform owner)

Placeholders: `socifusion.com` is the zone; `FORGE_SERVER_IP` is the app server.

1. **Move the zone to Cloudflare.** Copy every existing DNS record first (marketing site, mail records).
2. **SSL/TLS mode:** *Full*. Never *Flexible*. Not *Full (strict)*: Cloudflare reaches the server using
   the customer's hostname, which the server's certificate does not cover.
3. **Enable Cloudflare for SaaS** (SSL/TLS → Custom Hostnames). A payment method is required; check
   Cloudflare's current free allowance and per-hostname price.
4. **DNS records in your zone:**

   | Type | Name | Content | Proxy |
   | --- | --- | --- | --- |
   | A | `origin` | `FORGE_SERVER_IP` | Proxied |
   | CNAME | `connect` | `origin.socifusion.com` | Proxied |

5. **Fallback origin:** set `origin.socifusion.com` and wait for **Active**.
6. **Forge:** add `origin.socifusion.com` as an alias of the app site and issue its certificate
   (a Cloudflare Origin certificate also works).
7. **Nginx and port:** customer hostnames need a `default_server`, and a server allows only one per
   port. Choose the case that matches the server.

   **Shared server (another app, such as MapMatic, is already `default_server` on 443).** Leave 443
   alone and give this app port 8443:

   - Forge → this site → Nginx configuration, add inside the existing `server` block:

     ```nginx
     listen 8443 ssl default_server;
     listen [::]:8443 ssl default_server;
     ```

   - Forge → Server → Network: allow port `8443`.
   - `sudo nginx -t && sudo systemctl reload nginx`
   - Cloudflare, in **this zone only** → Rules → Origin Rules → new rule, custom expression below,
     then *Destination port → Rewrite to* `8443`:

     ```text
     (http.host ne "socifusion.com" and not ends_with(http.host, ".socifusion.com"))
     ```

   Cloudflare's documentation does not say that Origin Rules apply to custom hostnames. Connect one
   test domain and confirm it opens this app (not the other one) before offering domains to customers.
   If it opens the other app, host this app on its own server or give it a second IP address.

   **Server with only this app.** Make the app site the only `default_server` on 443 (remove it from
   Forge's catch-all, keeping any backup outside `sites-enabled`). No Origin Rule is needed.

   Forge can rewrite nginx files; after certificate or site changes, re-check with
   `sudo grep -Rn "default_server" /etc/nginx/sites-enabled/`.
8. **API token** (My Profile → API Tokens): permission **Zone → SSL and Certificates → Edit**,
   limited to this zone.
9. **Environment** on Forge, then deploy, migrate and `php artisan config:cache`:

   ```env
   APP_URL=https://app.socifusion.com
   WHITELABEL_CNAME_TARGET=connect.socifusion.com
   WHITELABEL_APP_HOSTS=origin.socifusion.com
   WHITELABEL_RESERVED_DOMAINS=
   CLOUDFLARE_API_TOKEN=your-token
   CLOUDFLARE_ZONE_ID=your-zone-id
   ```

10. The scheduler must be running: `whitelabel:refresh-domains` finishes certificates every 5 minutes.

Until `WHITELABEL_CNAME_TARGET`, the token and the zone ID are all set, owners can save branding but
the domain box says custom domains are not available yet.

**Strict hosts.** In production, once the CNAME target is set, requests for unknown hostnames get a 404
(`/up` excepted). If anything else reaches the app by another name (an old domain, the server's IP, a
Forge preview domain, a webhook registered elsewhere), add it to `WHITELABEL_APP_HOSTS` first, or set
`WHITELABEL_STRICT_HOSTS=false`.

## What a customer does

1. Enter a **subdomain**, for example `app.acme.com`.
2. Create the records the page shows:

   | Type | Name | Value |
   | --- | --- | --- |
   | TXT | `_app-verify.app.acme.com` | the code shown (proves they own it) |
   | CNAME | `app.acme.com` | `connect.socifusion.com` |

   If Cloudflare asks for its own ownership TXT, the page adds it as a third row.
   Customers whose DNS is on Cloudflare should set the CNAME to **DNS only**.
3. Press **Check connection**. Status goes *Waiting for your records → Setting up security → Live*.

If a domain's rightful owner finds it held by another account: `php artisan whitelabel:release app.acme.com`.

## Admin: the domain list

**Admin → Domains** shows every customer domain with its account and status (live, setting up security,
waiting for records, white label off), with *Check now* and *Disconnect*. Hostnames registered in
Cloudflare that no account uses are listed separately and can be deleted there.

## Test locally (no DNS, no Cloudflare)

```bash
php artisan migrate
php artisan whitelabel:local-domain reseller@example.com brand.localhost
php artisan serve
```

Open `http://brand.localhost:8000/login` (Chrome and Edge resolve `*.localhost` themselves). The account
needs white label switched on. Automated tests: `php artisan test tests/Feature/WhiteLabel` (Cloudflare
and DNS are faked).

## Design choices and trade-offs

| Choice | Why | Cost |
| --- | --- | --- |
| Cloudflare for SaaS, not per-domain Forge certificates | No server changes per customer; certificates renew themselves | Paid beyond the free allowance |
| TXT ownership is always required (the reference app also accepts a CNAME already pointing in) | A CNAME does not say which account added it, so another account could claim it | One extra record |
| Cloudflare is called only after ownership is proven | Strangers cannot fill the hostname quota with names they do not own | Certificate starts a step later |
| Subdomains only | A bare domain cannot hold a CNAME at most DNS providers | No `acme.com` on its own |
| One theme colour, applied by overriding CSS variables (including Tailwind's blue scale) | Every existing accent follows it with no per-page work | "Informational" blues change too |

## Not covered by white label

- The **browser extension** keeps its own name and talks to the main domain.
- **Third-party sign-in screens** used to connect social accounts are the provider's.
- Links in messages created by **scheduled or webhook-triggered** work (for example a WhatsApp digest
  from the assistant) can still point at the main domain.
- **Email address** of the sender: per-brand sending domains are not built.
- **Passkeys** are per domain: one created on the main domain does not work on a brand domain.
- An email address has one account across the whole platform.
