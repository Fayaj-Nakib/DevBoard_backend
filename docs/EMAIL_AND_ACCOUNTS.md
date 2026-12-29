# Email and account security

How DevBoard sends mail, verifies addresses and recovers passwords, and how to operate it.

## Mail: Brevo over HTTPS

Render's free plan blocks outbound SMTP (ports 25, 465 and 587), so mail goes through Brevo's
transactional REST API instead: `POST https://api.brevo.com/v3/smtp/email`. The transport is
`App\Mail\Transport\BrevoTransport` (Laravel mailer `brevo`), and it needs no extra package.

| Variable | Value |
|---|---|
| `MAIL_MAILER` | `brevo` in production, `log` locally |
| `BREVO_API_KEY` | **Secret.** Set it in the Render dashboard only. Never commit it, never put it in the frontend. |
| `MAIL_FROM_ADDRESS` | `no-reply@fayajnakib.com`. Must be on a domain authenticated in Brevo. |
| `MAIL_FROM_NAME` | `DevBoard` |
| `APP_FRONTEND_URL` | `https://devboard.fayajnakib.com`. Links in emails point here. |

**Brevo free plan:** 300 emails per day. Check the current limits in Brevo's own documentation before relying on them.

**What never appears in logs or errors:**
- the API key (it is sent only in the `api-key` header);
- message bodies;
- verification and reset links.

A failed send logs only the HTTP status and Brevo's error code. In production, verification and reset emails are refused if `MAIL_MAILER` is `log` or `array`, because those mailers would write live links to the log. A warning is logged instead.

### One-time Brevo setup

1. Create a Brevo account (free plan) with a project address. Don't use a personal Gmail.
2. Go to **Senders, Domains & Dedicated IPs → Domains** and add `fayajnakib.com`.
3. Brevo generates the DNS records. Add **exactly those records** at the DNS host (Spaceship). They are usually:
   - a Brevo verification TXT record;
   - a DKIM record;
   - a DMARC record, unless one exists (fayajnakib.com already has `_dmarc` with `p=none`, so keep it).

   Then click **Verify** in Brevo.
4. Go to **SMTP & API → API keys** and create a key named `devboard-api`.
5. Copy the key straight into Render (`devboard-api` → Environment → `BREVO_API_KEY`) and keep it nowhere else.
6. Set `MAIL_MAILER=brevo` and redeploy.

Then send a test to an address you control: sign up a test account, or use "Forgot password?".

## Registration

- **Mode:** `REGISTRATION_MODE=open` is the default. `closed` refuses new sign-ups; existing users are unaffected. The frontend reads `GET /api/auth/config`.
- **Limits:**
  - 5 attempts per minute per email and IP;
  - 20 per minute per IP;
  - `REGISTRATIONS_PER_IP_PER_DAY` sign-ups per IP per day (default 10).
- **Bot checks:**
  - a hidden honeypot field;
  - forms completed in under 1.5 s are refused;
  - the Terms checkbox is required.

## Email verification

- A new account can sign in immediately. Creating workspaces, adding members and importing need a verified address (API answers 403 "Your email address is not verified.").
- Links are signed, relative to the API path (safe behind Render's TLS proxy), and expire after `VERIFICATION_EXPIRE_MINUTES` (default 1440). They work signed out and on any device.
- Resending is limited to 3 per 10 minutes and 10 per day per user.
- Accounts that existed before verification shipped were marked verified by migration `2026_12_30_000002`. No account or data was removed.

## Password recovery

- `POST /api/auth/forgot-password` always gives the same answer. The account lookup and the email happen after the response, so the timing is the same for known and unknown addresses.
- Limits: 3 per hour per address and 10 per hour per IP. The broker also refuses a second link within 60 seconds.
- Reset links are random, stored hashed, expire after 60 minutes, and are deleted when used.
- A reset:
  - signs out every session (all API tokens);
  - marks the address verified;
  - sends a "password changed" notice.
- Two-factor sign-in still applies afterwards.
- Changing the password in Settings also sends the notice.

## Abandoned sign-ups

The cleanup is never automatic. Run it by hand:

```bash
php artisan devboard:prune-unverified            # dry run: lists candidates (emails masked)
php artisan devboard:prune-unverified --days=30  # longer grace period
php artisan devboard:prune-unverified --force    # delete the listed accounts
```

An account is removed only if **all** of these are true:
- it was never verified;
- it is older than the grace period (default 14 days, minimum 7);
- no API token was used during the grace period;
- no row in any table that references users points at it (workspaces, memberships, tasks, comments, time logs, …).

The referencing tables are read from the database's foreign keys, so new tables are covered automatically.
