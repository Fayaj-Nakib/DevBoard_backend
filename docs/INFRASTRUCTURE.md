# DevBoard production infrastructure

Last verified: 2026-12-29 (fresh 2027 environment). No secret values belong in this file.

## Overview

```
Browser ──HTTPS──► Vercel (Next.js frontend)
                     devboard.fayajnakib.com            (primary)
                     dev-board-frontend.vercel.app      (kept during transition)
          ──HTTPS──► Render web service "devboard-api"  (Laravel 13, Docker, Singapore)
                     https://devboard-api-ay98.onrender.com/api
                          │ TLS (sslmode=require)
                          ▼
                     Neon PostgreSQL 17, project "devboard-2027" (AWS ap-southeast-1)
```

## Services, URLs and ownership

| Layer | Provider / plan | Name / ID | URL | Account |
|---|---|---|---|---|
| Frontend | Vercel Hobby | project `dev-board-frontend` (`prj_fUaRMmVjzyybCa9oudf4tqRgAdrb`) | https://devboard.fayajnakib.com, https://dev-board-frontend.vercel.app | Owner's personal Vercel account (no team) |
| API | Render Free, Docker, region `singapore` | service `devboard-api` (`srv-dcpc55vlot8c73d1itb0`) | https://devboard-api-ay98.onrender.com (health: `/up`) | Owner's Render account, signed in with GitHub; workspace "My Workspace" (`tea-d49p71u3jp1c73e6d5h0`) |
| Database | Neon Free | project `devboard-2027`, database `neondb`, Postgres 17, `aws-ap-southeast-1`, direct (unpooled) endpoint | — | Owner's Neon account |
| DNS | Spaceship (registrar + DNS, `launch1/2.spaceship.net`) | zone `fayajnakib.com` | — | Owner's Spaceship account |
| Code / CI | GitHub, GitHub Actions | `Fayaj-Nakib/DevBoard_backend`, `Fayaj-Nakib/DevBoard_Frontend` (public) | — | GitHub `Fayaj-Nakib` |

**Legacy (inaccessible, do not use):** Render service `DevBoard_backend`, ID
`srv-d7fbh74vikkc73ato7s0`, formerly https://devboard-backend-50cx.onrender.com.
- On 2026-12-28 the Render API listed it under owner `tea-d49p71u3jp1c73e6d5h0` ("My Workspace").
- It is not shown in the owner's Render dashboard, so it cannot be managed from there.
- On 2026-12-29 its URL stopped responding (requests time out).
- No frontend uses it. It was connected to the previous Neon database, which is also inaccessible.
- It is deliberately left untouched. If it ever reappears in a dashboard: set Auto-Deploy to Off, then Suspend.
  Never suspend or change `devboard-api`, `basha-ledger-synthetic` or `doctor-tracker-api` as part of this.

Other services in the same Render workspace (`basha-ledger-synthetic`, `doctor-tracker-api`)
share the free-tier instance hours.

## Repositories and deployment branches

| Repo | Production branch | CI (GitHub Actions) | Deploys |
|---|---|---|---|
| DevBoard_backend | `main` | "API CI": PHPUnit (Postgres service) + Pint, on push/PR to `main`/`develop` | Render auto-deploys every push to `main` |
| DevBoard_Frontend | `main` | "Web CI": lint + build, on push/PR to `main`/`develop` | Vercel builds every push to `main` (previews for PRs) |

Work on a branch → PR → CI green → merge. Nothing deploys from other branches.

## Environment variables (names only)

### Render `devboard-api`

| Name | Value / source |
|---|---|
| `APP_NAME` | `DevBoard` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | secret: generated for this environment (`base64:` + 32 random bytes). Rotating it invalidates encrypted values (2FA secrets). |
| `APP_URL` | `https://devboard-api-ay98.onrender.com` |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stderr` / `info` (logs in Render → Logs; container disk is ephemeral) |
| `DB_CONNECTION` | `pgsql` |
| `DB_URL` | secret: Neon **direct** connection string (`postgresql://…/neondb?sslmode=require`) |
| `DB_SSLMODE` | `require` |
| `QUEUE_CONNECTION` | `sync` (no worker on the free tier; imports run inside the request) |
| `CACHE_STORE` / `SESSION_DRIVER` | `file` / `file` |
| `BROADCAST_CONNECTION` | `null` (no realtime; the board polls) |
| `MAIL_MAILER` | `log` (mail is written to the log). To send mail: `smtp` + `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` (secret), `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS` |
| `MAIL_FROM_NAME` | `DevBoard` |
| `FRONTEND_URL` | `https://devboard.fayajnakib.com,https://dev-board-frontend.vercel.app` (CORS allow-list, comma-separated) |
| `CORS_EXTRA_ORIGINS` | `https://devboard.fayajnakib.com` |

Optional, unset: `SANCTUM_EXPIRATION` (default 43200 min = 30 days), `PUSHER_*` / `REVERB_*`.
`render.yaml` mirrors these (secrets are `sync: false`).

### Vercel `dev-board-frontend`

| Name | Targets | Value |
|---|---|---|
| `NEXT_PUBLIC_API_URL` | production, preview, development | `https://devboard-api-ay98.onrender.com/api` |
| `NEXT_PUBLIC_SITE_URL` | production | `https://devboard.fayajnakib.com` |
| `NEXT_PUBLIC_PUSHER_CLUSTER` | production, preview | empty |
| `NEXT_PUBLIC_PUSHER_KEY` | — | unset (realtime disabled) |

`NEXT_PUBLIC_*` values are baked in at build time: after changing one, redeploy.

## Domain and DNS

| Record (Spaceship, zone `fayajnakib.com`) | Type | Value |
|---|---|---|
| `devboard` | CNAME | `d4015dc92aabbb57.vercel-dns-017.com.` |

- Vercel issues and renews the TLS certificate automatically; HTTP redirects to HTTPS (308).
- The apex `fayajnakib.com` is a separate GitHub Pages site; leave its records alone.
- No CAA records exist. If any are added later, include `letsencrypt.org` or Vercel certificates stop renewing.
- `dev-board-frontend.vercel.app` stays active; no redirect to the custom domain is configured.
  To retire it later: Vercel → Domains → set it to redirect to `devboard.fayajnakib.com`, and
  remove it from `FRONTEND_URL` on Render.

## Deployment procedure

**Backend**
1. PR → "API CI" green → merge to `main`.
2. Render builds the Dockerfile. `docker/start.sh` runs `config:cache`, `route:cache`,
   `view:cache`, `migrate --force` under `set -e`, then PHP-FPM + nginx.
3. Render switches traffic only after `/up` returns 200. If a migration or the health
   check fails, the deploy fails and the previous version keeps serving.
4. Verify: `GET /up` → 200; `GET /api/workspaces` without a token → 401; Render → Logs shows `Running migrations…` without errors.

Manual redeploy: Render → `devboard-api` → Manual Deploy (or API `POST /v1/services/{id}/deploys`).

**Frontend**
1. PR → "Web CI" green (Vercel posts a preview URL) → merge to `main`.
2. Vercel builds and promotes to production on both domains.

## Rollback

- **Frontend:** Vercel → Deployments → previous production deployment → "Instant Rollback". Takes seconds and has no data impact.
- **Backend code:** Render → `devboard-api` → Events/Deploys → previous successful deploy → "Rollback".
  Migrations are **not** reversed by a rollback, and the free tier has no shell. Keep
  migrations backward compatible (add columns, don't drop/rename in the same release), so
  the previous code still runs against the newer schema. Undo a bad migration with a new
  forward migration.
- **Data:** see backups below.

## Database migrations

1. Write the migration and run `php artisan test` locally (Postgres) and in CI.
2. Before a risky migration, take a snapshot: Neon → `devboard-2027` → Branches → create a branch from `main` (a copy-on-write copy, free).
   Also download a project JSON export (DevBoard → project Settings → Import / Export → JSON).
3. Merge; the migration runs on Render start-up (step 2 above).
4. Restore if needed: Neon → Restore (point-in-time, limited history window on the free plan) or reset from the snapshot branch.

Never point `DB_URL` at a pooled (`-pooler`) endpoint for migrations. The service uses the direct endpoint.

## Backups and portability

- Neon point-in-time restore (short retention on the free plan).
- Per-project export: JSON/CSV from the UI or `GET /api/workspaces/{ws}/projects/{p}/export?format=json`.
  Re-importing an export is idempotent: tasks match by `external_id`, then `id`, then title hash.
- Recommended: download a JSON export of "Career Recovery 2027" weekly and keep it outside DevBoard.

## Free-tier limitations

| Provider | Limitation | Effect |
|---|---|---|
| Render Free | Spins down after ~15 min idle; first request then takes ~30–60 s | The first page load of the day is slow; the UI waits |
| Render Free | 750 instance hours/month per workspace, shared with the other services | Several always-awake services can exhaust it; then services stop until the next month |
| Render Free | Ephemeral filesystem, no persistent disk, no shell, no cron/worker | **Uploaded attachments are lost on every deploy/restart**; scheduled commands never run (see risks) |
| Neon Free | 0.5 GB storage per project, compute scales to zero when idle (sub-second resume), limited compute hours | Fine for personal use; monitor usage in the Neon console |
| Vercel Hobby | Personal, non-commercial use only | A public/commercial launch needs Vercel Pro |

## Outstanding production risks

1. **Attachments are not durable** (Render ephemeral disk). Avoid relying on uploads until storage moves to S3-compatible object storage (e.g. Cloudflare R2 free tier).
2. **Scheduler not running.** `recurring-tasks:generate`, `automations:check-due-dates` and
   `sanctum:prune-expired` are scheduled in `routes/console.php`, but nothing runs `schedule:run` on Render Free.
   Recurring tasks and due-date automations will not fire. Options: a free external cron hitting a protected endpoint, or a paid Render cron job.
3. **No password reset.** Mail is `log`, and there is no forgot-password flow. Losing the password requires direct database access.
4. **Open registration.** Anyone can create an account. Tenant isolation is enforced and tested, but there is no invite-only mode, email verification or CAPTCHA.
5. **Orphaned attachments.** Attachments are polymorphic (no FK). Deleting a task, project or workspace leaves attachment rows and files behind. Do not run a global cleanup in production; fix in code first.
6. **Legacy Render service:** inaccessible. If it is still running, it auto-deploys from `main`, which is harmless because it has its own database.
7. **Single region, no monitoring.** Consider a free uptime monitor on `/up` and Render notifications for failed deploys.
8. **Cold starts.** The first request after idle can exceed frontend timeouts. The app recovers on retry.
