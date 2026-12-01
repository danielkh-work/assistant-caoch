# WordPress / Stripe Subscription Integration — Developer Guide

This is the contract between the WordPress site (subscriptions/registration)
and this dashboard (account provisioning). It covers two endpoints: the
registration call WordPress makes after a successful purchase, and the
Stripe webhook this dashboard listens to directly.

The dashboard team does not have access to the WordPress codebase. Anything
here about how WordPress should behave is a requirement on the WordPress
side, not something already verified against it.

## Quick reference

| | |
|---|---|
| Registration endpoint | `POST https://<dashboard-domain>/api/integrations/wordpress/subscription` |
| Auth header | `X-Integration-Secret: <WORDPRESS_SYNC_SECRET>` (server-to-server only) |
| Stripe identifiers needed | **Your actual setup (WooCommerce Stripe Gateway, no Subscriptions plugin): `external_customer_id` + `external_payment_reference` (`pi_...`) + `plan` — see section 1b.** Native Stripe Subscriptions (if ever used instead): `external_customer_id` + `external_subscription_id` (`sub_...`) — section 1. |
| Dashboard login/redirect URL | `https://<dashboard-domain>/login` (no SSO - redirect here after calling the API, regardless of response) |
| Renewal (existing user) | Call the same endpoint again with the same ids - idempotent, preserves the account and all its data |
| Duplicate/retry safe? | Yes - safe to retry on any 5xx/network failure; **do not** retry-with-modification on a 409 |
| A Postman collection is available at `docs/wordpress-integration.postman_collection.json` (dummy credentials only). |

## 1. Registration API

```
POST /api/integrations/wordpress/subscription
```

Called **from the WordPress server**, never from browser JavaScript.

### Authentication

Header, set server-to-server only:

```
X-Integration-Secret: <shared secret, from WORDPRESS_SYNC_SECRET>
```

**This secret must never reach browser JavaScript, a client-side script, or
any public page.** It is the only thing standing between this endpoint and
the public internet. Store it the same way you'd store a database password.

### Request body (JSON)

| Field | Type | Required | Notes |
|---|---|---|---|
| `email` | string | yes | Must match the Stripe customer's email exactly (case-insensitive) — see Verification below. |
| `name` | string | yes | Used only when creating a brand-new account. |
| `external_customer_id` | string | yes | The Stripe Customer id (`cus_...`). |
| `external_subscription_id` | string | yes | The Stripe Subscription id (`sub_...`). |
| `external_payment_reference` | string | no | e.g. the PaymentIntent or Invoice id, stored for support/reconciliation only. |
| `initial_password` | string | no | See Password Handling below. Min 8 characters. |

### Example request

```http
POST /api/integrations/wordpress/subscription HTTP/1.1
Host: dashboard.example.com
Content-Type: application/json
X-Integration-Secret: a-long-random-shared-secret

{
  "email": "coach@example.com",
  "name": "Jane Coach",
  "external_customer_id": "cus_Qabc123",
  "external_subscription_id": "sub_Qxyz789",
  "external_payment_reference": "pi_3Qxyz789",
  "initial_password": "the-password-the-user-chose-on-wordpress"
}
```

### What this endpoint verifies — not just what it's told

This endpoint does **not** trust any claim about payment/subscription status
in the request body (there isn't one — the body carries identity only). On
every call it:

1. Retrieves the Subscription directly from Stripe by `external_subscription_id`.
2. Confirms that Subscription's own `customer` field equals `external_customer_id`.
3. Retrieves the Customer directly from Stripe and confirms its `email`
   matches the request's `email`.
4. Only then decides eligibility from Stripe's own subscription/invoice
   status — never from anything the request claimed.

A mismatch at any of these steps is rejected (422), not silently ignored.

### Responses

| Status | Meaning |
|---|---|
| 200 | Synced. Body: `{"status":200,"message":"Subscription synced","data":{"user_id":…,"email":…,"status":"approved"\|"pending"}}`. `status: "pending"` means the account was created/found but Stripe did not confirm an active, paid subscription — this is not an error, just not yet eligible. |
| 401 | Missing/invalid `X-Integration-Secret`. |
| 404 | Unknown route (see rate limiting below — this endpoint does not 404 for valid, correctly-authenticated traffic). |
| 422 | Validation failure, subscription/customer mismatch, or email/customer mismatch. |
| 409 | **Conflict — requires manual review.** Either this email is already linked to a *different* Stripe customer id, or this Stripe customer is already linked to a dashboard account that isn't a Head Coach. Nothing is written to the database when this happens. |
| 429 | Rate limited (30 requests/minute from this endpoint). |

### Idempotency

Safe to call more than once for the same `external_subscription_id` —
repeated calls update the same subscription record rather than creating
duplicates, and never create a second user for the same `external_customer_id`
or (once linked) the same email. Retry on network failure or a 5xx freely.

### Password handling

- **Requires HTTPS.** Do not call this endpoint over plain HTTP.
- `initial_password` is used **only** the moment a brand-new dashboard
  account is created. On every other call (an existing user, a renewal) it
  is accepted but silently ignored — an existing user's password is never
  touched by this integration.
- It must be the user's real, plaintext password from the WordPress
  registration form, sent once, immediately, over this HTTPS channel. It is
  hashed immediately on arrival and never logged, stored in plaintext, or
  returned in any response.
- **If your WordPress registration flow cannot supply the plaintext
  password at this exact moment** (e.g. it only has WordPress's own password
  hash by the time it calls this endpoint), **this is an integration
  blocker** — tell us before launch. This dashboard will not and cannot
  accept a WordPress password hash (the hashing algorithms are incompatible
  and can't be verified against each other). The fallback in that case: omit
  `initial_password`; the account is still created, and the user resets
  their password via the dashboard's existing "Forgot Password" flow before
  their first login.
- Keeping a changed WordPress password in sync with the dashboard going
  forward (after initial registration) is **not implemented** — out of
  scope for this phase, pending a future, separate requirement.

### Role

Every new account is created as **Head Coach**. The request body has no
`role` field, and if one is sent, it is ignored — this cannot be influenced
by WordPress. If a Stripe customer is later found linked to a dashboard
account whose role is *not* Head Coach, that's a 409 conflict, not a change.

## 1b. Registration API — PaymentIntent mode (your actual setup)

**This is the mode you need.** Section 1 above assumes Stripe *Subscriptions*
(a `sub_...` id, recurring billing, Stripe-tracked period dates). Your site
uses **WooCommerce Stripe Gateway with simple/virtual products and no
WooCommerce Subscriptions plugin** — Stripe never creates a Subscription for
these orders, only a one-time **PaymentIntent** (`pi_...`) per purchase. The
same endpoint, same URL, same auth header - just a different request shape,
auto-detected by which id you send.

### What's different from section 1

| | Subscription mode | PaymentIntent mode (yours) |
|---|---|---|
| Send | `external_subscription_id` | `external_payment_reference` (the PaymentIntent id, `pi_...`) + `plan` |
| Stripe tells us the access period | Yes (`current_period_end`) | **No** — Stripe has no concept of "this purchase grants 30 days." Only WooCommerce knows that (which product was bought). |
| How the dashboard decides the duration | From Stripe | From your `plan` value, looked up in **our own** configured mapping — never a number or date you send us directly |

### Request body (JSON)

| Field | Type | Required | Notes |
|---|---|---|---|
| `email` | string | yes | Cross-checked against Stripe — see Verification below. |
| `name` | string | yes | Used only when creating a brand-new account. |
| `external_customer_id` | string | yes | The Stripe Customer id, if your checkout creates one. If your flow truly never creates a Stripe Customer (guest checkout), still send whatever value you use internally to identify this buyer — see the identity fallback below. |
| `external_subscription_id` | — | **omit entirely** | Leave this field out (or send it as `null`) to select PaymentIntent mode. |
| `external_payment_reference` | string | **yes** | The Stripe **PaymentIntent id** (`pi_...`), not the Charge id. If WooCommerce Stripe Gateway only exposes a Charge id (`ch_...`) on the order, retrieve that Charge from Stripe first and send its `.payment_intent` field instead. |
| `plan` | string | **yes** | Currently configured: `monthly_starter`, `monthly_pro`, `monthly_elite`, `annual_starter`, `annual_pro`, `annual_elite`. Anything else is rejected (422) — see Plan configuration below. |
| `initial_password` | string | no | Same rules as section 1. |

### Example request

```http
POST /api/integrations/wordpress/subscription HTTP/1.1
Host: dashboard.example.com
Content-Type: application/json
X-Integration-Secret: a-long-random-shared-secret

{
  "email": "coach@example.com",
  "name": "Jane Coach",
  "external_customer_id": "cus_Qabc123",
  "external_payment_reference": "pi_3Qxyz789",
  "plan": "monthly_pro",
  "initial_password": "the-password-the-user-chose-on-wordpress"
}
```

A **renewal** (the customer buys the same product again next month/year) is
the exact same call shape, with a **new** `external_payment_reference` (every
purchase gets its own PaymentIntent) and the same `external_customer_id`/
`email`. It extends the existing account's access — it does not create a
second account, and never touches the password or role of an account that
already exists.

### Plan configuration

The dashboard — not WordPress — decides both how many days a plan grants
**and what it must cost**, from its own config, keyed by the `plan` string
you send. **Sending `plan: "monthly_pro"` does not by itself grant 30 days of
anything** — the actual Stripe-verified payment amount and currency must
also match what that plan is configured to cost, in both directions (a
cheaper payment can't activate a pricier/longer plan, and an overpayment
can't be claimed as a cheaper one either). Six plans are configured, matching
your real WooCommerce product prices:

| `plan` value | Grants | Price |
|---|---|---|
| `monthly_starter` | 30 days | $129.00 CAD |
| `monthly_pro` | 30 days | $225.00 CAD |
| `monthly_elite` | 30 days | $499.00 CAD |
| `annual_starter` | 365 days | $1,548.00 CAD |
| `annual_pro` | 365 days | $2,700.00 CAD |
| `annual_elite` | 365 days | $5,988.00 CAD |
| anything else (e.g. a "Popular" tier) | — | **422 — rejected.** Tell us the real duration *and* price before sending this value; we will not guess either one. |

Currency is **CAD**, confirmed (not assumed) by cross-checking two of these
exact prices against real historical charges already on this Stripe account.
If a seventh plan is ever added, tell us its name, duration, and exact price
— a plan listed with a duration but no confirmed price is treated exactly
like an unlisted one (422), never allowed through unchecked.

### What this endpoint verifies for PaymentIntent mode

1. Retrieves the PaymentIntent directly from Stripe by `external_payment_reference`.
2. Confirms its `status` is `succeeded` before granting any access (an
   incomplete/failed payment still creates the account, pending — see
   section 1's eligibility behavior — it just doesn't approve it).
3. **Confirms the verified amount and currency exactly match the claimed
   plan's configured price.** This is what stops a cheaper payment from
   activating a pricier or longer-duration plan just by naming it in the
   request — the `plan` string only selects *which* configured price to
   check against, it never grants anything on its own.
4. If the PaymentIntent has a Stripe Customer attached, confirms it matches
   `external_customer_id`, then retrieves that Customer and confirms its
   email matches yours.
5. **If no Stripe Customer is attached at all** (true guest checkout), falls
   back to the PaymentIntent's own `receipt_email` (or the charge's billing
   details email) for the identity check instead. If neither a Customer nor
   any email signal is available, the request is rejected (422) — we will
   not provision an account we can't independently verify in some way.

### Duplicate payments / idempotency

Safe to call more than once for the same `external_payment_reference` —
replays are detected and ignored; the renewal is only ever applied once,
even if your server retries the call or Stripe redelivers the matching
webhook. A **different** `external_payment_reference` (a genuine new
purchase) always extends access further, never resets it.

### Refunds

If a payment is **fully** refunded in Stripe, the access that *specific*
payment granted is revoked automatically via our Stripe webhook — no action
needed from WordPress. A **partial** refund does not automatically change
access (we don't assume a partial credit means "cancel this" — that's a
business decision nobody has confirmed yet); it's logged for manual review
instead. Other payments on the same account (e.g. a prior month
already paid for) are not affected.

## 2. Stripe Webhook

```
POST /api/integrations/stripe/webhook
```

### Authentication

None of ours — authenticated entirely by Stripe's own `Stripe-Signature`
header, verified against `STRIPE_WEBHOOK_SECRET`. This is a different trust
channel from the registration API's shared secret; do not call this endpoint
from WordPress.

### Configuring it in the Stripe Dashboard

1. Stripe Dashboard → Developers → Webhooks → **Add endpoint**.
2. URL: `https://<this-api-domain>/api/integrations/stripe/webhook`
3. Events to send - at minimum:
   - `customer.subscription.created`
   - `customer.subscription.updated`
   - `customer.subscription.deleted`
   - `invoice.payment_succeeded`
   - `invoice.paid` (fires alongside `invoice.payment_succeeded` for a paid
     subscription invoice on this account's API version - both are handled
     identically)
   - `invoice.payment_failed`
   - `checkout.session.completed` - **confirmed missing** from the live
     staging endpoint as of Phase 6 (it currently sends the six events
     above, not this one). Harmless today, since the registration API does
     its own independent Stripe verification regardless of any webhook - but
     add it in the Stripe Dashboard if WordPress ever initiates subscriptions
     via a Checkout Session, so that path gets the same early webhook-side
     sync the others do.
   - **For your actual setup (PaymentIntent mode, section 1b), add these
     three as well** - the six above are all Subscription/Invoice events,
     which never fire for a plain WooCommerce Stripe Gateway purchase:
     - `payment_intent.succeeded` - reconciliation only (see section 1b -
       a bare PaymentIntent carries no plan key, so this can confirm a
       payment happened but can never grant access on its own; the
       registration API call is still what actually provisions the account).
     - `payment_intent.payment_failed` - logged, no account action.
     - `charge.refunded` - **this one does act**: revokes the specific
       payment's granted access automatically (see Refunds, section 1b).
4. Copy the endpoint's **Signing secret** (`whsec_...`) into this app's
   `STRIPE_WEBHOOK_SECRET` environment variable.

### Behavior

- Every event is independently re-fetched from Stripe before anything is
  applied — the webhook payload itself is only used to find *which*
  subscription to look up, not trusted for its field values.
- Each Stripe event id is processed at most once (persistent idempotency
  ledger), safe against Stripe's normal redelivery/retry behavior.
- Each subscription's `stripe_event_created_at` is tracked; an event that
  describes an earlier state than what's already recorded is acknowledged
  but ignored — it cannot overwrite a newer state.
- Unrecognized event types are acknowledged (200) and ignored, not an error.

### Registration vs. webhook ordering

**Either can arrive first — both are handled.**

- If the registration API call arrives first: it already does its own
  independent Stripe verification (see §1), so the account is created/
  approved correctly without waiting for a webhook.
- If a webhook arrives first (e.g. a `checkout.session.completed` fires
  before WordPress's own server calls our registration API): the
  subscription's real state is recorded with no user attached yet. When
  the registration API call arrives afterward, it finds that record by
  `external_subscription_id` and links it to the (possibly brand-new)
  user. No duplicate subscription rows are created either way.

## 3. What this dashboard does and does not verify for you

- It never trusts a client-supplied subscription/payment status string —
  only Stripe's own API responses, fetched independently, decide eligibility.
- It does not call Stripe on every dashboard page load — eligibility is
  decided from the local, webhook-synced database, which is the
  recommended architecture for this integration (see the implementation
  report's §8 for the current status of where/whether that's enforced yet).
- It will reject (409, not silently merge) an email that's already claimed
  by a different Stripe customer, and a Stripe customer already linked to
  an account that isn't a Head Coach. Both require manual follow-up on our
  side — if you see these in testing, that's working as intended, not a bug
  to work around on the WordPress side.

## 4. Subscription access enforcement (Phase 4)

Separate from the registration/webhook sync above: whether an *already
dashboard-logged-in* user keeps protected access is decided locally, by
`SubscriptionEligibilityService`, from the subscription rows this sync keeps
up to date - never by calling Stripe again per request.

- A Head Coach's subordinate accounts (Assistant Coach/QB/Performance Coach)
  inherit the Head Coach's eligibility.
- A Super Admin can set a manual `subscription_access_override` on a Head
  Coach's account (inherited by their subordinates), bypassing this check
  only - never authentication, approval, suspension, or role permissions.
- A configurable `subscription_grace_period_days` setting extends access for
  that many days past the last verified paid period's end. It is anchored to
  the subscription's own paid-through date, not to when a webhook happens to
  arrive, so retried or failed-renewal webhooks cannot extend it.
- This entire check is gated behind a `subscription_enforcement_enabled`
  system setting, **off by default**. See the Phase 4 implementation report's
  rollout section for why, and what to do before turning it on.
- Nothing above changes the registration API or webhook contract documented
  above - WordPress does not need to send or know about any of this.

## 5. WordPress developer's responsibilities, summarized

1. Create the Stripe Customer and Subscription (or Checkout Session) on
   your own server — this guide does not cover that half.
2. Call `POST /api/integrations/wordpress/subscription` **from your
   server**, with the shared secret, after the purchase — not before
   payment is attempted, though this dashboard will still independently
   confirm eligibility either way.
3. Keep `X-Integration-Secret` out of anything that reaches the browser.
4. If you can securely forward the user's plaintext registration password
   at that exact moment, do so via `initial_password`; if you can't, tell
   us — it's a blocker to resolve before launch, not something to guess
   around.
5. After calling the registration API (regardless of its exact response —
   `pending` is not an error), redirect the user to the dashboard's login
   page (`/login` on the dashboard frontend) so they can sign in with the
   email/password they just set. This integration does not implement
   automatic login/SSO.
6. Retry on 5xx/network failure; do not retry-with-modification on a 409 —
   that status means a human needs to look at it.
