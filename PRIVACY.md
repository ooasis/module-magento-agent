# Privacy Policy — UCP Agent for Magento

**Effective date:** August 31, 2026
**Developer:** ooasis (independent developer, "we", "us")
**Applies to:** the "UCP Agent" extension for Magento Open Source / Adobe
Commerce (`ooasis-ucp-php-sdk/module-magento-agent`), distributed via the
Adobe Commerce Marketplace, Packagist, and GitHub.

## The short version

This extension is entirely self-hosted. **We do not collect, receive, store,
or sell any data from you, your store, or your customers.** There is no
telemetry, no analytics, no license "phone home", no account with us, and no
server of ours involved in the extension's operation. All data the extension
processes stays in your Magento installation and moves only where you, the
merchant, configure it to move.

## Data the extension processes on your server

When an AI shopping agent interacts with your store through the extension's
UCP endpoints, the extension stores in **your own Magento database**:

- Checkout session documents: requested items, quantities, prices, discount
  codes, shipping destinations, and buyer contact details supplied by the
  agent (name, email, address, phone).
- Order records: the standard Magento order plus a UCP order entity mirroring
  the session data.
- Idempotency records: hashes of request bodies used to de-duplicate retried
  requests.
- A merchant signing key pair, generated locally and stored encrypted with
  your Magento encryption key.

This data is under your control, on your infrastructure, subject to your own
store's privacy policy. We never see it.

## Data the extension sends to third parties (on your behalf)

The extension makes outbound requests only in these cases:

1. **Stripe** (`api.stripe.com`) — only if you configure Stripe API keys.
   Payment credentials supplied by an agent (e.g. a Google Pay token) and the
   charge amount/currency are sent to Stripe to process the payment, under
   your own Stripe account and Stripe's privacy policy. Payment credentials
   are never persisted by the extension and never echoed back in responses.
2. **Agent platforms** — per the UCP specification, the extension fetches the
   requesting platform's public profile from the URL the platform supplies in
   its request headers, and delivers signed order-status webhooks (containing
   the order entity: items, totals, shipping destination) to the webhook URL
   that platform advertises. These calls happen only in the course of serving
   an agent-initiated checkout at your store. Requests to private or internal
   network addresses are refused.

The extension contacts no other external services. In particular, it sends
nothing to us.

## Data we collect as the developer

None through the extension. If you contact us for support through GitHub
(issues, discussions, pull requests at
https://github.com/ooasis/module-magento-agent), GitHub's privacy policy
applies to that interaction; please do not include customer personal data,
API keys, or order details in public issues.

## Your responsibilities as a merchant

Because agent checkouts create customer records and orders in your store, the
buyer data involved is governed by your store's own privacy policy and your
obligations under applicable law (GDPR, CCPA, etc.). Magento's standard data
lifecycle tools apply to orders the extension creates. Checkout session and
idempotency records live in the `ucp_agent_session` and
`ucp_agent_idempotency` database tables and may be purged at your discretion.

## Changes

Changes to this policy will be committed to this repository; the git history
is the change log. Material changes will be noted in release notes.

## Contact

https://github.com/ooasis/module-magento-agent/issues
