# Changelog

## Unreleased

- Creates two tables for refund records, `ledger_direct_xrpl_refund` and `ledger_direct_xahau_refund`, and two for
  notices about them per chain (`…_refund_notice`, `…_refund_notice_read`)
- REST routes under `/V1/ledger-direct/` for admin users with an admin token; integration tokens are refused. Text
  with a character outside the Basic Multilingual Plane (an emoji) is refused (`invalid_request`), and an admin user
  whose name has one cannot create a refund (`user_name_unsupported`)
- Order view: a tab "LedgerDirect" lists the received payments and their refunds for users who may view orders;
  "Refresh" reads the receiving account from the ledger and looks for the payments of open refunds. A refund offers
  "Look for the payment", and to users who may edit orders "Withdraw refund" and naming the transaction that paid it
- Order view: "Refund" on a received payment, for users who may edit orders, opens a form and a review that create a
  refund to the account the payment came from, or to an address and destination tag the customer named
- Try shop (`dev/try`): its wallet tool installs again while every Guzzle release outside the week-long cooldown
  has a security advisory; advisories no longer stop the image build, `composer audit` lists them
- Adds the column `sales_order_payment.ledger_direct_refunds`. The payment status endpoint can answer the state
  `refund`, and the cron's log line `scheduled settlement run` has a key `refunds`

## 1.5.0

- Needs `hardcastle/ledger-direct-core` 0.14.1. The payment status endpoint answers in the core's status schema 2:
  `schema_version` is 2 and the answer has a key `refund`, which stays `null`. The five states are unchanged. With the
  module under `app/code`, require the core at project level again (`composer require
  hardcastle/ledger-direct-core:^0.14.1`)
- With the core's 0.14.0, a delivered amount of zero counts as no payment
- `bin/magento setup:di:compile` works in shops installed without dev packages. It stopped at the core's test kit
  (`Class "PHPUnit\Framework\TestCase" not found`) wherever PHPUnit was not installed
- The ledger tables are no longer listed in `etc/db_schema_whitelist.json`: disabling the module and running
  `setup:upgrade` keeps them and their rows. A schema patch drops the column `ctid` left by 1.1.1 and older

## 1.4.2

- Payment page: the QR code of an expired amount is blurred, also the one the server draws (payment-ui 0.6.1)
- Payment page: without JavaScript, the time the amount is guaranteed reads in minutes and seconds (4:20), as the
  script shows it

## 1.4.1

- Try shop (`dev/try`): RLUSD and USDC are switched on each by itself. While one issuer is not on the
  testnet, as for a while after a testnet reset, the shop offers the other stablecoin; before, one
  missing issuer switched both off. The shop's log names the asset that is off, and the next start
  tries again
- Needs `hardcastle/ledger-direct-core` 0.13.2. On the XRP Ledger testnet, RLUSD is the token of the issuer Ripple
  uses since the testnet reset of 2026-11-25, `rpcFL7MzZvGYFCihoUx9nrhhgAp4nSDdvG`. A receiving account on the
  testnet needs a trust line to that issuer; the configuration names the line when it is missing. Nothing changes
  on mainnet. With the module under `app/code`, require the core at project level again
  (`composer require hardcastle/ledger-direct-core:^0.13.2`); the README named `^0.11.2` there and names the
  current constraint now
- With the core's 0.13.0 comes one change in the payment sync: an answer of the ledger node that reports success
  without a list of transactions counts as a failed sync, which is logged, and no longer as "nothing arrived". The
  core's refunds are not used by the module
- With the core's 0.13.2 the payment sync reads the last stored ledger again on every pass. A sync that failed
  between two pages of the node's answer could otherwise skip the rest of a ledger, and a payment in it stayed
  unseen

## 1.4.0

- The setting "Payment page: WalletConnect project id" explains where the ID comes from (dashboard.reown.com, no longer
  cloud.walletconnect.com) and links to the new README section "Setting up WalletConnect": account, project, domain
  allowlist and a check, step by step. Every shop needs its own project ID.

- The payment page uses @ledger-direct/payment-ui 0.6.0 instead of 0.5.0.
  - **WalletConnect works and has its own button.** With a WalletConnect project id, "Pay with a wallet app
    (WalletConnect)" sits above "Pay with a browser wallet", on every screen width, and opens WalletConnect's
    dialog with the code to scan. Before, the click showed nothing to scan. The wallet app is told the shop's
    name and favicon instead of the host name: the favicon configured under Content → Design → Configuration,
    else the theme's. The phone's "Open in wallet app" button is Xaman's alone now;
    before, it opened WalletConnect when no Xaman key was set.
  - **Address and destination tag as QR codes of their own,** in a dialog next to their copy buttons, for
    wallets whose scanner fills one field at a time (Joey Wallet reads no payment request).
  - The QR heading reads "Scan with Xaman", and so does the start of the XRPL caption. The caption is centred
    under the code, the "or" between the alternatives is larger, the wallet message is centred.
  - The wallet script is unchanged; the page script and the stylesheet change.

- The payment page uses @ledger-direct/payment-ui 0.5.0 instead of 0.4.2. Joey Wallet's browser
  extension is offered in the wallet list when it is installed; it connects on the page's network,
  pays nothing on another, and a connection Joey ends (access revoked, account gone, network switched)
  is forgotten, so the next click asks Joey again. A wallet error (another network, a wallet that does
  not respond, a failed payment) now shows as a warning box instead of grey text under the hint, where
  it went unseen. The wallet script is unchanged; the page script and the stylesheet change.

## 1.3.3

- The tag 1.3.2 was set on the commit before the release commit, so it carries version 1.3.1;
  tags cannot be moved. 1.3.3 is the same code with its version in place.
- The payment page uses @ledger-direct/payment-ui 0.4.2 instead of 0.4.0, which fixes partial
  payments in the wallet flow: after a partial payment, a wallet button opens the payment for the
  rest instead of reloading the page again and again; an XRP payment whose amount changed while the
  wallet was connecting reloads instead of signing the old amount; a page that turned paid or
  expired meanwhile signs nothing; and an older status answer arriving late no longer turns the page
  back. After payment the page goes to the order confirmation once: clicking the button while the
  countdown ran out opened the success page twice, and the second request, after Magento had
  cleared the checkout session, ended in the empty cart. The wallet script and the stylesheet are
  unchanged

## 1.3.1

- The tag 1.3.0 was set on the commit before the release commit, so 1.3.0 carries `setup_version`
  1.2.8 in `etc/module.xml` and no changelog section of its own; its code is complete. 1.3.1 is the
  same module with the version in place

## 1.3.0

- Needs `hardcastle/ledger-direct-core` 0.12.0. The checkout offers only what the receiving account
  can take. A token the account cannot receive (no trust line, frozen, full) is not offered, so no
  order exists that nobody can pay. An account that is not activated yet keeps the native asset, and
  the configuration warns. When the node cannot be reached, tokens are left out and the native asset
  stays
- The XRPL and the Xahau group of the configuration show what the saved receiving account lacks,
  read afresh on every visit
- Every text of the module in six languages: English, German, French, Dutch, Spanish and European
  Portuguese. French, Dutch, Spanish and Portuguese are new; German lacked the admin configuration,
  the logo options and parts of the email, English about 40 phrases. The terms follow the
  LedgerDirect glossary (German: "Herausgeber" for issuer, "Kasse" for checkout, "Kurs"; "Place
  Order" becomes "Zahlungspflichtig bestellen" in shops without a Magento language pack)
- The default payment method titles ("Pay with XRP | Ledger Direct") are translated per store view;
  a title the merchant set is shown as set. The title can be set per store view

## 1.2.8

- Needs `hardcastle/ledger-direct-core` 0.11.3. The payment request in the QR code and behind the
  Xaman button now names its network on the XRP Ledger too, as it already did on Xahau. Before,
  Xaman paid on whichever network the wallet had open, so an XRP payment scanned with a Xahau
  account opened a XAH payment of the same amount
- The payment page uses @ledger-direct/payment-ui 0.4.0 instead of 0.3.1: the wallet library is
  xrpl-connect 1.0.0 with xrpl 5 instead of the release candidate 1.0.0-rc.2. Among its changes, the
  Xaman wallet submits the payment to the ledger under its own control, and wallet availability
  checks time out instead of hanging. The page script and the stylesheet are unchanged

## 1.2.7

- The payment page shows its notices for a partial payment and for a payment in the wrong token
  as sentences again, in English and German; it showed their translation keys. A test checks that
  every key the module prints has a translation in every language file
- The payment page fills the window without a white border: it uses Magento's empty layout without
  the theme's stylesheets, so the browser's default body margin stayed

## 1.2.6

- Needs `hardcastle/ledger-direct-core` 0.11.2, which allows `brick/math` 1.0. A fresh Magento 2.4.9
  has brick/math 1.0, and installing the module there failed
- The payment page and the admin's payment information escape their output the way the Magento
  coding standard checks it, also where the value was escaped earlier. CI now sniffs the templates
  too, and adds the module to a Magento that was installed on its own first, as a shop does

## 1.2.5

- Installs with Composer on Magento 2.4.9: `symfony/console` may be 6.4 or 7, as 2.4.9 ships 7.4. The
  three `ledger-direct:*` commands run unchanged on both. CI now also resolves the module as a
  Composer package in each Magento release, which the unit tests under `app/code` do not
- The Adobe Commerce Marketplace package is named `ledger-direct/ledger-direct-magento2`, after the
  seller's vendor name, and replaces `hardcastle/ledger-direct-magento2`; Packagist keeps the
  `hardcastle` name. `bin/marketplace-zip.sh` writes the name into the zip
- A request for a new amount in the very second the quote expired kept the old quote, although the
  page already showed it as expired: the module counted a quote as expired one second later than
  the core does. Both now use the same boundary

## 1.2.4

- Magento 2.4.9 and PHP 8.5: `composer.json` allows PHP 8.5, which the Adobe Commerce Marketplace
  asks for when 2.4.9 is selected, and CI runs the unit tests on Magento 2.4.9 with PHP 8.5. The
  tests run on PHPUnit 9, 10 and 12, the versions Magento 2.4.7, 2.4.8 and 2.4.9 bring. No change
  to the module's code

## 1.2.3

- `etc/module.xml` carries the release's version again (`setup_version`, last set for 1.1.3), which
  the Adobe Commerce Marketplace checks against `composer.json`. No functional change; run
  `bin/magento setup:upgrade` after the update as usual
- The Marketplace user guide (`docs/marketplace/user-guide.pdf`) is rendered from the current README

## 1.2.2

- Needs `hardcastle/ledger-direct-core` 0.11.1
- When the price oracles disagree, there is no price, instead of a stale rate. The payment page then
  says the payment details are temporarily unavailable and offers to try again; nothing is stored.
  If the new amount for an expired quote cannot be priced, the quote stays as it was and the page
  says to try again
- After a testnet reset, such as the XRP Ledger testnet's on 2026-11-25, only the first sync of each
  receiving account sends a failing request, as long as the shop's cache keeps the note of the reset;
  before, every sync did. If that cache entry is cleared or evicted, or the account goes 30 days
  without a sync, the next sync sends one more failing request

## 1.2.1

- An order is settled exactly once. Overlapping checks of the same order could create a second invoice
  and repeat the invoice email

## 1.2.0

- Xahau: XAH on the [Xahau](https://xahau.network) network, a chain of its own that speaks the XRP
  Ledger's protocol, paid by destination tag. A configuration group *Ledger Direct / Xahau* (testnet
  switch, receiving account per network) and the payment method *Ledger Direct – XAH (Xahau)*, off by
  default. The payment request behind the QR code names the Xahau network, so Xaman offers to switch if
  it is set to another one; the browser-wallet buttons stay off on a Xahau page. Xahau has its own
  tables (`ledger_direct_xahau_tx`, `ledger_direct_xahau_destination_tag`, created by `setup:upgrade`)
  and shares nothing with the XRP Ledger, also for an account that exists on both. The cron job syncs
  the configured account of each chain. Saving a Xahau account that is also the XRP Ledger's account on the
  same network shows a warning: the same address is a different account on each chain. Needs
  `hardcastle/ledger-direct-core` 0.11
- `ledger-direct:xrpl-account:lookup` and `ledger-direct:xrpl-transaction:lookup` take `--chain XAHAU`;
  `ledger-direct:xrp-price:lookup --asset XAH` quotes XAH
- The payment methods come from the core's chain catalogue: one method per chain and asset, and a test
  that turns red when the core adds a chain the module has not decided on
- `e2e.yml` runs the case catalogue on Xahau too, after the XRP Ledger, from a CI treasury of its own
  (`LEDGERDIRECT_CI_XAHAU_TREASURY_SEED` / `_ADDRESS`)

## 1.1.6

- The admin page *Payment Methods* renders again in the default and website scope. Since the payment
  instructions email (1.1.0) the template field looked for a default template named after the
  section Magento_Paypal serves for the merchant country (`payment_us_…`, `payment_other_…`), which
  does not exist, and the whole page failed: no payment method could be configured in the admin
- XRP has its own group in the admin, *Ledger Direct – XRP (XRPL)*, with *Enabled* and *Title*, like
  RLUSD and USDC. The *Enabled* switch in *Ledger Direct / XRPL* is gone: it saved a setting nothing
  read, so switching it off left XRP in the checkout. Check the new switch after the update; it shows
  whether XRP is really on
- The checkout shows the title set in the admin for RLUSD and USDC too; it showed a fixed text instead

## 1.1.5

- Try shop: three hand-painted miniatures (2–4 EUR) on the home page and in a *Miniatures* category
  instead of the plain demo article; on its next start an existing try shop takes over new articles
  and changed names, texts and prices from the catalogue (changed pictures, URL keys and removed
  articles need `docker compose down -v`). Their pictures and texts are not under the MIT licence
  (`dev/try/catalog/NOTICE.md`)

## 1.1.4

- Try it in five minutes: `dev/try` starts a complete Magento shop with the module on the XRP Ledger
  testnet (`docker compose up -d --wait`): a home page that explains the demo and offers a demo article
  for 1 EUR, the shop's own testnet wallet with trust lines for RLUSD and USDC, and a demo admin login
  — no Magento access keys, Magento Open Source comes from Mage-OS's public mirror. A CI job builds it
  on every pull request, installs the module into a fresh Magento on Linux the way a merchant does,
  smoke-tests the payment page and the status endpoint and walks the storefront in a real browser,
  from the home page to the payment page, with XRP, RLUSD and USDC
- The payment page works on Linux. `etc/di.xml` named the payment-details service
  `Model\Api\XrpPaymentService`, while the class lives in `Model/API`; file systems that ignore case
  (macOS, Windows) resolved it, a Linux server — where shops run — answered every payment page with a
  500 ("Class … does not exist"). Affected: every release up to 1.1.3 on a case-sensitive file system. A new
  unit test resolves every class the XML configuration names under its exact name, so CI on Linux
  catches this
- `bin/magento setup:db:status` reports the module up to date after `setup:upgrade`. Ten
  columns of the two ledger tables were declared with an empty comment, which Magento's declarative
  schema read as a difference on every run: the status never settled, and every `setup:upgrade`
  rewrote both tables — a deploy pipeline that decides on maintenance mode by that status would
  enter it on every deploy. The columns carry real comments now; no data changes

## 1.1.3

- Browser wallets work again on the payment page. Every Magento page has RequireJS, and the UMD
  wrappers of libraries bundled into the payment page package registered with it instead of
  exporting to CommonJS; the wallet module failed with `default is not a function` the moment the
  customer opened the wallet list and reported "no browser wallet found" with Crossmark or GemWallet
  installed — since 1.1.0, when the package replaced the module's own scripts. Payment page package
  0.3.1 builds without the AMD branch (`view/frontend/web/js/ledger-direct-payment-ui/`, `VERSION`
  0.3.1); the stylesheet is unchanged
- The package's `headers` option for the poll (0.3.0) comes along; this module's page does not need it

## 1.1.2

- Core 0.9: the synced transactions store the CTID in the column `tx_ctid` instead of `ctid`, the name every
  LedgerDirect plugin uses from now on (PostgreSQL reserves `ctid` for a system column). The declarative schema
  renames the column on `setup:upgrade` and carries the data over; nothing changes for customers or merchants.
- Core 0.9: a transaction whose CTID is malformed is skipped during sync, and logged, instead of being stored
  truncated.

## 1.1.1

- The module is on Packagist as `hardcastle/ledger-direct-magento2`; `composer.json` no longer carries a
  `version` field, the git tag is the version. No change for shops.
- Core 0.8.1: a payment in the other asset class — a token sent for an XRP order, or XRP for a token order —
  is reported as a wrong-token payment with the full amount still due (order status *XRPL payment incomplete*),
  instead of being ignored. Before, the page stayed on "waiting" while the money sat on the ledger.

## 1.1.0

- The payment page is redesigned on `@ledger-direct/payment-ui` (0.1.1), the package every LedgerDirect plugin
  shares: the amount to send is the largest thing on the page with a copy button, the receiving account, the
  destination tag (marked as required) and, for tokens, the issuer are numbered fields with copy buttons, a
  countdown with a bar, one column on phones, dark mode follows the system.
- One QR code with the receiving account, the destination tag and the amount (for tokens also currency and
  issuer), the payment request the core specifies (`PaymentUri`, core 0.8); a server-rendered code stays for
  browsers without JavaScript.
- Browser wallets over XRPL Connect: Crossmark, GemWallet, MetaMask Snap, Ledger, Otsu and Xyra when detected;
  Xaman and WalletConnect when the merchant enters their public identifier in the configuration. The wallet
  library is loaded only when the wallet list is opened.
- New configuration: the logo of the payment page (store logo, an uploaded picture, or a monogram), an accent
  colour (refused when too light for white text), the Xaman API key and the WalletConnect project id.
- The "Check payment now" button is a form that reloads the page, which syncs — it works without JavaScript now.
- Icons for XRP, RLUSD and USDC next to the payment methods in the checkout.
- Requires `hardcastle/ledger-direct-core` ^0.8 and `bacon/bacon-qr-code`.
- Payment instructions email right after the order is placed, with the key link to the payment page (configurable:
  enabled, sender identity, template). The order confirmation is still held back until the payment has arrived.
- Payment information block for LedgerDirect orders (admin order view, customer order view, order emails): quote,
  payment status, received and outstanding amounts, transaction hash with explorer link.

## 1.0.0

- Payment status contract: the payment page shows one of five states (waiting, expired, partial, wrong_asset,
  settled), polls the new status endpoint `ledger-direct/payment/status` every eight seconds and leaves via
  `redirect` as soon as the order no longer waits for payment.
- Guest orders: the payment page and the status endpoint are opened by the order's key (`protect_code`) instead of a
  login; the URL after the checkout carries it.
- Partial payments add up and a top-up of the shortfall settles the order; a payment in the wrong asset is displaced
  by the right one (previously the first hit locked the order).
- New order status *XRPL payment incomplete* under `pending_payment` for a shortfall or a wrong-asset payment, spared
  by Magento's pending-payment cleanup.
- Expired quotes are shown as such, with a refresh action that keeps account and tag; the page no longer re-quotes
  silently on reload.
- The ledger is synced at most once per five seconds and receiving account from the storefront; the cron syncs each
  receiving account once per run instead of once per order.
- The anonymous REST routes `/V1/ledger-direct/payment/price/:orderId` and `/V1/ledger-direct/payment/xrp-payment/:orderNumber`
  are removed.
- Requires `hardcastle/ledger-direct-core` ^0.7.
