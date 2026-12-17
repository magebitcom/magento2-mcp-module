<p align="center">
  <img src="docs/header.svg" alt="Sample MCP session: an operator asks why a customer's order hasn't arrived; the AI calls three MCP tools and reports the order status, shipment progress, and customer history." width="100%">
</p>

<p align="center">
  <a href="https://packagist.org/packages/magebitcom/magento2-mcp-module"><img src="https://img.shields.io/packagist/v/magebitcom/magento2-mcp-module?label=version" alt="Latest version"></a>
  <a href="https://packagist.org/packages/magebitcom/magento2-mcp-module"><img src="https://img.shields.io/packagist/dt/magebitcom/magento2-mcp-module?label=installs" alt="Total installs"></a>
  <a href="https://github.com/magebitcom/magento2-mcp-module/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/magebitcom/magento2-mcp-module/ci.yml?branch=master&label=CI" alt="CI status"></a>
  <img src="https://img.shields.io/packagist/dependency-v/magebitcom/magento2-mcp-module/php" alt="PHP version">
  <img src="https://img.shields.io/badge/Magento-2.4.x-f26322?logo=magento&logoColor=white" alt="Magento 2.4.x">
  <a href="https://modelcontextprotocol.io/specification/2025-06-18"><img src="https://img.shields.io/badge/MCP-2025--03--26%20%7C%202025--06--18-6f42c1" alt="MCP protocol versions 2025-03-26 and 2025-06-18"></a>
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/magebitcom/magento2-mcp-module" alt="License"></a>
</p>

# Magento 2 MCP module

Extensible [Model Context Protocol](https://modelcontextprotocol.io/specification/2025-06-18) server for Magento 2. Connect your store to any MCP-compatible AI agent — read and mutate customer, product, CMS or sales data, fetch reports, manage configuration, and more.

The base module ships the transport, authentication, ACL, audit log, and tool registry, plus a small set of system tools for inspecting and refreshing the store. Domain-specific functionality lives in optional sub-modules listed below — you can also write your own.

## Contents

- [What the base module gives you](#what-the-base-module-gives-you)
- [Quick start](#quick-start)
- [Installation](#installation)
- [Sub-modules](#sub-modules)
  - [Order module — `Magebit_McpOrderTools`](#order-module--magebit_mcpordertools)
  - [Catalog module — `Magebit_McpCatalogTools`](#catalog-module--magebit_mcpcatalogtools)
  - [Customer module — `Magebit_McpCustomerTools`](#customer-module--magebit_mcpcustomertools)
  - [Inventory module — `Magebit_McpInventoryTools`](#inventory-module--magebit_mcpinventorytools)
  - [CMS module — `Magebit_McpCmsTools`](#cms-module--magebit_mcpcmstools)
  - [Marketing module — `Magebit_McpMarketingTools`](#marketing-module--magebit_mcpmarketingtools)
  - [Tax and currency module — `Magebit_McpTaxTools`](#tax-and-currency-module--magebit_mcptaxtools)
  - [Report module — `Magebit_McpReportTools`](#report-module--magebit_mcpreporttools)
  - [Google Analytics module — `Magebit_McpGoogleAnalyticsTools`](#google-analytics-module--magebit_mcpgoogleanalyticstools)
  - [Hyvä Commerce module — `Magebit_McpHyvaCommerceTools`](#hyvä-commerce-module--magebit_mcphyvacommercetools)
  - [Database module — `Magebit_McpDbTools`](#database-module--magebit_mcpdbtools)
- [Setup](#setup)
- [Managing tools](#managing-tools)
- [Configuration writing](#configuration-writing)
- [Connecting an AI agent](#connecting-an-ai-agent)
  - [Bearer token](#bearer-token)
  - [OAuth 2.1](#oauth-21)
- [Security](#security)
- [Extending](#extending)
- [Contributing](#contributing)

## What the base module gives you

- A `POST /mcp` JSON-RPC endpoint with bearer-token and OAuth 2.1 authentication
- Per-tool admin-role ACL and a two-layer write kill-switch
- A PII-redacting audit log with configurable retention
- Per-(admin, tool) rate limiting
- An origin allowlist with sensible defaults for major AI clients
- Core tools for the authenticated identity, cache types, indexers, store views, installed modules (`system.module.list`, for checking what the store actually supports before picking a tool), system configuration values and admin notifications
- Configuration writing (`system.config.set`), off by default and allowlist-only — see [Configuration writing](#configuration-writing)
- Scheduled-job diagnostics (`system.cron.status`), so the AI can answer "why didn't that run automatically?" — per-job last success/error, stuck-job detection, and per-group retention. Absent run history is not evidence a job never ran: Magento prunes successful cron rows aggressively (60 minutes by default), so `no_run_history` is normal for most of the day on any job that doesn't run every few minutes
- Read-only log diagnostics (`system.log.list` / `system.log.tail` / `system.log.grep`), so the AI can read `var/log` without shell access — basename-only, `.log` files only. Every read is bounded (line and match caps, a total byte budget) and never loads a whole file. Log lines routinely contain customer PII, tokens, or credentials, so grant the underlying tool ACLs to admin roles accordingly
- MCP prompt support (see examples in [Prompt/System](Prompt/System/) directory)

## Quick start

The fastest path from `composer require` to a connected AI is the interactive **[Quick Setup guide](https://magebit.com/magento-mcp)** — pick which AI you're using (Claude, ChatGPT, Cursor, Claude Code, or anything else MCP-compatible) and follow the per-client steps with copy-paste snippets and admin-screen screenshots.

Not connecting? The **[Connection Checker](https://magebitcom.github.io/magento2-mcp-module/quick-setup/diagnose.html)** probes your store's MCP endpoints from the browser and flags redirects, unreachable hosts and base-URL mismatches; the **[MCP Inspector guide](https://magebitcom.github.io/magento2-mcp-module/quick-setup/inspector.html)** walks you through verifying the OAuth sign-in and bearer-token access end to end.

For the long-form reference — every admin setting, the OAuth and bearer-token flows in detail, and the full tool catalog — see the [Wiki](https://github.com/magebitcom/magento2-mcp-module/wiki).

**Setting this up with an AI coding agent?** Point it at [docs/AGENTS.md](docs/AGENTS.md) — the same install written as a command-line-only runbook, with a verification step after each stage so the agent can tell whether it worked instead of guessing.

## Installation

```bash
composer require magebitcom/magento2-mcp-module
bin/magento module:enable Magebit_Mcp
bin/magento setup:upgrade
```

That gives you the server and its `system.*` tools, and nothing else.

### Installing everything at once

To get the server plus the catalog, CMS, customer, inventory, marketing, order, report and tax modules in one step, require the [suite meta-package](https://github.com/magebitcom/magento2-mcp-suite) instead of picking sub-modules by hand:

```bash
composer require magebitcom/magento2-mcp-suite
bin/magento setup:upgrade
```

The suite contains no code of its own — only a dependency list — so what it installs is nine ordinary Magento modules. That means you stop choosing your tool surface at `composer require` time and start choosing it in `app/etc/config.php`, where `1` is enabled and `0` is disabled:

```php
'modules' => [
    // ...
    'Magebit_Mcp' => 1,
    'Magebit_McpCatalogTools' => 1,
    'Magebit_McpCmsTools' => 1,
    'Magebit_McpCustomerTools' => 1,
    'Magebit_McpInventoryTools' => 1,
    'Magebit_McpMarketingTools' => 1,
    'Magebit_McpOrderTools' => 1,
    'Magebit_McpReportTools' => 0,
    'Magebit_McpTaxTools' => 0,
],
```

`bin/magento module:disable Magebit_McpReportTools` edits the same file. Because `config.php` is committed, this is how you give each environment a different tool surface from one install — full write access on staging, a narrower set in production.

Two caveats worth knowing:

- **`setup:upgrade` enables modules it has not seen before.** Adding the suite to an existing store lands all nine as `=> 1`. If some should be off, disable them in the same deploy, before the store serves traffic.
- **Disabling a module is a blunt instrument.** To keep one installed but hide individual tools, use **System → MCP → Tools** in the admin, which toggles a single tool at a time behind its own ACL resource.

The Google Analytics, Hyvä Commerce and database modules are deliberately **not** in the suite — the first needs a Google login and pulls in the Google SDKs, the second needs Hyvä Commerce, the third grants bulk database reads. All three are listed below and are one `composer require` away.

## Sub-modules

Each sub-module is published independently and depends on `Magebit_Mcp`. Install only the ones you need. After every `composer require` below, enable and rebuild Magento with:

```bash
bin/magento module:enable Magebit_Mcp<Name>Tools
bin/magento setup:upgrade
```

Every tool module — ours and third-party ones — carries the [`magebit-mcp-tools`](https://github.com/topics/magebit-mcp-tools) GitHub topic, so browsing that topic lists the full ecosystem, including modules not documented here.

### Order module — [`Magebit_McpOrderTools`](https://github.com/magebitcom/magento2-mcp-order-tools)
- Read and search orders, invoices, shipments, payments, order comments and credit memos
- Create invoices, shipments, shipment tracks, credit memos and order comments
- Cancel, hold or unhold orders

```bash
composer require magebitcom/magento2-mcp-order-tools
```

### Catalog module — [`Magebit_McpCatalogTools`](https://github.com/magebitcom/magento2-mcp-catalog-tools)
- Read and search products and categories
- Create, update or delete products
- Create, update or delete categories
- Set stock levels in bulk, and upload or manage product images

```bash
composer require magebitcom/magento2-mcp-catalog-tools
```

### Inventory module — [`Magebit_McpInventoryTools`](https://github.com/magebitcom/magento2-mcp-inventory-tools)
- Read sources, stocks and per-source quantities
- Report salable quantity and the reservations behind it
- Set or unassign quantities per (SKU, source) in bulk
- Manage sources, stocks, source links and website assignments
- Bulk assign, unassign and transfer inventory between sources

Requires Magento's Multi-Source Inventory. For a single-stock store,
`catalog.product.stock.set` in the catalog module is enough.

```bash
composer require magebitcom/magento2-mcp-inventory-tools
```

### Customer module — [`Magebit_McpCustomerTools`](https://github.com/magebitcom/magento2-mcp-customer-tools)
- Read or search customers, addresses and customer groups
- Fetch customer confirmation status
- Create, update or delete customers and addresses
- Trigger password reset or resend confirmation

```bash
composer require magebitcom/magento2-mcp-customer-tools
```

### CMS module — [`Magebit_McpCmsTools`](https://github.com/magebitcom/magento2-mcp-cms-tools)
- Read or search CMS pages and blocks
- Create, update or delete CMS pages and blocks

```bash
composer require magebitcom/magento2-mcp-cms-tools
```

### Marketing module — [`Magebit_McpMarketingTools`](https://github.com/magebitcom/magento2-mcp-marketing-tools)
- Read or search catalog rules, cart rules and coupons
- Delete, toggle and apply catalog and cart rules
- Generate or delete coupon codes

```bash
composer require magebitcom/magento2-mcp-marketing-tools
```

### Tax and currency module — [`Magebit_McpTaxTools`](https://github.com/magebitcom/magento2-mcp-tax-tools)
- Read or search tax rates, tax rules and tax classes
- Create, update or delete tax rates, rules and classes
- Read currency configuration (base, default and allowed currencies)
- Set currency exchange rates manually or import them from the configured service

```bash
composer require magebitcom/magento2-mcp-tax-tools
```

### Report module — [`Magebit_McpReportTools`](https://github.com/magebitcom/magento2-mcp-report-tools)
- Cart reports (products in cart, abandoned carts)
- Popular search queries and newsletter problems (bounces, send failures)
- Product reviews, review counts and average ratings
- Aggregated sales reports for orders, tax, invoices, shipments, refunds and coupons
- Customer reports (orders, totals, new customers, online visitors)
- Product reports (most viewed, bestsellers, low-stock, qty ordered, downloads)
- Dashboard summary (lifetime sales, average order, revenue for a period, recent orders, top search terms, top bestsellers)
- Refresh sales/customer/review statistics

```bash
composer require magebitcom/magento2-mcp-report-tools
```

### Google Analytics module — [`Magebit_McpGoogleAnalyticsTools`](https://github.com/magebitcom/magento2-mcp-google-analytics-tools)
- List Google Analytics accounts and GA4 properties for the connected Google account
- Inspect GA4 property details (name, currency, timezone, industry) and linked Google Ads accounts
- List a property's custom dimensions and metrics
- Run GA4 Data API reports — core, real-time (last 30 minutes) and funnel
- Read-only; authenticates to Google via OAuth with an encrypted refresh token

```bash
composer require magebitcom/magento2-mcp-google-analytics-tools
```

### Hyvä Commerce module — [`Magebit_McpHyvaCommerceTools`](https://github.com/magebitcom/magento2-mcp-hyva-commerce-tools)

> **Needs Hyvä Commerce 1.4.** Read its [README](https://github.com/magebitcom/magento2-mcp-hyva-commerce-tools#readme) before enabling it.

- Hyvä CMS pages and blocks: drafts, versions, schedules, publishing, translations and Page Builder migration
- Menu Builder menus, Form Builder forms, email and newsletter templates
- Store Credit balances, Linked Products groups and category product positions
- Media Gallery assets and images, Media Optimization
- Read-only AI Worker jobs, Advanced Admin Permissions and Admin Dashboard widgets

```bash
composer require magebitcom/magento2-mcp-hyva-commerce-tools
```

### Database module — [`Magebit_McpDbTools`](https://github.com/magebitcom/magento2-mcp-db-tools)

> **⚠️ Not a default install.** This module hands an MCP client bulk read access to your production database. Read its [README](https://github.com/magebitcom/magento2-mcp-db-tools#readme) in full before enabling it.

- One tool, `db.query`: a single guarded, read-only `SELECT` returned as JSON
- Off by default, and allowlist-only — with no tables allowlisted it refuses every query
- Credentials, sessions and config secrets are in a protected set that no allowlist entry can re-open
- Every table a statement names must be mapped to the admin ACL resource that reads it, so raw SQL reads no more than its caller could already reach in the admin UI; an unmapped table is refused

A read-only query is still bulk data extraction: the guard bounds the *shape* of a query and the *tables* it may name, not how sensitive the data behind them is. Allowlisting `sales_order` means the token holder can read every customer name, e-mail and phone number in the store — a processing decision under GDPR-style regimes, not a convenience one. Prefer the domain modules above, which expose the same data with a narrow ACL per tool and named arguments instead of an opaque SQL string; reach for `db.query` only when a question cannot be answered any other way.

```bash
composer require magebitcom/magento2-mcp-db-tools
```

## Setup

Configuration lives under **Stores → Configuration → Magebit → MCP Server**. Defaults are sensible for development; review every section before going to production.

| Setting | Default | Notes |
|---|---|---|
| **General → Enable MCP Server** | Yes | Master kill-switch. When off, every request returns HTTP 503 before authentication runs. |
| **General → Server Name** | `Magento MCP` | Advertised to MCP clients during the `initialize` handshake. |
| **General → Server Description** | empty | Optional free-text hint advertised alongside the server name. |
| **General → Allow Write Tools** | Yes | Global toggle. A token's per-row write flag is only honoured when this is on. |
| **General → Max Request Body (KB)** | `256` | Largest accepted `POST /mcp` body, clamped to 64–32768. Raise only if you upload product images through MCP — base64 inflates a file by about a third, so an 8 MB photo needs roughly `11000`. Your web server's own limit (nginx `client_max_body_size`, Apache `LimitRequestBody`) applies first and must be raised to match. |
| **Security → Allowed Origins** | localhost + Claude, ChatGPT, Gemini, Copilot, Grok and Perplexity | One origin per line. Trailing `*` is allowed. Tighten for production. |
| **Audit Log → Retention (days)** | `90` | Older rows are purged by the `magebit_mcp_audit_purge` cron. `0` disables purging. |
| **Rate Limiting → Enabled** | No | Caps `tools/call` requests per (admin, tool) per minute. Recommended for production. |
| **Rate Limiting → Requests Per Minute** | `60` | Used when rate limiting is enabled. |
| **OAuth 2.1 → Access Token Lifetime** | `3600` (1 hour) | |
| **OAuth 2.1 → Refresh Token Lifetime (days)** | `30` | |
| **OAuth 2.1 → Authorization Code Lifetime** | `60` (seconds) | Increase only for debugging. |
| **MCP Configuration Writer → Enable Configuration Writing** | No | Master switch for `system.config.set`. See [Configuration writing](#configuration-writing). |
| **MCP Configuration Writer → Allowed Paths** | empty | The only config paths `system.config.set` may write. Empty refuses every write. |

Every one of those settings is an ordinary Magento config path, so `bin/magento config:set` is an equivalent to clicking through the admin — useful for scripted installs and for AI agents doing the setup:

```bash
bin/magento config:set magebit_mcp/general/enabled 1
bin/magento config:set magebit_mcp/general/allow_writes 1
bin/magento config:set magebit_mcp/rate_limiting/enabled 1
bin/magento config:set magebit_mcp/audit/retention_days 90
bin/magento config:show magebit_mcp/general/enabled   # read one back
bin/magento cache:flush config
```

`magebit_mcp/security/allowed_origins` is a multi-line value, so it is easier to set in the admin than on the command line.

Five separate admin-role permissions gate the module so a token-manager role need not see the audit log and vice versa:

- `Magebit_Mcp::mcp_tokens` — create bearer tokens for your own admin user; list, revoke and delete any admin's tokens
  - `Magebit_Mcp::mcp_tokens_other_admins` — also create bearer tokens for other admin users. Even with it, the admin panel only creates a token for an admin user whose permissions the signed-in admin holds too, so a token never carries a permission its creator does not have. Without it the admin-user dropdown and the permission tree show only your own user. (`magebit:mcp:token:create` on the command line is not restricted: shell access is already full trust.)
- `Magebit_Mcp::mcp_oauth_clients` — manage OAuth clients
- `Magebit_Mcp::mcp_audit` — view the audit log
- `Magebit_Mcp::mcp_tool_management` — enable and disable individual tools, see [Managing tools](#managing-tools)
- `Magebit_Mcp::config` — change settings under *Stores → Configuration → Magebit → MCP Server*

Each MCP tool is also gated by its own admin-role permission under `Magebit_Mcp::tools`. Restrict admins to the subset they should be able to drive. MCP permission checks give the answer the admin panel gives the same admin user, including extensions that change it (with Hyvä Advanced Admin Permissions: every role the user holds, restrictive roles and expiring grants).

## Managing tools

**System → MCP → Tools** lists every registered tool with an Enable/Disable action, gated by the `Magebit_Mcp::mcp_tool_management` permission — separate from the per-tool ACLs under `Magebit_Mcp::tools`, so a role can manage which tools are available without being able to drive any of them itself.

Disabling a tool is indistinguishable on the wire from the tool never having existed: it drops out of `tools/list`, and a `tools/call` for it returns the same `-32010 TOOL_NOT_FOUND` error, with the same message, that an unregistered tool name would produce. This is deliberate — probing the tool surface tells a client nothing about which tools exist but are switched off. The guarantee covers that surface only: a prompt body that names a tool goes on naming it whether or not the tool is currently disabled.

The disabled set is stored as a newline-separated list of tool names at `magebit_mcp/tools/disabled` (default/global scope). It is written only from the Tools page, not exposed as a field under *Stores → Configuration*, and `system.config.get` refuses to read it back — the whole `magebit_mcp/*` section is off limits to the config reader, just as it is to the writer.

`bin/magento magebit:mcp:tools:list` deliberately keeps listing disabled tools: it reports what the installed modules register, and the switch governs what the MCP endpoint serves, not what an operator on the command line can see.

## Configuration writing

`system.config.set` writes a single store-configuration value. It is the only tool that can change how the store behaves without touching the catalog, so it is gated more tightly than anything else in the module.

**Both write layers still apply first.** Like every write tool it needs *General → Allow Write Tools* **and** the calling token's own write flag, plus the `Magebit_Mcp::tool_system_config_set` ACL on the admin role behind the token. On top of that:

| Gate | Where | Effect |
|---|---|---|
| **Enable Configuration Writing** | *MCP Configuration Writer → Enable* | Off by default. Off means every call is refused. |
| **Allowed Paths** | *MCP Configuration Writer → Allowed Paths* | Exact paths, one per line, no wildcards. **Empty refuses every write** — enabling the tool and choosing what it may change are two separate decisions. |
| **Protected set** | code (DI), not admin config | Refused whatever the allowlist says. |
| **`system.xml` field** | Magento's own config structure | A path with no field declared in `system.xml` is refused. |
| **Section ACL** | the target section's own `<resource>` | The admin role behind the token must also hold the permission that guards that section in the admin UI. A section that declares no `<resource>` is refused outright — the admin UI refuses to save it for every role, so the tool does too. |

The write itself goes through Magento's admin save path, so the field's backend model, validation and cache invalidation run exactly as they would in *Stores → Configuration*. The result and the audit row both carry the previous value, which is the only undo trail a config change gets. As in the admin UI, Magento commits the row *before* it dispatches the section's `admin_system_config_changed_section_*` observers, so an observer that fails is reported as a tool error against a value that was in fact written.

**The protected set** is `admin/*`, `payment/*` (including Magento_Paypal's `payment_<country>` alias sections), `web/secure/*`, `web/unsecure/*`, `system/*`, `dev/*`, `oauth/*` and `magebit_mcp/*`. It lives in `di.xml`, not in store configuration, so weakening it takes filesystem write access plus `bin/magento setup:di:compile` — neither an admin session nor the MCP surface itself can widen it. `magebit_mcp/*` is on the list for exactly that reason: without it the tool would be a one-call privilege escalation, able to add paths to its own allowlist or flip *Allow Write Tools*.

Password, encrypted and obscured fields are refused as well, as are file- and image-upload fields (a plain value would be discarded by the field's backend model while the save still reported success), paths whose `system.xml` field stores its value somewhere else (`<config_path>`) and paths pinned in `app/etc/env.php` or by a `CONFIG__*` environment variable — the last two would report a change Magento silently skipped.

**Not everything in `core_config_data` is writable, by design.** A stock install declares roughly 11,000 field paths and the gates above refuse the great majority of them, whatever the allowlist says: most store their value under a different `<config_path>`, are not declared in `system.xml` at all, or are a password, an obscured value or a file upload. Allowlisting such a path does not help — the refusal is not the allowlist's. The most common surprise is the `design/*` family (`design/header/logo_alt`, `design/head/default_title`, …): those are Design Configuration entries under *Content → Design → Configuration*, not `system.xml` fields, so they are refused as undeclared. Use the admin UI for them.

**Reading follows the admin panel.** `system.config.get` reads only settings that a field under *Stores → Configuration* stores, and needs what the admin panel needs to show them: the `Magento_Config::config` permission plus the permission of the configuration section that declares the field (every such section, when several fields store the same path). A path no field declares, or one in a section without a permission, is refused with `-32004`, as is a path outside the role's sections. Values whose field is a password or encrypted, or whose path looks like a credential (`password`, `secret`, `token`, `bearer`, `credential`, `license`, a last segment `key` or `…_key`, and similar), come back as `forbidden: true`. It returns the *effective* value, merged from `config.xml` module defaults, so a path with no `core_config_data` row still reports a value. Reading the same path straight from the database, or with `bin/magento config:show`, returns nothing — that difference is expected and does not mean the setting is unset.

## Connecting an AI agent

Two authentication paths. Bearer tokens are simplest; OAuth 2.1 is the right choice for hosted MCP clients (Claude, ChatGPT) that ask the operator to consent.

### Bearer token

Mint a token from the CLI (or from **System → MCP → Connections** in the admin):

```bash
bin/magento magebit:mcp:token:create \
  --admin-user <username> \
  --name "<label>" \
  [--allow-writes] \
  [--expires "+30 days"] \
  [-s <tool_name>] [-s <tool_name>]
```

The plaintext is printed once and is never recoverable afterwards — store it securely. `-s` takes the tool name `tools/list` shows (`catalog_product_list`) or its dotted form (`catalog.product.list`); both are stored as the dotted name, and a name that matches no tool fails the command without creating a token. Manage tokens with:

```bash
bin/magento magebit:mcp:token:list [-u <username>]
bin/magento magebit:mcp:token:revoke <id>   # day-to-day; preserves the audit trail
bin/magento magebit:mcp:token:delete <id>   # hard-delete
```

Configure your MCP client with:

| Setting | Value |
|---|---|
| URL | `https://<your-store>/mcp` |
| Authorization header | `Bearer <token>` |

### OAuth 2.1

Register a client from the CLI (or under **System → MCP → OAuth Clients** in the admin):

```bash
# Known AI clients come as presets, which fill in the name and redirect URI
bin/magento magebit:mcp:oauth:client:create --list-presets
bin/magento magebit:mcp:oauth:client:create --preset claude_web --allow-all-tools

# Or spell it out
bin/magento magebit:mcp:oauth:client:create \
  --name "<label>" \
  --redirect-uri "https://<client-callback>" \
  --tool catalog.product.list --tool sales.order.get
```

Pick the tool surface with repeated `--tool` flags, or `--allow-all-tools` to also cover tools installed later. `--auth-mode shared --service-admin-user <username>` pins every consent to one admin instead of letting each admin authorize for themselves; in the default personal mode, `--allowed-admin-user` / `--allowed-admin-role` narrow who may consent at all. Add `--disabled` to register a client without switching it on.

The client secret is printed once and is never recoverable afterwards — only its hash is stored. Manage clients with:

```bash
bin/magento magebit:mcp:oauth:client:list
bin/magento magebit:mcp:oauth:client:set-status <id> --disabled   # also revokes its live tokens
bin/magento magebit:mcp:oauth:client:set-status <id> --enabled
bin/magento magebit:mcp:oauth:client:rotate-secret <id> [--revoke-tokens]
bin/magento magebit:mcp:oauth:client:delete <id> [--keep-tokens]
```

Worth knowing about refresh and revocation. A refresh applies the client's current settings: when an admin narrows the client's tools or its allowed admin users, the next refresh narrows the connection's tools to match (it never widens them) or is refused with `invalid_grant` when nothing is left or the admin is no longer allowed. Revoking an OAuth access token, by any path (the admin grid or mass action, `magebit:mcp:token:revoke`, a client-wide revoke, or the `rotate` re-authorisation behaviour), ends the connection: the refresh token paired with it is refused with `invalid_grant`, also after the client is enabled again or its secret is rotated, so the client has to re-authorise. Disabling a client blocks new grants, and the access tokens it already issued are refused on their next request because `/mcp` checks the client's disabled flag; `set-status --disabled` also revokes them, so they stay dead if the client is enabled again. Deleting a client, from the admin panel or the CLI, revokes its access tokens first, because the foreign key only clears the token's link to the client and would otherwise leave the token working. Only the CLI's `delete --keep-tokens` skips this and leaves them valid until they expire.

The module exposes:

| Endpoint | Purpose |
|---|---|
| `GET /.well-known/oauth-protected-resource/mcp` | Protected-resource metadata (RFC 9728). |
| `GET /.well-known/oauth-protected-resource` | The same protected-resource metadata, without the `/mcp` suffix. |
| `GET /.well-known/oauth-authorization-server/mcp` | Authorization-server metadata (RFC 8414). Its issuer is `https://<your-store>/mcp`. |
| `GET /mcp/.well-known/oauth-authorization-server` | The same document, for clients that put `.well-known` after the issuer path. |
| `GET /.well-known/oauth-authorization-server` | The same document with the store root as its issuer, still answering under the older root URL. |
| `GET\|POST /mcp/oauth/authorize` | Interactive consent screen. Requires admin sign-in. |
| `POST /mcp/oauth/token` | Token endpoint (`authorization_code` and `refresh_token` grants). |

If another OAuth application on the same domain already answers at `/.well-known/oauth-authorization-server`, the two no longer collide. This server keeps its own copy one level down, at `/.well-known/oauth-authorization-server/mcp`, and sends clients there: the protected-resource document names `https://<your-store>/mcp` as the authorization server, and clients follow whatever it names. The plain root URL still answers as well, so a client that saved the old root address keeps working. If your store's base URL has a path, such as `https://example.com/lv/`, the older `/.well-known/oauth-authorization-server/lv` address keeps answering too. Any other suffix returns a JSON 404. Most clients re-check the address on their own, though, so after upgrading a connected client may ask an admin to approve it one more time.

Two scopes are advertised:

- `mcp:read` — invoke read-only tools
- `mcp:write` — also invoke write tools (still subject to the global write toggle)

Each OAuth client has its own scope cap and the consenting admin can narrow further at the consent screen. OAuth-issued tokens land in the same Connections list as bearer tokens, so you manage and revoke them in one place.

## Security

- **Two authentication paths.** Bearer tokens issued by an admin, and OAuth 2.1 with mandatory PKCE.
- **Origin allowlist.** Configurable; defaults cover only loopback and the major AI surfaces. Tighten for production.
- **Per-tool admin-role ACL.** Every tool resolves through Magento's standard role permissions — MCP can never do what the admin UI would forbid.
- **Two-layer write gating.** Write tools require the global *Allow write tools* toggle *and* a per-token (or per-OAuth-scope) write flag.
- **Allowlisted configuration writing.** `system.config.set` is off by default and can only write the exact paths an admin lists; a protected set defined in code — including the module's own settings — is refused whatever the allowlist says. See [Configuration writing](#configuration-writing).
- **No raw SQL in the base module.** `db.query` ships only in the separately installed [`Magebit_McpDbTools`](#database-module--magebit_mcpdbtools), which is off by default and allowlist-only. Nothing in the base module or the domain sub-modules accepts an SQL string.
- **Confirmation hint for destructive tools.** Write tools may flag themselves as requiring confirmation; clients that support it (e.g. Claude Desktop) prompt the operator.
- **Per-(admin, tool) rate limiter.** Off by default; recommended for production.
- **Audit log.** Every request is recorded — even unauthenticated attempts. Argument values are PII-redacted before storage. The one exception is the `server/discover` probe newer MCP clients send before `initialize`: its expected `-32601` answer is not written, so it does not count as an error. The tool column holds the dotted canonical name (`catalog.product.list`) whichever form the client sent, refused calls included; only a name that matches no tool is stored as sent.
- **Separated admin permissions.** Token management, OAuth-client management, audit-log viewing, tool management and module configuration are five distinct ACLs.

If you discover a security issue, please report it privately to [info@magebit.com](mailto:info@magebit.com) rather than opening a public issue.

## Extending

Write your own tools and prompts by implementing `Magebit\Mcp\Api\ToolInterface` (or `PromptInterface`) and registering them via `di.xml`. The sub-modules listed above are full worked examples.

The contract surface is:

1. Implement `Magebit\Mcp\Api\ToolInterface` and declare an ACL resource for the tool. By convention, dots in the tool name become underscores in the ACL id (`catalog.product.get` → `Vendor_Module::mcp_tool_catalog_product_get`).
2. Register the tool in `di.xml` under `Magebit\Mcp\Model\Tool\ToolRegistry`. The DI key must match the tool's `getName()` and conform to `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`.
3. For write tools that wrap a Magento service contract, optionally implement `Magebit\Mcp\Api\UnderlyingAclAwareInterface` so the dispatcher also enforces the equivalent admin-UI permission. `tools/list` applies the same check, so a role that lacks the underlying permission is never offered the tool.
4. If the tool needs an optional module, implement `Magebit\Mcp\Api\AvailabilityAwareInterface`; while `isAvailable()` is false the tool is hidden and answers `-32010` like an unregistered one.
5. If `execute()` finds that the caller may not act on the entity (for example it is outside the admin's store scope), throw `Magebit\Mcp\Exception\ForbiddenException`. It answers `-32004 FORBIDDEN` with your message and `error.data`. Use a soft error (`isError: true`) for anything else.
6. Run `bin/magento magebit:mcp:tools:validate-acl` to confirm every tool's ACL resource resolves. It also warns about underlying resources that do not resolve on this install — those tools stay hidden from `tools/list` for every role.

Publishing your module? Add the [`magebit-mcp-tools`](https://github.com/topics/magebit-mcp-tools) topic to its GitHub repository so it turns up alongside the rest of the ecosystem.

See [docs/EXTENDING.md](docs/EXTENDING.md) for the full contract, the schema-builder DSL, schema presets, the field-resolver pattern, lifecycle events, and a complete worked example.

## Contributing

Found a bug, have a feature suggestion or want to help? Contributions are very welcome — open an issue or pull request on GitHub.

---

![Magebit](https://github.com/user-attachments/assets/cdc904ce-e839-40a0-a86f-792f7ab7961f)

Magebit - Full-service e-commerce agency

[magebit.com](https://magebit.com)
