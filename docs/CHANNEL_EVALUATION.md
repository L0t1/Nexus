# Channel evaluation: email, SMS and Viber

Status: evaluated December 2026. None of the three is implemented as a
conversation channel. Each needs a paid provider account and a business
decision that the code cannot make on its own, and the product rule is not to
ship an integration that has not been tested against the real provider.

The channel layer (`app/Channels`) is ready for any of them: a new channel is
an `ChannelAdapter` implementation, a webhook processor that turns provider
payloads into `InboundMessage` objects for `ConversationService::ingest`, and
an entry in `ChannelRegistry`. See `docs/DEVELOPER_GUIDE.md` for the steps.

## What is live today

| Channel | Inbound | Outbound | Notes |
|---|---|---|---|
| WhatsApp Cloud API | Yes | Yes | 24-hour window enforced and explained in the inbox |
| Messenger | Yes | Yes | 24-hour window; no Human Agent tag (needs Meta app review) |
| Instagram | Yes | Yes | Same rules as Messenger |
| Telegram bot | Yes | Yes | Pro and Ultimate |
| Website chat widget | Yes | Yes | All plans |
| Hosted order forms | Orders, not chats | n/a | All plans |

## Email

**Feasibility:** good. Two-way email needs an inbound-parsing provider that
receives mail for a domain and posts it to a webhook.

- Mailgun inbound routes sign every webhook with an HMAC, which matches how
  the other webhooks here are verified. Postmark's inbound webhook relies on
  basic auth in the URL, which is weaker. ([Mailtrap comparison](https://mailtrap.io/blog/best-inbound-email-api/))
- Prices for inbound are bundled with outbound plans and the published tiers
  disagree between sources, so they must be checked on the vendors' own
  pricing pages before choosing. ([Nuntly comparison](https://nuntly.com/versus/postmark-vs-mailgun))
- Each merchant would get an address on a platform subdomain (for example
  `shop-name@in.<your-domain>`), or forward their own address to it. That
  needs MX records for the platform's domain, which only the operator can set.

**Recommendation:** implement with Mailgun once the operator has a Mailgun
account and a domain for inbound mail. Threading uses `Message-ID`,
`In-Reply-To` and `References`. Outbound replies go through the same Mailgun
domain so replies come back into the same conversation.

## SMS

**Feasibility:** one-way notifications are realistic; two-way chat is not, for
the main markets.

- Twilio supports alphanumeric sender IDs in Albania with no registration
  noted, at about USD 0.14 per segment, but warns that some Albanian networks
  replace the sender ID and deliver on a best-effort basis.
  ([Twilio Albania guidelines](https://www.twilio.com/en-us/guidelines/al/sms),
  [pricing](https://www.twilio.com/en-us/sms/pricing/al),
  [sender ID support](https://support.twilio.com/hc/en-us/articles/223133767-International-support-for-Alphanumeric-Sender-ID))
- No Twilio-specific Kosovo guidance was found; third-party guides say no
  pre-registration is needed, which is unverified.
  ([Twilio Kosovo guidelines](https://www.twilio.com/en-us/guidelines/xk/sms))
- An alphanumeric sender cannot receive replies, so customers could not answer
  an SMS. Two-way SMS needs a local long number, whose availability was not
  confirmed for either country.

**Recommendation:** if wanted, add SMS as an outbound-only notification option
(order confirmed, dispatched, out for delivery) behind a per-merchant setting,
with the per-message cost shown to the merchant before it is turned on.

## Viber

**Feasibility:** technically straightforward, commercially significant.

- Since 5 February 2024, new Viber bots are created only on commercial terms:
  a maintenance fee of EUR 100 per bot per month (one third-party guide quotes
  EUR 115), plus a per-message charge for messages the bot starts. Messages
  inside a customer-started session are covered by the fee.
  ([Viber bot commercial model](https://help.viber.com/hc/articles/15247629658525-Bot-commercial-model),
  [FAQ](https://help.viber.com/hc/en-us/articles/15383950711197))
- The token is issued only after the commercial terms are signed, so the
  integration cannot be tested without that contract.
- Viber Business Messages (templates through partners) is a separate product;
  transactional messages there need approved templates from 1 July 2026.
  ([SleekFlow guide](https://sleekflow.io/blog/viber-api))

**Recommendation:** offer Viber only as a paid add-on where a merchant
accepts the monthly fee, after one real bot has been set up and tested.
