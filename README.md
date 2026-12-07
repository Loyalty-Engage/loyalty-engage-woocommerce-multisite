# Loyalty Engage for WooCommerce Multisite

Version 0.4.9 is published through the normal multisite release channel so the
WordPress updater can offer it to multisite installations. Its repository, plugin
directory and update channel remain separate from the single-site edition.
See [MULTISITE-DEVELOPMENT.md](MULTISITE-DEVELOPMENT.md) for tested flows and the
remaining production-rollout checks. Normal release status does not replace
merchant-specific staging validation or a database backup.

## Individual reward badges (0.4.9)

**Network Admin > Loyalty Engage > Teksten en weergave > Badge per beloning (SKU)**
sets a label per Loyalty Engage product, centrally across all shops. Use one
`SKU|label` rule per line, for example `OLIVE-1|Olijfolie` and
`BOSSEM-1|Overnachting`. Use the exact SKU from Loyalty Engage; comparison is
case-sensitive. Empty/invalid rules are ignored; the last nonempty rule for a SKU
wins. Removing a rule restores the existing global product-type badge.

The public product response includes a `storefront.badgeLabel` for configured
products, even without a WooCommerce product match. The plugin's loyalty-page
renderer escapes and displays this text instead of the global type label. No
customer-injected JavaScript or custom CSS is needed. Rules are applied after
catalog caching, so they do not depend on refreshing the upstream product cache.
Prices, redemption rules, personalization and product titles are unchanged.

## Physical reward notifications (0.4.9)

Physical rewards still use the standard WooCommerce flow: reserve/add the reward,
finish checkout, then confirm the purchase through Loyalty Engage at the configured
purchase statuses. Confirmation no longer depends on the general Purchase-event
export toggle. No new automatic checkout, partner-system order or payment method
is introduced.

- **Network Admin > Loyalty Engage > Beloningsmails** enables additional notification
  emails and configures one required default recipient. This is off by default.
- **WooCommerce product > Product data > General > Loyalty Engage partner e-mail**
  configures the partner for that reward. Variations can override the address;
  an empty variation address inherits the parent's address. Products remain shop-local.
- Checkout snapshots the partner address on the loyalty order item, including an
  intentionally empty address. Existing orders without a snapshot fall back to the
  current product configuration.
- Extra emails require both a WooCommerce paid status and a matching redemption
  record with `purchased` status for that order in that shop. Cart additions,
  failed/pending reservations, cancelled orders and ordinary products do not qualify.
- The default recipient receives all confirmed physical rewards from the order.
  Partners receive separate messages containing only their own reward items, plus
  order reference, customer name/email and delivery address (billing address as
  fallback). Unrelated products, payment details, totals and order-access keys are
  not included. Configure only partners authorized to fulfill these rewards.
- Successful mailer acceptance is recorded per recipient and order item, with an
  order lock against concurrent delivery. WordPress mail acceptance is not proof
  of inbox delivery; verify the site's SMTP/transactional email setup separately.
- Failed sends are logged and leave an order note. Later relevant status changes,
  or **Order actions > Loyalty Engage: verstuur ontbrekende beloningsmails**, retry
  only missing sends. This action does not retry failed Loyalty Engage purchases.
- No default address means no extra messages, even if a product partner is set.
  Native WooCommerce/multivendor notifications remain unchanged and may already
  notify partners; check for overlapping flows before enabling the extra mail.

These are fulfillment notifications, not a direct API order to the partner. The
partner still handles delivery/appointments according to the agreed process.

## Independent page blocks (0.4.8)

**Network Admin > Loyalty Engage > Blokken** contains independent switches for
the overview, titles, rewards and progress block. The progress switch moves here;
its labels and CTA remain under **Voortgangsblok**. Existing overview/title/reward
blocks default to enabled, and the previous progress preference is preserved.
Switching a block off removes its HTML instead of only hiding it with CSS.
Level conditions still apply to claims when the title list is hidden. Titles can
render without the reward grid; the catalog is not fetched when both are disabled.
The overview switch affects the loyalty page, not unrelated account widgets.

## Refined progress text (0.4.8)

The progress block additionally supports a configurable counter template, optional
percentage and an optional information notice. Empty remaining-point messages are
omitted. For SmaakGenot, configure the existing/new fields as follows:

- Current label: `Jouw titel`
- Next label: `Nog {{remaining}} {{pointsLabel}} tot {{nextTier}}`
- Counter: `{{points}} / {{target}} {{pointsLabel}}`
- Percentage: disabled; remaining-point message: empty
- Intro: `Met elke aankoop bij onze makers spaar je voor bijzondere beloningen.`
- Notice: `Het inwisselen van Smaakpunten heeft geen invloed op je titel of voortgang.`
- Button: `Ontdek meer makers`; keep the desired makers/shop URL

The customer stylesheet sets the CTA to `#046BD2`, hides the duplicate percentage
and remaining text, and places the progress block first. A separate spendable-coin
CTA can target the existing `#lew-rewards-section` anchor; no extra balance block
is introduced by this change. These display changes do not alter points or coins.

## Optional fourth progress block (0.4.7)

**Network Admin > Loyalty Engage > Blokken** enables the progress section;
**Voortgangsblok** configures its content. It follows the overview, levels and rewards
unless custom CSS changes the order. It is off by default and only renders for logged-in
customers. Labels, explanatory text, highest/unknown-state messages, button label
and button URL are managed centrally. The button requires both a valid URL and label;
a relative path such as `/shops/` points to the current shop.

The block uses shared level points, current/next tier and points remaining, never
spendable coins. Contact remaining points take precedence; if unavailable, configured
levels can supply a threshold only when the relevant title is known. Progress shows
total points versus the next threshold (168/200 = 84%), not coins or points earned
within a tier. Unknown titles do not imply highest-tier completion. A known final
configured tier can show completion when no explicit next tier is supplied.

Text variables: `{{currentTier}}`, `{{nextTier}}`, `{{points}}`, `{{target}}`,
`{{remaining}}`, `{{percentage}}`, `{{pointsLabel}}`. The points label comes from
**Teksten en weergave**. Style `.lew-progress` and its child classes through
**Vormgeving > Eigen CSS**; CSS variables control colors. The customer stylesheet
includes a matching treatment. Existing customer CSS can override visual ordering.

## Reward names and existing subtitles (0.4.6)

- Reward titles now expose `.lew-card__name` and `.lew-card__subtitle` spans when a subtitle is available. The subtitle uses the Loyalty Engage description (`shortDescription` in the upstream API), falling back to the suffix after a spaced dash in the title.
- For a title such as `Bourgondisch Bossem - Een culinair verblijf ...`, the displayed name is the part before the spaced dash. Names without a separator remain intact. Text is escaped, the original full title remains in the title attribute, and claim eligibility is unchanged.
- The complete customer stylesheet is in [examples/smaakgenot-loyalty-cards-responsive.css](examples/smaakgenot-loyalty-cards-responsive.css). Replace **Vormgeving > Eigen CSS** with its contents after updating the plugin. It provides compact equal-height cards, a desktop card grid, smaller non-bold subtitles, hidden numeric reward requirements and the visual order overview/rewards/titles. These customer-specific choices are not applied automatically to other tenants.

## Separately styled reward requirements (0.4.5)

The numeric level requirement in reward cards now has its own `.lew-card__requirement`
span, including its separator. Customer CSS can hide this text without hiding the
coin price or required title. The default display and all redemption requirements
are unchanged. Customer-specific card sizing and typography remain custom CSS,
and the physical-reward badge remains configurable under **Teksten en weergave**.

## Section ordering and reward banners (0.4.4)

- **Vormgeving > Volgorde op loyaltypagina** supports all six permutations of the overview, titles and rewards. Existing selections are preserved.
- **Vormgeving > Weergave beloningen** offers full-width banner cards with the image above the content on mobile and desktop. The default grid remains unchanged until this option is selected. Customer CSS can override the appearance.
- Reward images come from the Loyalty Engage `imageUrl`, with the matched WooCommerce photo as fallback. Missing images are not fabricated. Images load lazily; uniform reward card heights remain optional.

## Guest catalog authentication fix (0.4.3)

Guest catalog requests omit the REST nonce header entirely, avoiding WordPress's
cookie-check failure for an empty nonce. These public requests send no customer
ID or email; authenticated redemption routes are unchanged.

## Loyalty page presentation (0.4.2)

- Visitors can browse all rewards and levels without logging in. Guest actions lead to the account page; personal balances and redemption remain authenticated.
- **Teksten en weergave** controls the display names of coins and level points, level statuses, reward badges and claim/locked buttons. For example, both display names can be set to `Smaakpunten`, while redemption still uses coins and levels still use points.
- Existing custom labels and introductions are preserved. Use `{{coins}}` and `{{coinsLabel}}` in the rewards introduction. Configure the current-tier overview field separately through its existing label setting.
- **Vormgeving** controls whether rewards precede levels, the optional visual balance cards and uniform reward cards. Uniform cards reserve two title lines; full titles remain in the markup and title attribute. Aim for 60-80 title characters and 25-30 CTA characters; these are recommendations, not validation limits.
- All settings apply centrally to every shop. Existing custom CSS remains supported; customer-specific example styles are not bundled in the release ZIP.

## Network setup

1. Network-activate this edition only; deactivate the single-site edition first. No existing single-site settings or balances are migrated automatically.
2. In **Network Admin > Loyalty Engage**, save the central API URL, Client ID, Client Secret and Webhook Secret. Blank secret fields retain the current secret. Shop administrators cannot override these credentials through shop settings.
3. Configure the displayed main-site customer-update callback in Loyalty Engage, with the shared secret. The callback works even when the main site has no WooCommerce shop.
4. All plugin settings are central: **Algemeen**, **Orders en synchronisatie**, **Rewards en winkelwagen**, **Levels**, **Teksten en weergave**, and **Vormgeving**. Each section saves independently without resetting the others. Existing per-shop plugin options are ignored, not deleted. WooCommerce products, stock, currency, orders and coupons remain store-owned data, not plugin settings.
5. Under **Network Admin > Loyalty Engage > Personalisaties**, set the shared tenant loader and personalization rules. Select shops per rule or enable all current/future shops. Selected pages are stored as site/page pairs, never shared numeric IDs. Shop administrators cannot edit these network rules.

## Plain points for Elementor (0.4.1)

- **Thank-you Purchase Summary:** replace the placeholder in the customer snippet with `do_shortcode('[loyalty_engage_order_points]')`. It returns only a localized number, or an empty string when no authorized order is available. It never returns HTML or the customer's balance. The corrected optional widget snippet is in [examples/elementor-purchase-summary-points.php](examples/elementor-purchase-summary-points.php); it adds a field once and leaves unrelated widgets unchanged. Do not install it in addition to an existing equivalent snippet.
- **Third product USP:** put `[loyalty_engage_product_usp]` in the text of the third Elementor icon-list item. It renders an inline span, inherits the existing USP styling, and defaults to `Ontvang {{points}} Smaakpunten`. No card, blue background or extra icon is added. Existing icon-list markup supplies the checkmark.
- The USP text is editable in **Network Admin > Loyalty Engage > Teksten en weergave > Tekst product-USP**. Both `{{points}}` and `{X}` are supported. Disable **Automatische puntenweergave op productpagina** and remove the previous blue personalization block from the template to prevent duplicate output. This does not disable the USP shortcode.
- Both shortcodes estimate base level points using **Levelpunten per valuta-eenheid**. Order points use the discounted order-item total excluding tax, fees and shipping, with the same order-key/owner checks as thank-you CartValue. Product points use the displayed WooCommerce unit price and show a range before variation selection. Variation selection/reset updates the inline USP without changing product prices.
- These are expected base points, not confirmed awarded points. Contact/tier multipliers, campaigns, delayed awards, refunds and later rule changes are not reproduced. The current configured base rate is used; historical award rules are not snapshotted. No coins are spent or adjusted. Verify the base rate/currency against the Loyalty Engage tenant and label the order field as expected points.

The local WordPress/WooCommerce sandbox and its disposable credentials are kept outside version control and release packages. Local integration tests exercise two real shops with an API double; real Loyalty Engage contract and concurrency testing remain release requirements. The inherited per-shop personalization administration described later in this README is replaced by central network administration in this edition.

Customer identity uses the same WordPress network user and e-mail address. Loyalty data is stored in network-scoped user meta, not copied into each shop. Authenticated callbacks update this shared record. Logged-in page requests refresh from Loyalty Engage at most once per 30 seconds per user across shops; successful claims force a refresh. A failed API refresh retains the last known balance. Coins are never deducted locally: Loyalty Engage must validate and atomically execute purchases.

Outbox tables and scheduled events are isolated from single-site. Network activation initializes existing sites, and newly initialized sites receive their own tables and schedules. Pending coupons are shop-scoped. Purchase and physical-purchase order references include network and site IDs; review references are also shop-qualified. Refund exports retain the inherited Return payload and still need API-contract verification before production.

Run `for test in tests/*.php; do php "$test" || exit; done` and `node --test tests/*.test.cjs` for local checks. These tests use WordPress/API doubles, not a live multisite database or Loyalty Engage tenant. Test real network activation, callbacks, checkout, refunds, concurrent claims and multiple currencies on staging before release.

WooCommerce plugin project that mirrors the main Loyalty Engage Shopify app capabilities with a WooCommerce-native architecture.

## Included functionality

- order export to Loyalty Engage via outbox
- return export to Loyalty Engage via outbox
- customer registration sync
- loyalty rewards lookup from Loyalty Engage
- physical reward reservation and cart insertion
- WooCommerce coupon creation for claimed loyalty discount codes
- coin-priced gift cards and physical rewards; level points are never spent
- loyalty tier based free shipping
- review export to Loyalty Engage via outbox
- customer loyalty metadata sync into WordPress user meta
- configurable loyalty overview block on the loyalty page
- loyalty shop personalization by purchased product tags
- configurable Loyalty Engage frontend personalizations with shortcodes and automatic page placement
- retryable background processing with WooCommerce logging

## Project structure

```text
woocommerce-loyalty-engage/
├── loyalty-engage-woocommerce.php
├── includes/
│   ├── class-lew-activator.php
│   ├── class-lew-plugin.php
│   ├── class-lew-settings.php
│   ├── class-lew-loyalty-engage-client.php
│   ├── class-lew-logger.php
│   ├── class-lew-outbox.php
│   ├── class-lew-shipping.php
│   ├── class-lew-webhooks.php
│   ├── class-lew-rest-api.php
│   └── class-lew-storefront.php
└── assets/
    ├── css/loyalty-page.css
    └── js/loyalty-page.js
```

## How it works

### Orders and refunds

- WooCommerce order status `processing` and `completed` trigger purchase export
- WooCommerce refunds trigger return export
- approved WooCommerce product reviews trigger review export
- payloads are queued in custom outbox tables
- cron workers retry failed exports with exponential backoff

### Storefront rewards

- Under **Loyalty Engage > Teksten loyaltypagina**, configure the level and reward titles and subtitles. Use `{{coins}}` in the reward subtitle for the redeemable balance. Empty text hides that heading or subtitle.
- **Eigen CSS loyaltypagina** accepts CSS without style tags. Prefix selectors with `#lew-loyalty-page` to avoid affecting the surrounding theme. These settings apply to `[loyalty_engage_page]`, not external personalization templates.
- frontend page uses shortcode `[loyalty_engage_page]`
- rewards are fetched from Loyalty Engage
- rewards are matched against WooCommerce products by SKU, variation id, barcode fallback and title fallback
- gift cards and physical gifts are presented together in one rewards overview with clear type labels
- rewards remain visible when the customer still needs more coins or a higher loyalty level
- the overview shows the synced coin balance (`lew_availableCoins`); `lew_points` is used only for levels
- physical rewards without a WooCommerce product match remain visible as upcoming rewards but cannot be claimed yet
- current, achieved and upcoming loyalty levels are shown as level badges; configure the complete ordered level list in **Loyalty Engage > Loyalty levels** (`Name|points` per line) so levels without a reward are also visible
- the overview requests the unfiltered catalog and renders every returned reward, including unknown reward types as non-claimable cards; Loyalty Engage must include future rewards in its catalog response for them to appear
- physical rewards are reserved in Loyalty Engage and then added to the WooCommerce cart
- product pages can show estimated earning points based on the displayed WooCommerce price and a configurable base earning rate

### Personalization engine storefront

- the plugin exposes `window.lewWooCommerce` with the REST base URL, a WordPress nonce, customer ID, loyalty balance, current/next level and cart URLs
- PDP, cart and checkout pages expose `pageType`, `cartValue`, `currency`, product context and cart context through `window.lewWooCommerce`
- selected WooCommerce variations and cart changes update `cartValue` and dispatch `lew:commerce-context-updated` for local personalization scripts
- `identifier` contains the logged-in customer's e-mail address; `cartValueBasis` documents that award values exclude tax and cart discounts are included
- Loyalty Engage templates should use `allAvailableLoyaltyShopProducts()` to render the full reward horizon; `availableProducts` only contains rewards the contact can buy now
- personalization markup can declare levels with `data-lew-level` and `data-lew-required-points`; the storefront bridge marks current, achieved and locked levels automatically
- reward cards can declare `data-lew-coin-price`, `data-lew-required-tier` and `data-lew-required-points`; unavailable cards remain visible and are disabled automatically
- buttons with `data-lew-action="physical"` reserve the reward and add the matching WooCommerce SKU to the cart
- buttons with `data-lew-action="discount"` claim the code, create the WooCommerce coupon and apply it to the active cart; for an empty cart the coupon is retained and applied automatically after the first product is added
- client and webhook secrets are never exposed to the browser
- loyalty cart items are forced to zero price and carry loyalty metadata into the order
- loyalty account block can expose current tier, points, coins and next-tier data from synced customer meta

### Frontend personalizations

- Order-received pages expose `pageType: "thankyou"` and the discounted order-item total as `cartValue` (excluding tax, shipping and fees), using the order currency. A valid order key is required; registered-customer orders additionally require that customer to be logged in. Unverified orders expose no amount. Select **Automatisch > Bedankpagina** for automatic placement, or place a shortcode in the confirmation content. Enable CartValue on the personalization rule; this estimate does not confirm points have been awarded.

- Explicit personalization shortcodes ignore automatic page-placement restrictions. They remain subject to the module/rule being enabled and, in the multisite edition, shop targeting. Supported contexts include normal shortcode content, HTML blocks/widgets, WooCommerce short descriptions and product-summary/excerpt blocks. The template still needs appropriate context: a PDP-only template that requires a positive cartValue will not render on a generic page without product/cart context.

- The tenant module and synchronous queue bootstrap load once in the document head when this shop has a configured tenant and at least one active rule. Slot triggers stay in the footer, so shortcodes discovered after the head still work. Multisite targeting is applied before deciding whether a shop loads the engine.

- open **Loyalty Engage > Personalisaties** and paste the tenant-specific `<script>...</script>` loader from Loyalty Engage, or enter its tenant UUID; the plugin stores only the UUID and loads `https://le-cloud.app/f/t/<tenant-UUID>.js` as a module
- add one rule per public personalization ID, with a unique shortcode key
- select **Only shortcode** to place `[loyalty_engage_personalization id="pdp-punten"]` in a page or **Automatic** to show it on all product pages, the cart, checkout, or selected WordPress pages
- enable **Customer data** only for personalizations that need a contact identifier; it is sent only for logged-in customers
- enable **CartValue** for templates using `getOrderAward(cartValue)`; product variation and cart updates trigger a new render when the value changes
- set the HTML insertion method in Loyalty Engage to replace the target's content for personalizations that update with `cartValue`
- allow the shop domain in **Loyalty Engage > Developer > Frontend settings > Allowed domains**
- the tenant loader must be configured in WordPress; arbitrary inline JavaScript is not stored or executed, and API credentials are not exposed to the browser

### Discount rewards

- discount reward claims call Loyalty Engage
- returned reward codes are stored locally
- delivery can be configured as a WooCommerce cart coupon or a Loyalty Engage e-mail gift card
- e-mail gift card mode does not create or apply a WooCommerce coupon; the voucher value is configured on the Loyalty Engage reward
- existing personalization JavaScript remains compatible: in e-mail gift card mode its configured cart redirect remains on the loyalty shop page
- the real WooCommerce cart URL remains available to new personalization blocks as `window.lewWooCommerce.actualCartUrl`
- in WooCommerce coupon mode, a matching coupon is created or updated automatically
- order completion marks claimed Loyalty Engage discount codes as redeemed
- the former free-amount points redemption form is retired; coin-priced discount rewards use the existing reward claim flow

### Free shipping

- optional tier-based free shipping can be enabled in settings
- when a logged-in customer has a matching loyalty tier, all available shipping rates are set to free
- tier matching is based on synced loyalty customer meta and is case-insensitive

### Personalization

- disabled by default
- once enabled, selected WooCommerce product tags are saved on users after purchases
- reward products with matching tags are ranked first, or exclusively shown when `only_matching` is selected

## Security model

- customer-facing POST endpoints require a logged-in user and ownership of the customer resource
- Loyalty Engage callback endpoint `/customer-update` requires the configured webhook secret
- frontend authenticated requests use the WordPress REST nonce

## Settings

Admin page:

- Client ID
- Client Secret
- Webhook Secret
- Module enable toggle
- API base URL
- Logging toggle
- Order export toggle
- Purchase export statuses
- Return export toggle
- Review export toggle
- Customer sync toggle
- Discount reward delivery mode
- Max loyalty products per cart
- Minimum non-loyalty subtotal
- Minimum subtotal error messages
- Coin redemption guidance (legacy points-redemption settings are removed on save)
- Product page earning-points toggle, rate and label
- Free shipping tier settings
- Frontend loyalty meta visibility and labels
- Loyalty personalization toggle
- Frontend personalization script URL and rules
- Personalization tags
- Personalization display mode

## REST endpoints

- `GET /wp-json/loyalty-engage/v1/products`
- `GET /wp-json/loyalty-engage/v1/loyalty-status?customer_ref=123`
- `POST /wp-json/loyalty-engage/v1/discount/{sku}/{customer_ref}`
- `POST /wp-json/loyalty-engage/v1/physical-redeem/{sku}/{customer_ref}`
- `POST /wp-json/loyalty-engage/v1/cart-remove/{sku}/{customer_ref}`
- `POST /wp-json/loyalty-engage/v1/customer-update`
- Legacy `/redeem-points` routes return HTTP 410; use coin-priced rewards through `/discount/{sku}/{customer_ref}` instead

## Database tables

- `wp_lew_order_outbox`
- `wp_lew_refund_outbox`
- `wp_lew_review_outbox`
- `wp_lew_discount_codes`
- `wp_lew_physical_redemptions`

## Logging

Plugin logging goes through the WooCommerce logger under source:

```text
loyalty-engage-woocommerce
```

## Updates through WordPress

The plugin uses GitHub Releases as its update source through the WordPress `Update URI` mechanism.

- WordPress checks the latest public GitHub release and compares its tag with the installed plugin version.
- The release must have a semantic tag such as `v1.5.8` and an asset named `loyalty-engage-woocommerce.zip`.
- Pushing a matching version tag runs `.github/workflows/release.yml`, validates the plugin version and publishes the correctly structured ZIP automatically.
- Version `1.5.8` must be installed manually once on existing shops; subsequent releases appear in the normal WordPress Plugins update screen.
- The release response is cached for six hours; WordPress itself also controls how often plugin update checks run.

Release commands after updating both plugin version declarations:

```bash
git tag v1.5.8
git push origin v1.5.8
```

## Release checklist

1. Install plugin in a WooCommerce staging environment.
2. Configure Client ID, Client Secret and Webhook Secret.
3. Verify WP-Cron or replace it with a real server cron.
4. Test customer registration sync.
5. Test one paid order, one guest order and one refund.
6. Test one discount reward claim and validate the WooCommerce coupon.
7. Test one physical reward claim and verify zero pricing in cart and order.
8. Test a coin-priced discount reward claim and verify that level points remain unchanged.
9. Test tier-based free shipping with qualifying and non-qualifying customers.
10. Test loyalty personalization with enabled and disabled states.
11. Test approved review export and confirm the review outbox drains correctly.

## Remaining validation before live

This project is hardened substantially, but still needs full platform validation in a real WooCommerce install before a production release on a live merchant store:

- HPOS compatibility validation on the target WooCommerce version
- real checkout and refund flow validation with the merchant theme
- confirm coin-priced reward balance and claim behavior against the target Loyalty Engage tenant
- final decision on guest checkout behavior for loyalty exports
- any merchant-specific barcode plugin compatibility
