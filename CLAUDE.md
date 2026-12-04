# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this module is

Magento 2 implementation of the Model Context Protocol (MCP, spec version `2025-06-18`). Ships the **transport, auth, ACL, audit, and tool registry** — a single `POST /mcp` endpoint that speaks JSON-RPC 2.0 over HTTP with bearer auth. Domain tools live in satellite modules (`Magebit_McpOrderTools`, `Magebit_McpCatalogTools`, `Magebit_McpCustomerTools`, `Magebit_McpCmsTools`, `Magebit_McpMarketingTools`, `Magebit_McpTaxTools`, `Magebit_McpReportTools`, `Magebit_McpGoogleAnalyticsTools`, `Magebit_McpHyvaCommerceTools`, and `Magebit_McpDbTools` — the last one ships raw read-only SQL, is off by default, and is the canonical `ContextualAclAwareInterface` consumer); this repo ships its own set of 23 core `system.*` tools — store/config info, cache and indexer control, admin notifications, connection identity (`system.whoami`), scheduled-job diagnostics (`system.cron.status`), background-job follow-up (`system.job.get` / `system.job.list` / `system.job.cancel` / `system.job.resume`), read-only log access (`system.log.list` / `system.log.tail` / `system.log.grep`), and allowlisted config writing (`system.config.set`).

The repo is checked out as a Magento module at `app/code/Magebit/Mcp`. The Magento root is `/var/www/demo` — Composer, `bin/magento`, and `vendor/bin/*` all run from there, not from this directory. Read the root `README.md` for protocol-level detail and client-onboarding snippets — this file complements it with architecture and workflow notes.

## Commands

All commands run from the Magento root (`/var/www/demo`).

```bash
# Enable / rebuild after XML or DI changes
bin/magento module:enable Magebit_Mcp
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush

# Module-specific CLI
bin/magento magebit:mcp:tools:list            # Every registered tool, ACL, write mode
bin/magento magebit:mcp:tools:validate        # CI gate: ACLs resolve, names match regex, no dotted names in text, bulk contract (alias: validate-acl)
bin/magento magebit:mcp:token:create --admin-user=<u> --name='<label>'
bin/magento magebit:mcp:token:{list,revoke,delete}
bin/magento magebit:mcp:job:list [--state=running] [--admin-user-id=<id>]   # background jobs of every admin
bin/magento magebit:mcp:job:cancel <job-id>... | --all-open                  # stop jobs without an MCP client
bin/magento magebit:mcp:oauth:client:create --preset=claude_web --allow-all-tools
bin/magento magebit:mcp:oauth:client:{list,rotate-secret,set-status,delete}

# Static analysis — PHPStan level 9 on this module
vendor/bin/phpstan analyse app/code/Magebit/Mcp -c app/code/Magebit/Mcp/phpstan.neon

# Unit tests (module-scoped)
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Magebit/Mcp/Test/Unit
# Single test class
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Magebit/Mcp/Test/Unit/Model/JsonRpc/DispatcherTest.php
# Single method
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist --filter testDispatchMethodNotFound app/code/Magebit/Mcp/Test/Unit/Model/JsonRpc/DispatcherTest.php
```

Local smoke-testing via MCP Inspector: see `dev/inspector/README.md`. For self-signed `*.docker` hostnames the Inspector needs `NODE_TLS_REJECT_UNAUTHORIZED=0` per-process.

## Request pipeline (Controller/Index/Index.php)

Every `POST /mcp` runs this fixed sequence. Every stage has an audit row flushed from the `finally` block — unauthenticated attempts leave a trail; the only exception is a `server/discover` probe answered `-32601`, which is not written:

1. **Origin header** — `Model/Validator/OriginValidator`, DNS-rebinding defense, allowlist in store config.
2. **Bearer auth** — `Model/Auth/TokenAuthenticator`. 401 + `WWW-Authenticate: Bearer` on failure. Tokens are HMAC-SHA256 hashed at rest (keyed by the install's `crypt/key`). A token is refused when its admin user is deleted, inactive or locked (`admin_user.lock_expires` in the future, `Model/Auth/AdminLock`); jobs are refused the same way.
3. **Body parse** — JSON-RPC envelope. Body capped at 256 KiB (`MAX_BODY_BYTES`) so unauthenticated attackers can't OOM the FPM worker pre-auth.
4. **`Mcp-Protocol-Version` header** — `Model/Validator/ProtocolVersionValidator` (required on every request *after* `initialize`; tolerates folded duplicates).
5. **Dispatch** — `Model/JsonRpc/Dispatcher` routes by method to the DI-registered handler, passing `AuthenticatedContext`.
6. **Audit** — `Model/AuditLog/AuditLogger` writes the row; `PiiRedactor` replaces sensitive fields with 16-char HMAC fingerprints keyed by `crypt/key` before write. This happens even on auth failure.

The controller bypasses layout and writes directly to the HTTP response. It implements `CsrfAwareActionInterface` to opt out of Magento's form-key CSRF — bearer auth is the CSRF gate.

## Prompts

In addition to Tools, the module ships the MCP **Prompts** primitive — a `/`-menu of pre-built workflows that surface in clients like Claude Web / Claude Desktop. Resources are intentionally not implemented (their unique value is subscriptions, which need streaming transport).

**Architecture mirrors Tools:** `Api/PromptInterface` declares the contract, `Model/Prompt/PromptRegistry` is a DI-array registry validating that the di.xml key matches `getName()` (regex same as tools), and `etc/di.xml` registers each prompt under its canonical name. Satellite modules wire their own prompts the same way.

**Handlers:** `Model/JsonRpc/Handler/PromptsListHandler` and `…/PromptsGetHandler` serve `prompts/list` and `prompts/get`. The list handler filters out write-requiring prompts when either `magebit_mcp/general/allow_writes` or the token's own `allow_writes` is off — the menu never offers an option that `prompts/get` would just reject. `Model/Prompt/PromptRenderer` does dumb `{{argument_name}}` substitution; missing required args raise `INVALID_PARAMS` before reaching the renderer, missing optional args substitute to empty string.

**Audit:** `prompts/get` writes one row to `magebit_mcp_audit_log` with `method='prompts/get'` and `prompt_name=<name>` (new column added to the schema). Argument values flow through the same `PiiRedactor` pass as tool arguments.

**Audience constraint:** every user-facing string on a prompt — `getTitle()`, `getDescription()`, *and the LLM-generated response the body elicits* — targets the store owner, not a Magento dev. Bodies explicitly tell the LLM to translate jargon ("cache disabled" → "page speed feature turned off", etc.). Tool names inside prompt bodies stay technical because they're LLM-facing, not user-facing.

**Shipped prompts** (under `Magebit\Mcp\Prompt\System\`):
- `system.health_check` — "Is my store healthy?". Walks `system.cache.list`, `system.index.list`, `system.notification.list`. Read-only.
- `system.refresh_after_edit` — "I just made changes — make them visible". Calls `system.cache.flush` then `system.index.reindex` per stale indexer. **Write-gated.**
- `system.list_stores` — "Show me my stores". Calls `system.store.list`. Read-only.
- `system.find_setting` — "Find a setting". Takes a `query` argument; maps natural-language description to a config path then calls `system.config.get`. Read-only. `system.config.get` needs `Magento_Config::config` (underlying ACL) and every declaring section's `<resource>` (contextual ACL via `Model/Config/ConfigReadAcl`, which is DI-wired to `AdminhtmlLazy`); a path no system.xml field stores, or a section without a resource, is refused in `execute()` with `ForbiddenException`.

The `initialize` handler advertises both `tools` and `prompts: { listChanged: false }` in the capabilities block. The error code `-32016 PROMPT_NOT_FOUND` was added; next free is `-32017`.

## OAuth 2.1 authorization server

The module also ships an OAuth 2.1 + PKCE authorization server at `/mcp/oauth/*`:

- `GET /mcp/oauth/protectedresourcemetadata` — RFC 9728. Advertised by `WWW-Authenticate` on every 401.
- `GET /mcp/oauth/authorizationservermetadata` — RFC 8414. Lists endpoints + supported grants.
- `GET|POST /mcp/oauth/authorize` — interactive consent screen. Requires Magento admin session.
- `POST /mcp/oauth/token` — `authorization_code` and `refresh_token` grants. Parameters are read from the form body only (client credentials also from HTTP Basic), never from the query string.

Issued access tokens are written to `magebit_mcp_token` with `oauth_client_id` set, so the bearer pipeline (`TokenAuthenticator`) doesn't change. Refresh tokens live in their own table with revoke-on-use rotation; `RefreshTokenRotator` refuses a refresh whose paired access token is revoked (any revoke path), so revoking a connection also ends its refresh chain.

**Scope catalog (`Model/OAuth/Scope`):** two scopes — `mcp:read` (read tools) and `mcp:write` (also enables write tools). Advertised in `scopes_supported` on both metadata endpoints. The OAuth `scope` parameter flows through every step:

1. **Authorize endpoint** (`Controller/OAuth/Authorize.php`) — `ScopeValidator::parse` rejects unknown values; `validateAgainstClient` rejects requests that exceed the client's per-row `allowed_scopes_json` cap with `error=invalid_scope`. Missing/empty scope defaults to `mcp:read` (RFC 6749 §3.3).
2. **Consent screen** (`view/adminhtml/templates/oauth/authorize/consent.phtml`) — renders one checkbox per requested scope, all pre-ticked; the admin can untick scopes to issue a narrower token. Submitting nothing = deny.
3. **Auth-code → access-token exchange** (`Controller/OAuth/Token.php`) — derives `allow_writes` from `Scope::WRITE` membership in the granted scope set; `granted_scope` (varchar 255 on `magebit_mcp_token`) carries the canonical space-separated string.
4. **Refresh** (`Model/OAuth/RefreshTokenRotator.php`) — replays `granted_scope` and `allow_writes` from the rotated access token onto the new pair, so scope persists across rotation. It refuses an inactive or locked admin with `invalid_grant` without revoking anything (the same refresh works again once the admin is reactivated or the lock has passed), then re-runs `AdminAuthorizationGate` for the token's admin and narrows the tool list to the client's current cap (a literal cap turns a wildcard grant into the cap's registered tools); a refresh that would leave no tool, or whose admin the client no longer allows, is refused with `invalid_grant`. Refresh never widens a grant, and clears `allow_writes` when a literal grant is left with no write tool.

**Per-client cap:** `magebit_mcp_oauth_client.allowed_scopes_json` is the upper bound a client may request. NULL on the column (legacy rows) is interpreted as `[mcp:read]` for backwards compat — admins must explicitly tick `mcp:write` on the OAuth Clients edit form before a client can request write scope.

**Grant drift (visibility only):** `Model/OAuth/GrantDrift` lists, per live literal token, the tools re-authorising would add: `ConsentOfferedTools::forAdmin()` for its admin, narrowed to the OAuth client's cap and, on a read-only token, to read tools, minus the grant (job tools never count; a missing or disabled client means no drift); the tokens grid's **Grant** column (`Ui/Component/Listing/Column/TokenScopes`) shows it, and the admin notice `Model/System/Message/GrantDriftNotice` shows the count (read in id-keyset pages of 500 with only the needed columns, `TokenRepository::getActiveWithLiteralGrantPages()`), cached by `Model/OAuth/GrantDriftCache` (1 h) and cleared in `TokenRepository` on every issue, revoke and delete and in `ClientRepository::save()`. Grants are never widened (refresh only narrows them to the client's cap). **Offered at grant:** `offered_tools_json` on the auth code and the token records what the grant was offered (`ToolGrantResolver::offeredTools()` at consent, copied by the code exchange and by `RefreshTokenRotator`; `ConsentOfferedTools::forAdmin()` for personal tokens from admin Save and `token:create`), and `GrantDrift` then also skips tools in that record, so only tools offered since count; NULL (rows from before 2.0) keeps the old rule, and `[]` is a record.

Tables: `magebit_mcp_oauth_client`, `magebit_mcp_oauth_auth_code`, `magebit_mcp_oauth_refresh_token`. Cleanup cron: `magebit_mcp_purge_oauth` (daily 04:00).

Admin UI: System → MCP → OAuth Clients (separate ACL `Magebit_Mcp::mcp_oauth_clients`). The same CRUD is on the CLI as `magebit:mcp:oauth:client:*` — `Console/Command/OAuthClient*Command`. Both paths share `Model/OAuth/ClientCredentialIssuer` and `Model/OAuth/AuthorizationOptionsValidator`, so a misconfiguration is refused identically either way.

A disabled client's tokens are refused on the next request (`TokenAuthenticator` checks the client's disabled flag); `set-status --disabled` also revokes them so they stay dead if the client is re-enabled. `delete` (admin panel and CLI) revokes them first, because the FK (`ON DELETE SET NULL`) alone would leave them working; only CLI `--keep-tokens` skips this. `rotate-secret` deliberately does not, so a client can pick up a new secret without an outage; pass `--revoke-tokens` when the old one may have leaked.

`docs/AGENTS.md` is the agent-facing setup runbook — CLI-only, with a verification step per stage. Keep it in sync when a setup-relevant command or config path changes.

## Core extensibility surface

Satellite modules must reuse these contracts — never duplicate them.

- **`Api/ToolInterface`** — every MCP tool. Registered by DI array into `Model/Tool/ToolRegistry`. The registry validates at construction that the di.xml key matches `getName()` and matches `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`. Duplicates fail `setup:di:compile`.
- **`Api/UnderlyingAclAwareInterface`** — opt-in second ACL check. If a tool wraps a Magento service contract (e.g. an invoice-create tool wrapping `InvoiceOrderInterface`), return the underlying Magento admin-UI resource here. `ToolsCallHandler` then enforces *both* the MCP-specific ACL AND the admin-UI ACL, and `ToolsListHandler` filters `tools/list` on both so a role is never offered a tool it cannot call. Invariant: "MCP cannot do what the admin UI cannot." A resource that isn't in the merged ACL tree makes the tool unavailable (`Model/Tool/ToolAvailability`): hidden from `tools/list` and answered `-32010` for every role — `magebit:mcp:tools:validate-acl` warns about those.
- **`Api/AvailabilityAwareInterface`** — opt-in for tools that need an optional module; while `isAvailable()` is false, `ToolAvailability` treats the tool as unregistered (hidden, `-32010`), before scope and ACL checks.
- **`Api/ContextualAclAwareInterface`** — third ACL check for tools whose required Magento resource depends on the call arguments (e.g. a config writer needing the target section's own `<resource>`). Returns a list; every entry must pass. Resolved *before* schema validation, so implementations must tolerate malformed arguments and return `[]` when nothing can be determined. Fail-closed: a throw, a blank entry, or a non-string entry is a `-32004` denial with its own message (never an internal error).
- **`Exception/ForbiddenException`** — thrown from `execute()` for a run-time scope or permission refusal. `ToolsCallHandler` answers `-32004` with `getData()` as `error.data`, audits it like the pre-execution gates and does not log it.
- **`Api/FieldResolverInterface`** — marker for the field-resolver pattern used by satellite read tools. Each resolver owns a named slice of the response (`totals`, `items`, …). `Model/Util/ResolverPipeline` walks heterogeneous resolver arrays and orders them by `getSortOrder()` (default 100). Satellites define entity-typed sub-interfaces (`OrderFieldResolverInterface` etc.); the pipeline only needs the marker.
- **`Api/ToolRegistryInterface`** / **`ToolResultInterface`** — registry + result envelope.
- **Events `magebit_mcp_tool_call_before` / `_after`** — cross-cutting concerns (result masking, custom audit sinks, bespoke throttling on top of the shipped limiter). Params are read-only; arguments have already been redacted for audit when the event fires, so mutating them desyncs the audit row from what ran.

For DI wiring and a full worked example see `docs/EXTENDING.md`.

## Bulk tools and jobs

- **`Api/BulkToolInterface`** extends `ToolDescriptorInterface` + `UnderlyingAclAwareInterface` (not `ToolInterface`). A module registers it in the same `ToolRegistry` `tools` array; `Model/Tool/Bulk/BulkToolAdapter` wraps it, `BulkSchemaFactory` builds the `items[]`/`dry_run` schema, `BulkExecutor` runs the items and `BatchResult` is the envelope (`summary` + `results`; `isError` only when every item failed; `structuredContent`/`outputSchema` only on protocol `2025-06-18`). Item exceptions: `ForbiddenException` → FORBIDDEN, `LocalizedException` → ITEM_FAILED with its message, anything else → ITEM_FAILED "Item failed." plus a log entry.
- **Optional interfaces:** `BulkToolLifecycleInterface` (`beforeBatch` / `afterBatch`; on a resume `beforeBatch` gets all items, `afterBatch` only that run's results) and `BulkContextualAclAwareInterface` (per-item ACL; `''` or a throw refuses the item), and `BulkItemAuditInterface` (per-item audit detail: `BulkExecutor` hands each processed item's detail to a bounded `Model/Tool/Bulk/ItemAuditCollector`, which the adapter and `JobRunner` add to the audit summary as `items[]`; `AuditLogger` gives `result_summary_json` a 32 KiB budget, keeps every entry and cuts long strings instead (`Model/AuditLog/ItemDetailTrimmer`: non-`ok` items first, then applied items, `previous` last, and a string whose cut marker would be longer stays whole; the collector also evicts non-`ok` entries to make room for applied ones and then lowers the string limit its applied entries share, so no applied item is left out for the size of another), leaving entries out with `items_truncated` only when even bare entries do not fit, redacts first, and stores any other over-budget payload as the valid-JSON envelope `{__truncated__, original_bytes, head}` (the columns are JSON-checked, so a byte-cut string would lose the row); if the insert still fails the row is written again with both payloads as `{"__dropped__": true}` and the failure is logged with the request id; `ConfigSet` records `{path, scope, scope_code, previous, value}`, with `value` as `[sensitive]` when `SensitiveFieldGuard` refuses the path; `arguments_json` still holds the raw request arguments, redacted by key name only). `JobSnapshotProviderInterface` is registered in `Model/Job/SnapshotProviderPool`'s `providers` array keyed by tool name.
- **Jobs:** a batch above the sync cap is stored in `magebit_mcp_job` (+ `_item`, `_snapshot`) and published to topic `magebit.mcp.job.run`; consumer `magebit_mcp_job_runner` (`Model/Job/JobRunner`) claims it atomically, and `Model/Job/JobAccessGuard` re-checks at claim time, and again while the job runs (every `JobRunner::RECHECK_EVERY_ITEMS` = 10 items or 1 s; a refusal fails the job with its reason, items not yet run stay for a resume; a passing re-check's admin user and token are used for the rest of the run, per-item ACL included), the server on/off switch, the admin, the OAuth client (still present and enabled), a personal token's revocation (an OAuth job whose creating token was revoked runs on the connection's newest unrevoked token, expired or not, and is refused when none is left; a deleted creating token falls back to the newest live one), the ACLs and the write mode; the server switch, global `allow_writes` and the disabled-tool list are read fresh through `Model/Config/FreshDefaultConfigReader` (a consumer outlives config saves). Crons `magebit_mcp_job_mark_stale` (10 min without heartbeat → failed) and `magebit_mcp_job_purge` (30 days). Core tools `system.job.get|list|cancel|resume` share `Model/Job/JobToolAccess` (owner, role and literal-grant checks); their outer role check in `tools/list` and `tools/call` is `Model/Tool/Bulk/JobToolGate::isRoleAllowed()` (`Magebit_Mcp::tools` or the resource of any async-capable bulk tool), as their token-scope check is `allowedForScopes()`. `items_json` is cleared on `completed`; failed and cancelled jobs keep it until resumed and completed, or purged. Jobs run each item at most once: `BulkExecutor::run()`'s `beforeItem` hook has `JobRepository::markItemRunning()` write an internal `running` marker row before the item runs (owned-run guarded, one transaction), and an item whose worker stopped mid-item is reported `INTERRUPTED` and not repeated; `finish()` / `failStale()` turn leftover markers into `error`/`INTERRUPTED`, `getItems()` and the counters never show `running`, and `markRemainingCancelled()` keeps `INTERRUPTED` rows. `Model/Job/JobCanceller` cancels open jobs when a token is revoked or deleted (grid, mass action, CLI) and on every client-wide revoke (`TokenRepository::revokeAllForClient`: client disable, delete, rotate with revoke); refresh rotation does not.
- **Contract checks:** `Model/Tool/Contract/ToolContractChecker` backs both the shared test cases (`Test/Unit/Contract/BulkToolContractTestCase`, `WireNameTextTestCase`, which modules subclass) and the `validate` command. `system.config.set` is a bulk tool (`items[]`, cap 50/50) and runs the contract in `ConfigSetContractTest`.
- Wire names in agent-facing text use underscores (`system_job_get`); the dotted name is only the registry key.

## ACL layout

Every "may this admin use X" check goes through `Model/Acl/AclChecker::isAllowed(User, resource)`: it asks a `Magento\Framework\Authorization` built for the user's ACL role, so `Authorization::isAllowed()` plugins (e.g. Hyvä Advanced Admin Permissions: extra roles, deny roles, grant expiry) answer as they do in the admin panel. While a check runs, `Model/Acl/AclEvaluationScope` publishes the user through `UserContextInterface` (`Plugin/Acl/EvaluatedAdminUserContextPlugin`) and, when that module is installed, its admin-user-id resolver (`Plugin/Acl/EvaluatedAdminUserIdPlugin`, di.xml only). A resource outside the merged ACL tree is denied to every role. Never read the ACL directly for an MCP caller.

Tool ACL resources live under `Magebit_Mcp::tools` (see `etc/acl.xml`). When adding a new tool ACL in a satellite, follow the convention:

- MCP tool name `catalog.product.get` → ACL resource `Vendor_Module::mcp_tool_catalog_product_get` (dots → underscores, because ACL ids can't contain dots).
- Group under a top-level `Vendor_Module::mcp` node nested under `Magento_Backend::system`, NOT under any wide-allow resource.

Five admin-UI resources also gate the module itself: `Magebit_Mcp::mcp_tokens`, `Magebit_Mcp::mcp_audit`, `Magebit_Mcp::mcp_tool_management`, `Magebit_Mcp::config`, and `Magebit_Mcp::tools`. They are intentionally separate so a token-manager role need not see the audit log and vice versa. `Magebit_Mcp::mcp_tokens` alone creates tokens only for the signed-in admin's own user; its child `Magebit_Mcp::mcp_tokens_other_admins` allows other admin users, and only those whose every ACL resource the session also holds (`Model/Adminhtml/ConnectionOwnerGuard`, used by token Save, the admin-user dropdown and the ResourceTree endpoint).

## Write-tool gating

Write tools (`WriteMode::WRITE` from `getWriteMode()`) require BOTH:
1. `magebit_mcp/general/allow_writes = 1` (Stores → Configuration → Magebit → MCP Server → **Allow Write Tools**).
2. Per-token `allow_writes = 1` on the `magebit_mcp_token` row.

Either fails → `-32012 WRITE_NOT_ALLOWED`. Write tools SHOULD also return `getConfirmationRequired(): true` so MCP clients that support user confirmation (Claude Desktop does) prompt the human.

### Configuration writing (`system.config.set`)

`Tool/System/ConfigSet` sits behind a third gate of its own, `magebit_mcp/config_write/*` (Stores → Configuration → Magebit → MCP Server → **MCP Configuration Writer**):

- `config_write/enabled` — off by default; `Model/Config/ConfigWriteConfig` reads it at **default scope only**, which is why both fields are `showInWebsite="0" showInStore="0"`.
- `config_write/allowed_paths` — exact paths, one per line, no wildcards. Empty (the shipped default) refuses every write. `Model/Config/Backend/AllowedPaths` validates each line against `Model/Util/ConfigPathFormat` at save time, so an entry that could never match is rejected in the admin rather than silently ignored.

`Model/Config/ConfigWritePolicy` checks a DI-injected protected-prefix list *before* the allowlist, so no allowlist entry can re-open one. `magebit_mcp` is on that list: without it the tool could add paths to its own allowlist or flip `allow_writes`. `Model/Config/ConfigPathWriter` then refuses redirected (`<config_path>`), env-locked, undeclared, file-upload and wrong-scope writes, and saves through `Magento\Config\Model\Config` so backend models and validation run. A dry run calls `ConfigPathWriter::validate()`, which makes the same refusals, resolves the scope and runs the field's backend model the way `Config::_processGroup()` and `AbstractDb::save()` do, up to `validateBeforeSave()` + `beforeSave()` (never `save()`, `afterSave()` or the resource model); backends whose `beforeSave()` has side effects are listed in the `dryRunSkippedBackends` di.xml argument and skipped, and checks made only in `afterSave()` (currency backends) are not covered.

`ConfigSet::execute()` additionally refuses a path whose section declares no `<resource>`. `Structure\Element\Section::isAllowed()` is false in that case, so the admin UI refuses the section for *every* role — but `getContextualAclResources()` has to return `[]` there (it must not throw), and the dispatcher reads `[]` as "no extra gate". Every `[]` an implementation returns must be backed by a refusal in `execute()`; this is the one that backs it.

Anything touching `Magento\Config\Model\Config\Structure` must be DI-wired to the `Model\Config\Structure\AdminhtmlLazy` virtual type — `system.xml` is adminhtml-only and the plain structure is **empty** on the frontend route `/mcp` serves. `Test/Unit/Model/Config/ConfigStructureWiringTest` fails if a new consumer is left unwired. The virtual type must not be named `…Proxy`: `setup:di:compile` resolves any such di.xml reference as a generated proxy class and aborts.

## Logging

This module ships a **dedicated log channel**. Classes inside the module inject `Magebit\Mcp\Api\LoggerInterface` (preferenced to `Magebit\Mcp\Logger\Logger`), which writes to `var/log/magebit_mcp.log`. PSR-3 injections (`Psr\Log\LoggerInterface`) still receive Magento's default system logger — use the module interface for anything MCP-specific so grepping the module log stays meaningful.

## Conventions

- PHP 8.1+; `declare(strict_types=1)` everywhere.
- Every file starts with the Magebit `@author` / `@copyright` / `@license` header block — match it when creating new files.
- PHPStan level 9 is the floor — no array-of-mixed without `@phpstan-param`, no unions without narrowing.
- `docs/plan/*` is gitignored — historical design artifacts, not part of the shipping docs.

## Database

Two tables, declared in `etc/db_schema.xml`:
- `magebit_mcp_token` — bearer tokens (HMAC-SHA256 hash keyed by `crypt/key`, `admin_user_id` FK with `onDelete=CASCADE`, `allow_writes`, revocation + expiry timestamps). `scopes_json`: SQL NULL means every tool the role allows; any other value that is not a JSON list of tool names means no tools (`Token::getScopes()` returns `[]`). The admin form refuses a custom selection naming no tool or an unknown ACL id, and the OAuth code exchange and refresh refuse a grant without tools instead of issuing NULL.
- `magebit_mcp_audit_log` — one row per `POST /mcp` (PII-redacted `arguments_json` capped at 4 KiB, tool-computed and PII-redacted `result_summary_json` capped at 32 KiB, duration, error code). `token_id` / `admin_user_id` both nullable with `onDelete=SET NULL` so revoking/deleting a token or admin preserves the history.

Purged by `Cron/PurgeAuditLog` per `magebit_mcp/general/retention_days` (`0` disables purging).

## Error codes

Module-specific JSON-RPC codes are declared in `Model/JsonRpc/ErrorCode`:
`-32001 UNAUTHORIZED`, `-32002 INVALID_ORIGIN`, `-32003 UNSUPPORTED_PROTOCOL_VERSION`, `-32004 FORBIDDEN`, `-32010 TOOL_NOT_FOUND`, `-32011 TOOL_EXECUTION_FAILED`, `-32012 WRITE_NOT_ALLOWED`, `-32013 RATE_LIMITED`, `-32014 SCHEMA_VALIDATION_FAILED`, `-32015 SERVER_DISABLED`, `-32016 PROMPT_NOT_FOUND`. Next free: `-32017`. When adding a new one, extend `ErrorCode` (value + `label()` case) *and* document in the root `README.md` error-codes table.
