# Deploying Bookcat to Laravel Cloud (Day 10)

Two Cloud applications from this one repository:

| App | Folder | What it is |
|---|---|---|
| bookcat-api | `backend` | Laravel: the API, the `/business` console, Stripe webhook, scheduler, queues |
| bookcat-web | `frontend/apps/consumer` | Next.js: the public site buyers use |

The website talks only to its own address. It forwards `/api/*` to the API (see `next.config.ts`), so buyers never talk to the API directly and the cart cookie stays first-party.

Button names in the Cloud dashboard change now and then. If something below does not match what you see, stop and ask rather than guess.

Never paste a key or secret into chat, a commit, or a screenshot. Type secrets straight into the Cloud dashboard.

---

## Part 1. On your computer, before touching Cloud

1. Install the three packages the live setup needs (managed queues, Postmark email):

   ```powershell
   cd C:\Users\User\bookcat\backend
   composer update laravel/framework
   composer require aws/aws-sdk-php symfony/postmark-mailer symfony/http-client
   php artisan test
   ```

   Managed queues need Laravel 13.19 or newer. All tests must still pass.

2. Check that no known password ships to the live site. This must print nothing:

   ```powershell
   Select-String -Path database\migrations\*,database\seeders\* -Pattern "Dev Super"
   ```

   If it prints a line inside a **migration**, stop and tell me. A seeder is fine, because we only run `PermissionSeeder` live.

3. Commit and push everything (the packages change `composer.json` and `composer.lock`).

---

## Part 2. Create the API app

What actually worked for us (the dashboard form only offers the repository root, and only reads the `main` branch):

1. Merge `development` into `main` on GitHub once, so Cloud can recognise `backend` as a Laravel app.
2. Install the Cloud command-line tool: `npm install -g @laravel/cloud-cli`, then `cloud auth`.
3. From the repo folder run `cloud application:create --root-directory=backend`. Name it, pick the repository, and choose region **US East (N. Virginia)**. Serverless Postgres is only offered there. Canada (Central) only has MySQL, and Bookcat is built and tested on Postgres.
4. In the environment's Settings, set **Git branch** to `development`.
5. Deploy commands (Settings page, "Deploy commands"):

   ```
   php artisan migrate --force
   php artisan db:seed --class=PermissionSeeder --force
   ```

### Attach the services (on the environment's canvas)

- **Database**: Serverless Postgres **17** in US East. Turn off scale to zero.
- **Cache**: Laravel Valkey. This holds the seat reservations. Turn off scale to zero.
- **Managed queue**: standard, default size, with `--tries` 3 and `--backoff` 30. Cloud sets `QUEUE_CONNECTION=cloud` itself.
- **Scheduler**: switch it on. It runs `checkout:housekeeping` every minute and `checkout:reconcile` every two.
- **App compute**: turn off sleeping/hibernation. Payment confirmations from Stripe must never hit a sleeping app.

### Environment variables (API app)

Cloud fills in the database, cache and queue variables itself once the services are attached. After the first deploy, open the variables page and look at what was injected. You should see `DB_*` and `REDIS_*` (or `REDIS_URL`) entries. If the names look different, tell me the **names only**.

Add these yourself:

| Name | Value |
|---|---|
| `APP_NAME` | `Bookcat` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false`. Never `true` on the live site |
| `APP_KEY` | Cloud usually creates this. If not: run `php artisan key:generate --show` on your computer and paste the result |
| `APP_URL` | the API app's address (`https://....laravel.cloud`) |
| `FRONTEND_URL` | the website's address (set after Part 3) |
| `CORS_ALLOWED_ORIGINS` | same as `FRONTEND_URL` |
| `LOG_LEVEL` | `info` |
| `CACHE_STORE` | `redis` |
| `SESSION_DRIVER` | already set to `redis` by Cloud, leave it |
| `SESSION_SECURE_COOKIE` | `true` |
| `BROADCAST_CONNECTION` | `null` (live seat updates come on Day 11) |
| `MAIL_MAILER` | `log` until Day 11, then `postmark` |
| `POSTMARK_API_KEY` | from Postmark, server API token (a secret) |
| `MAIL_FROM_ADDRESS` | a sender you confirmed in Postmark |
| `MAIL_FROM_NAME` | `Bookcat` |
| `PAYMENTS_DRIVER` | `stripe` |
| `STRIPE_SECRET` | your Stripe **sandbox** secret key (a secret) |
| `STRIPE_WEBHOOK_SECRET` | from Part 4 (a secret) |

Use the Stripe sandbox key until Day 14. Real money only moves after the live test.

### Postmark (before the first real email)

1. Create a server, then copy its API token into `POSTMARK_API_KEY`.
2. Add a **Sender Signature** for the address you will send from and click the confirmation link they email you.
3. New Postmark accounts start limited until Postmark approves them. In that state you can only email addresses on the same domain as your sender. Request approval early. While waiting, test with a sender and a recipient on the same domain.
4. Before real customers: buy a domain, verify it in Postmark (they give you DNS records to add), and switch `MAIL_FROM_ADDRESS` to an address on it.

---

## Part 3. Create the website app

1. New application, same repository and branch. When it asks for the folder, choose the Next.js one: `frontend/apps/consumer`. If the list only shows `frontend`, tell me.
2. Variables (set them **before** the first build, because the `NEXT_PUBLIC_` ones are baked in when it builds):

   | Name | Value |
   |---|---|
   | `API_ORIGIN` | the API app's address, with `https://` and no slash at the end |
   | `NEXT_PUBLIC_STRIPE_PUBLISHABLE_KEY` | your Stripe sandbox publishable key (this one is meant to be public) |

   Do not set the `NEXT_PUBLIC_REVERB_*` ones yet.
3. Turn off sleeping for this app too, then deploy.
4. Copy the website's address back into the API app's `FRONTEND_URL` and `CORS_ALLOWED_ORIGINS`, then redeploy the API app.

---

## Part 4. Stripe webhook (sandbox)

1. In the Stripe sandbox dashboard: Developers, Webhooks, add an endpoint.
2. URL: `https://<your API address>/api/v1/webhooks/stripe`
3. Events: only `payment_intent.succeeded`.
4. Copy the signing secret it shows (`whsec_...`) straight into `STRIPE_WEBHOOK_SECRET` on the API app, then redeploy.

This is a different secret from the one your local `stripe listen` uses. Keep them apart.

---

## Part 5. Create the first admin

Laravel Cloud's Commands tab cannot show a hidden password prompt, so the password is passed once through a temporary setting. Do these in order and do not skip the clean-up.

1. Set the temporary password. This asks for it without showing it and sends it straight to Cloud:

   ```powershell
   cd C:\Users\User\bookcat
   $s = Read-Host "Admin password (12+ characters)" -AsSecureString
   $p = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))
   $p | cloud environment:variables production --action=set --key=BOOKCAT_ADMIN_PASSWORD --value-stdin
   ```

2. Redeploy the environment (a setting only applies after a deploy).
3. In the Commands tab run:

   ```
   php artisan bookcat:create-admin you@example.com --name="Your Name" --password-from-config
   ```

4. **Delete the temporary setting.** Run `cloud environment:variables production` and choose the delete action for `BOOKCAT_ADMIN_PASSWORD`, or remove it from the environment's variables page. Then redeploy again.
5. Log in at `https://<your API address>/business`. The console may ask you to set up an authenticator app (two-step sign-in) the first time.

On your own computer you can still run `php artisan bookcat:create-admin you@example.com --name="Your Name"` and type the password at the hidden prompt.

---

## Part 6. Check it works

- [ ] `https://<API address>/up` shows a green page.
- [ ] `https://<API address>/business` loads over https and you can log in.
- [ ] The website's home page loads (it will say there are no upcoming events: the live database is empty).
- [ ] Add a Tax rate for your venue's province in the console.
- [ ] Queues dashboard and Logs show no errors.

The live database starts empty. In Day 13 we create an organizer, venue, floor plan and a test event there for the full run-through.

## Known soft spots (handled later)

- Day 11: live seat updates (Reverb), the final email checks.
- Day 12: per-address rate limits can be faked through the forwarded address header, because every proxy is trusted. Per-cart and per-email limits still hold. Also: jobs on managed queues can be delivered more than once, so we check that a repeated email or refund notice is harmless.
- If seat reservations are lost when the cache restarts, buyers can lose their hold. A payment already in flight is still safe: the webhook sells the seat if it is free, or refunds the buyer if it is not.
