# AGENTS.md

Guidance for AI coding agents and developers working in this repository. This is the canonical, tool-neutral context file; `CLAUDE.md` imports it.

## What this is

A **WHMCS addon module for Moloni ON** — syncs WHMCS orders into [Moloni ON](https://www.molonion.pt/) (a Portuguese invoicing platform) as invoices/documents via its GraphQL API (`https://api.molonion.pt/v1`).

**Current status: v1 implemented.** The module is built under `src/MoloniOn/` with `moloni_on.php`/`hooks.php` entry points, templates, i18n and unit tests. Verified locally via Docker: `php -l` clean, phpcs (PSR-12) 0 errors/0 warnings, PHPUnit green.

**Authentication is OAuth2 + PKCE** (connect → `ApiClient::register()` a public OAuth client for this install's redirect URI → authorize redirect with a PKCE S256 challenge → grant → access/refresh tokens), NOT a static API key — the original planning docs were wrong about this (see `MEMORY.md`). A stored row with a non-empty `client_secret` is a legacy, developer-made API client and keeps using the pre-PKCE grant/refresh request unchanged; only new connections register a public client (empty secret).

## Documentation map

| Doc | Purpose |
|-----|---------|
| [README.md](README.md) | Customer-facing plugin overview (what it does, requirements, quick install, config summary) |
| [DEV.md](DEV.md) | Developer docs: project structure, Docker tooling, WHMCS runtime, build/release |
| [ARCHITECTURE.md](ARCHITECTURE.md) | Layered system design, services, models, data flow, DB schema |
| [SETUP.md](SETUP.md) | Install/config guide, DB table DDL, deployment checklist |
| [.claude/PROJECT_PLAN.md](.claude/PROJECT_PLAN.md) | Phased implementation checklist with acceptance criteria |
| [.claude/journal/](.claude/journal/) | Progress notes & decision log (`NNN_DESCRIPTION.md`) |

## Architecture (layered)

```
Templates (UI)  →  moloni_on.php (output) / hooks.php
                →  Admin\Dispatcher (router) + Admin\Container (service factory)
                →  Services (business logic)
                →  Api (MoloniClient / ApiClient)  →  Moloni ON GraphQL API
                →  Models  →  WHMCS DB (tblorders, tblclients, mod_moloni_on_*)
```

- **Admin** (`src/MoloniOn/Admin/`): `Dispatcher` (front controller: OAuth flow + action routing + rendering; the OAuth `redirect_uri` takes its origin from the WHMCS-configured `SystemURL` (via `WHMCS\Config\Setting`) rather than the spoofable `Host` header, keeping the request-derived admin path so a renamed admin folder still resolves; falls back to the request origin outside WHMCS), `Container` (lazy service factory)
- **Services** (`src/MoloniOn/Services/`): `DocumentService` (assembles the `<Type>Insert`; **idempotent** — an order already in `synced` state returns its existing document id instead of billing a second legal document; an order with no invoice items is refused, not billed as a synthetic total line; `ourReference` is the WHMCS invoice id, `yourReference` the WHMCS invoice number falling back to the order number; `expirationDate` is the WHMCS invoice due date, falling back to the issue date; every date sent (document `date`/`expirationDate`, payment `date`) goes through `Support\DocumentDate` as ISO-8601 **with an explicit offset** — Moloni ON stores document dates as UTC instants and renders them in the company timezone, and reads an offset-less value as UTC, so a bare `date('Y-m-d H:i:s')` was wrong on any WHMCS server not running PHP in UTC; totals are reconciled and stored in the client currency — for a foreign-currency document Moloni's base-currency `documentTotal` is replaced by the returned `currencyExchangeTotalValue`), `OrderService`, `LogService`, `SettingsService`, `AuthService`, `CountryResolver` (ISO2 → Moloni country/language), `CustomerResolver` (find by VAT/e-mail → create, else always update; VAT from a client custom field falling back to tax_id; PT postcodes are coerced to `NNNN-NNN`), `ProductResolver` (find-by-reference or create product per line; a newly-created product is named with the line's generic `productName`, not the order-specific line name, because Moloni products cannot be renamed after creation — the order-specific name still shows on the document line; a product that must be **created** while the company's plan product limit is full — `Company::canCreateProducts()`, from the `limits` entry with `resource: "products"`, or Moloni ON's own "Number of items is over the allowed limit." rejection — throws `ProductLimitException`, so the document fails with that translated message instead of the generic API rejection; existing products keep resolving), `TaxResolver` (find/create VAT tax by the order's rate + fiscal zone; the tax fiscal zone follows the `fiscal_zone_based_on` setting — company or client billing — even though the document *header* always carries the company fiscal zone, see `DocumentService::resolveTaxFiscalZone()`), `LineMapper` (WHMCS line type → reference/name/summary/discount + a generic `productName` for product creation, overridable via the `MoloniOnProductName` hook; folds promo lines into a discount %; hosting lines can take a per-product reference from the `custom_reference` product custom field), `PaymentResolver` (WHMCS gateway → Moloni payment method + payment line), `CurrencyResolver` (when the client currency differs from the company base currency, resolves the Moloni `currencyExchanges` pair so the document carries `currencyExchangeId`/`currencyExchangeExchange` and line/payment amounts are converted back to the base currency)
- **Api** (`src/MoloniOn/Api/`): `ApiClient` (native-cURL HTTP: `register()` (RFC 7591 dynamic client registration, public clients only) + OAuth grant/refresh (PKCE for a public client, unchanged pre-PKCE request for a legacy one) + GraphQL + `download()` for media/PDFs; inspects the HTTP status so a `401` becomes an `AuthException` (re-auth) and a `429`/`5xx` becomes a transient `ApiException` flagged `transient` — a transient failure during token refresh is rethrown, not read as a rejected refresh token, so the session survives outages instead of forcing re-login), `MoloniClient` (domain wrapper; `downloadMedia()` delegates to `ApiClient::download()`)
- **GraphQL** (`src/MoloniOn/GraphQL/`): one class per query/mutation extending `AbstractOperation`; GraphQL string in the `QUERY` constant, plus `operation()` + `variables($data)`
- **Models** (`src/MoloniOn/Models/`): `Order`, `Document`, `Config`, `Log`, `Auth` (extend `AbstractModel`); `Whmcs` reads native WHMCS tables (including `adminLanguage()` — the current admin's language from `tbladmins` via `$_SESSION['adminid']`, falling back to the system default language in `tblconfiguration` when the admin is on "Default"; this drives UI locale detection, see below)
- **Support** (`src/MoloniOn/Support/`): `Platform` (endpoints), `Pkce` (RFC 7636 code verifier/challenge generation for the public-client connect flow; framework-free), `Context` (per-request session/token/company), `Company` (company payload + feature permissions via `limits`; `getTimezone()` reads `timezone.name`), `Lang` (i18n; `boot()` resolves the admin locale to `pt`/`en`, tolerant of ISO codes and varied WHMCS language slugs — `pt`, `portuguese-pt`, `portugues`, …; see UI-locale detection below), `Template` (renderer), `Request` (typed view over the request superglobals, keeps `Dispatcher` testable), `FiscalZone` (code + countryId value object; centralises the `PT`/upper-case defaults), `LineInput` (billing fields of one document line: name/price/reference/summary/discount), `CurrencyExchange` (resolved exchange id + rate value object; `toBase()` converts an order-currency amount to the company base currency), `DocumentDate` (date strings sent to Moloni ON: `now()` = current instant in UTC with offset; `startOfDay()` = a `Y-m-d` WHMCS day as midnight in the company timezone from `company.timezone.name`, UTC fallback), `Paginator` (immutable page state — items + totals — for the list views; `PER_PAGE`=15, built via `fromSlice()` for in-memory lists or `paginate()` for DB queries), `Hooks` (custom extension points fired via WHMCS `run_hook()`; `filter()`/`doAction()`/`allows()`, no-op when `run_hook` is absent — see below)
- **Enums** (`src/MoloniOn/Enums/`): `DocumentType`, `DocumentStatus`, `ProductType`, `TaxType`, `TaxFiscalZoneType`
- **Facades** (`src/MoloniOn/Facades/`): `LoggerFacade`
- **Exceptions** (`src/MoloniOn/Exceptions/`): `MoloniException` base → `ApiException`, `DocumentException`, `AuthException`, `ValidationException`, `SkippedException` (order intentionally not billed, e.g. mass-payment invoice)

## Database tables (custom, `mod_moloni_on_*`)

Created by `src/MoloniOn/Database/Installer.php` on module activation.

- `mod_moloni_on_config` — key-value settings (document_type, document_status, document_set_id, auto_create, send_email, payment_method_id, measurement_unit_id, product_category_id, exemption_reason, fiscal_zone_based_on [company|billing] — this drives only the **line VAT** fiscal zone (via `TaxResolver`); the document *header* `fiscalZone` is **always** the company's own zone regardless of this setting, vat_field [client custom-field name for VAT], custom_reference [product custom-field name whose description is used as the Moloni reference for hosting lines, à la the classic plugin]). `payment_method_id` is the default payment method (dropdown from the `paymentMethods` query) used by `PaymentResolver` when a WHMCS gateway can't be matched to a Moloni method by name; payments are only attached to document types where `DocumentType::hasPayments()` is true. `send_email` e-mails the document to the customer after creation, but only once it is actually closed (via the `<type>SendMail` mutation); drafts and customers without an e-mail are skipped and logged, never fatal. The config page renders measurement_unit_id / product_category_id as dropdowns fetched live from Moloni ON (`measurementUnits` / root `productCategories` queries); exemption_reason is a dropdown of the company fiscal zone's predefined reason codes (from `company.fiscalZone.exemption.reasons`) when the zone defines them, else a free-text input. Document-line VAT is derived from each WHMCS order's tax rate via `TaxResolver`, not stored here. Any line that resolves to no VAT is automatically tax-exempt and carries the configured `exemption_reason` (there is no on/off toggle). Receipts and bills of lading were removed from the plugin entirely (not offered as document types).
- `mod_moloni_on_auth` — single-row OAuth2 session (client_id, client_secret, access_token, refresh_token, expiries, company_id). `client_secret` is empty for a public client registered via connect (PKCE), non-empty for a legacy developer-made API client
- `mod_moloni_on_orders` — order sync tracking (order_id, moloni_document_id, status, …)
- `mod_moloni_on_logs` — application logs (level, message, context, order_id, timestamp)
- `mod_moloni_on_documents` — created documents (order_id, order_total, invoice_id, invoice_date, invoice_status, invoice_total, value)

## UI pages (`templates/`)

`login.php` → `company.php` → dashboard: Orders (`orders.php`), Documents (`documents.php`), Discarded (`discarded.php`), Settings (`config.php`), Tools (`tools.php`), Logs (`logs.php`). The Orders page lists only orders whose WHMCS invoice is `Paid` (`Whmcs::ordersWithClients(…, paidOnly: true)`, joining `tblorders.invoiceid → tblinvoices.status='Paid'`), matching the classic plugin; the Discarded page keeps every discarded order regardless of invoice status so it stays revertable. All list pages paginate server-side at 15/page via `Support\Paginator` + `Blocks/pagination.php`. Reusable parts in `Blocks/`, Bootstrap modals in `Modals/`. Orders/documents/discarded show the order number as a link to the WHMCS admin order view (`$orderUrl` template helper) and the amount in the client's currency (`$money` helper; documents are enriched with order number + currency via `Whmcs::orderMetaByIds()`). Documents also link to the document on the Moloni ON site (`op=openDocument` → `DocumentService::documentViewUrl()`, built from `company.slug` + `documentType.apiCodePlural`).

**PDF download is two-step:** the `<type>GetPDFToken` query is rejected until the PDF has been exported, so `DocumentService::downloadPdf()` first calls `getDocument` and, when `pdfExport` is empty, runs the `<type>GetPDF` mutation (`CreateDocumentPdf`) and briefly waits before requesting the token. The `downloadPdf`/`openDocument` ops run after auth + company resolution so the API client has a token and company id.

## Extension hooks (`Support\Hooks`)

Custom WHMCS hook points integrators subscribe to with `add_hook()` in
`/includes/hooks/`. Fired via WHMCS `run_hook()`; each is a no-op when `run_hook`
is unavailable (unit tests / non-WHMCS). Three shapes: `filter()` (replace a
value, last non-empty return wins), `doAction()` (notify, return ignored),
`allows()` (veto — any callback returning `false` blocks).

| Hook constant | Name | Shape | When / payload |
|---|---|---|---|
| `PRODUCT_NAME` | `MoloniOnProductName` | filter (string) | Naming a product about to be **created** (ignored if it already exists). `type`, `reference`, `item`, `displayName`. |
| `BEFORE_CREATE_DOCUMENT` | `MoloniOnBeforeCreateDocument` | filter (payload array) | Amend the `<Type>Insert` before it is sent. `order_id`, `document_type`, `order`. |
| `AFTER_CREATE_DOCUMENT` | `MoloniOnAfterCreateDocument` | action | After create + persist. `order_id`, `document_id`, `document_type`, `total`, `status`. |
| `BEFORE_CLOSE_DOCUMENT` | `MoloniOnBeforeCloseDocument` | veto | Return `false` to keep a matched document a draft. `order_id`, `document_id`, `document_type`, `order_total`, `document_total`. |
| `AFTER_CLOSE_DOCUMENT` | `MoloniOnAfterCloseDocument` | action | After a document is closed. `order_id`, `document_id`, `document_type`. |
| `DOCUMENT_FAILED` | `MoloniOnDocumentFailed` | action | After document creation for an order failed. `order_id`, `document_type`, `error`. |

Filter callbacks receive the current value under `value` in `$vars`; return a
replacement (non-empty) to override, or `null` to leave it unchanged.

## Conventions

- **PHP 7.4+**, **PSR-12**, PSR-4 autoload for `MoloniOn\` → `src/MoloniOn/`. The
  namespace is `MoloniOn\` (not `Moloni\`) **on purpose**: the legacy Moloni PT
  WHMCS plugin also uses `Moloni\` with overlapping, incompatible class names
  (`Moloni\Facades\LoggerFacade`, `Moloni\Enums\DocumentType`, …). Two active
  addons both registering the same PSR-4 prefix collide — a shared FQCN resolves
  to whichever plugin loaded first — so this module uses a distinct root so both
  can run side by side. Never reintroduce a `Moloni\` symbol. See journal 041.
- **i18n**: no hardcoded UI strings — use `lang/en.php` and `lang/pt.php` (the module's own translation tables, keyed arrays consumed by `Support\Lang`). Portuguese addresses the user in the second person, informal ("tu"); system action results use neutral/passive phrasing (e.g. "Configurações guardadas.").
  - **UI-locale detection**: which of `en`/`pt` renders is decided by `Lang::boot(Whmcs::adminLanguage())` in `Dispatcher::dispatch()`. `Whmcs::adminLanguage()` returns the admin's language name from `tbladmins` (falling back to the system default in `tblconfiguration`); `Lang::boot()` maps it to `pt`/`en` via `isPortuguese()`, which matches the `portug` stem or a `pt` prefix. This deliberately tolerates non-standard WHMCS language slugs seen in the wild — e.g. `portugues` (no trailing "e"), `português`, `portuguese-pt` — since the exact name varies per install. (WHMCS's own `$vars['_lang']`/`$_ADDONLANG` marker mechanism was tried and rejected: it depends on shipping a file named for each possible admin-language slug, which breaks on custom slugs like `portugues`. See journals 043–045.) Adding a new UI language means adding a `lang/<code>.php` table and extending `isPortuguese()`-style detection.
- **Logging**: log all errors via `LogService`; no silent failures. Bulk operations continue past individual failures.
- **Security**: API key in Authorization header (never query string); HTTPS only; validate order IDs and document types; every state-changing `op` runs only by POST with a valid WHMCS CSRF token — `Dispatcher::dispatch()` drops any other `op` that arrives without a POST, except the read-only links in `Dispatcher::LINK_OPS` (`openDocument`, `downloadPdf`). Only add an op to that list if it changes nothing in the plugin.

## Commands

```bash
composer install      # dependencies
composer test         # PHPUnit (tests/Unit, tests/Feature)
composer lint         # PHP CodeSniffer (PSR-12)
composer lint:fix     # auto-fix style
composer build        # package addon -> dist/moloni_on.zip (always a fresh --no-dev install; ./build.sh --skip-install reuses vendor/)
```

CI: every push/PR runs `.github/workflows/ci.yml` (phpcs + PHPUnit on PHP 7.4/8.1/8.2); `v*` tags run `release.yml`, which re-runs those same phpcs + PHPUnit checks before building (so a tag on a red commit can't publish) and then builds + publishes the GitHub Release.

**No PHP locally** — this machine has no `php`/`composer` on PATH. Run tooling through Docker, e.g.
`docker run --rm -v "$PWD":/app -w /app composer:2 vendor/bin/phpunit` and
`... vendor/bin/phpcs --standard=phpcs.xml`. WHMCS classes (`WHMCS\Database\Capsule`,
`Illuminate\*`, `add_hook`) are only present inside a real WHMCS install, so unit tests
cover framework-independent classes (enums, Lang, GraphQL operations); `DispatcherTest` runs
the request routing against the minimal stand-ins in `tests/Stubs/`.

## Workflow notes

**Documentation is part of "done" — never merge a behaviour change without it.**

- **Always update the docs in the same change that creates or alters a behaviour.** Any
  change to structure, schema, data flow, config keys, services/classes, or module
  behaviour MUST update the affected planning docs ([CLAUDE.md](CLAUDE.md),
  [README.md](README.md), [ARCHITECTURE.md](ARCHITECTURE.md), [SETUP.md](SETUP.md)) in the
  same commit — keep them in sync, don't defer it. Pure internal refactors with no
  observable change still get a journal entry (below).
- **Always write a journal entry** as a new `.claude/journal/NNN_*.md` (next sequential
  number, `# YYYY-MM-DD — <title>` heading). This is mandatory for big changes
  (new features, refactors, schema/flow changes, dependency or auth changes); record what
  changed, why, and any decisions or things deliberately left undone. Journal entries are
  append-only history — add a new one, never rewrite past entries.
- Track progress against phases in [.claude/PROJECT_PLAN.md](.claude/PROJECT_PLAN.md).
