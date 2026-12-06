# Nexus: user guide

Nexus turns customer chats into orders. Messages from WhatsApp, Instagram, Messenger, Telegram and your website chat arrive in one inbox; from there you create orders, track stock and deliveries, and collect cash on delivery.

1. [Roles](#roles)
2. [Plans](#plans)
3. [Connecting channels](#connecting-channels)
4. [The inbox](#the-inbox)
5. [AI](#ai)
6. [Orders](#orders)
7. [Stock](#stock)
8. [Delivery and cash on delivery](#delivery-and-cash-on-delivery)
9. [Order forms and the website chat](#order-forms-and-the-website-chat)
10. [Analytics](#analytics)
11. [Settings](#settings)

## Roles

- **Admin** (the shop owner): everything, including settings, channels, plans, the team and deleting records.
- **Agent**: works the inbox, contacts and orders.

## Plans

| | Starter | Pro | Ultimate |
| --- | --- | --- | --- |
| Orders per month | 100 | 2,000 | Unlimited |
| Channels | 1 | 5 | Unlimited |
| Team members (with you) | 1 | 5 | 20 |
| AI credits per month | none | 1,000 | 5,000 |

- **Starter:** inbox, orders, contacts, products, returns, tags, reply templates, exports, order forms, website chat, basic analytics.
- **Pro adds:** invoices, coupons, a team with an activity log, a storefront, Telegram, scheduled messages and follow-ups, AI order detection, AI reply drafts, WhatsApp catalog sync, couriers and delivery tracking, cash-on-delivery reconciliation, advanced analytics.
- **Ultimate adds:** AI auto-reply, broadcasts, customer satisfaction surveys, a sales forecast, priority inbox and custom branding.

The Plan page shows your plan, usage and when it renews. Online payment is not available yet; contact us to change plans.

Order and AI limits reset on the first day of each month in your shop's time zone.

## Connecting channels

Open **Channels**:

- **WhatsApp, Instagram, Messenger:** sign in with Meta and pick the account. Nexus uses Meta's official APIs.
- **Telegram:** create a bot with @BotFather and paste its token. The token stays on the server.
- **Website chat:** copy the snippet onto your site and list the web addresses allowed to use it.

WhatsApp, Instagram and Messenger only accept normal replies within 24 hours of the customer's last message. The inbox shows when this window closes, and scheduled messages and follow-ups respect it.

## The inbox

- Conversations update every few seconds. Filter by status (open, pending, closed), by **Mine** or **Unassigned**, and search by name or phone.
- **Assign** a conversation to a team member, and set its status.
- **Tags** belong to the customer: add or remove them under the customer's name in a conversation, and filter the inbox by tag.
- **Notes** are internal: your team sees them, the customer never does.
- Type `/` for saved reply templates. Press Enter to send, Shift+Enter for a new line.
- A failed message shows the reason and a **Retry** button.

## AI

AI uses credits from your plan, and Settings → AI shows what was used.

- **Order detection (Pro and Ultimate):** Nexus reads incoming messages for the customer's name, phone, city, address and the product, and fills the order form for you to check. It also picks up the size or colour and delivery notes, says which details are still missing, and marks answers it was unsure about. An AI order is always a **draft**: a person confirms it.
- **Reply drafts (Pro and Ultimate):** the ✨ button writes a reply into the box. Nothing is sent until you press Send, so you can edit it first.
- **Auto-reply (Ultimate, off by default):** Nexus replies to customers by itself. Turn it on in Settings → AI.

## Orders

Orders come from the inbox, AI drafts, order forms, or **Orders → New**.

| Status | What it means |
| --- | --- |
| Draft | Saved, not yet confirmed. Stock is untouched. |
| Confirmed | Accepted. The items are **reserved** in stock. |
| Dispatched | Handed to the courier. The reserved stock leaves the shelf. |
| In transit / Out for delivery | Courier updates. |
| Delivered | The customer has it. |
| Cancelled | The reservation is released back to stock. |
| Returned | The items go back into stock. |

- **Bulk status:** tick orders in the list to confirm, dispatch, deliver or cancel them together. Each order goes through the same checks as on its own page; any that cannot move (no stock, wrong status) stay as they are and are listed. Returns are done one by one, because each needs a restock choice.
- **Possible duplicate:** an order page warns when the same phone number has other open orders from within three days.

Each order keeps a history of every change and who made it. Order, invoice and return numbers use your shop's date. Invoices (Pro) print from the order page.

## Stock

- Each product, or each variant (size, colour), has its own stock.
- Products can have a **category** (filter the list by it) and a **cost price**, which only your team sees. Both are in the CSV export.
- **Available** = on hand minus reserved. Confirming an order fails if there isn't enough.
- Every change is logged under the product's stock history, and you can restock or adjust by hand with a note.

## Delivery and cash on delivery

- Add your couriers (Pro) and assign them when dispatching.
- When a delivered cash order is paid by the customer, the courier still owes you the money. **Cash on delivery** lists what each courier owes. Record a settlement when they pay you, and those orders are closed.

## Order forms and the website chat

- **Order forms** are public pages (`/f/your-form`) with the products you pick. Customers order without chatting; the order arrives as a draft or confirmed, as you choose.
- The **website chat** puts a chat bubble on your site. Its conversations appear in the inbox like any other channel. Visitors can send photos (JPG, PNG, WebP up to 5 MB; large phone photos are shrunk first). Photos are stored privately: your team sees them in the inbox, and the visitor sees their own.

## Analytics

- Revenue and order counts include orders once they are confirmed, and leave out cancelled and returned ones.
- Days and months follow your shop's time zone.
- Return rate = returned ÷ (delivered + returned).
- **COD collected** is money couriers actually paid you (settlements) in the period; **COD with couriers** is delivered cash orders not yet settled. Revenue is not cash.
- **Delivery costs** are the courier fees of the period's orders. **Returning customers** are customers in the period who had ordered before.
- Advanced analytics (Pro) breaks orders down by channel, status and city.

## Settings

- **Shop:** name, contact details, currency and time zone. The interface is available in English and Albanian.
- **Team (Pro):** invite agents and see what each did.
- **AI:** turn order detection and auto-reply on or off, and see credit use.
