=== Site Manager ===
Contributors: emmake
Tags: site management, diagnostics, automation, seo, mcp
Requires at least: 6.6
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Discover and govern WordPress through scoped connections, reviewed changes and verified results.

== Description ==

Copyright (C) 2026 Eduardo Yauri. Site Manager is distributed under GPL version 2 or later; the complete license accompanies the plugin in `src/LICENSE.txt`. Third-party notices remain applicable.

Site Manager provides local discovery, diagnostics and capability classification for WordPress. It is independent of the active theme and reports unsupported integrations rather than guessing how to write their data.

Supported, authorized operations include native post and page creation and editing, published content inventory, bounded image upload, featured images and alternative text, classic and supported block navigation, and provider-aware SEO. Supported SEO fields depend on the detected provider and its verified contract. The plugin does not promise universal compatibility with every theme, builder or SEO plugin.

Changes follow preview, explicit authorization, application and native verification. Guarded rollback is available where supported; image uploads may leave public media and do not have automatic deletion rollback.

Remote management is optional. The administrator explicitly enables a scoped connection and provisions the one-time token to a compatible external Site Manager MCP client. The plugin stores a token digest, not the plaintext token. The administrator can rotate or revoke the connection. Discovery does not grant writes. No external service subscription is required for local discovery.

The management transport and its deployment are separate from this WordPress ZIP. When an administrator connects a client, authenticated requests can exchange site structure, public content metadata, requested editorial content and operation evidence with the configured external client. The chosen operator or service is responsible for that external infrastructure and its data handling. Do not share bearer credentials in chat or source control. Refer to the source documentation before enabling remote management.

This candidate preserves existing manually authorized operations. Recurring autonomous publication is not offered as an enabled production feature. It must not be advertised as available until separately accepted on a live site.

== Installation ==

1. Upload the official Site Manager ZIP in Plugins > Add New > Upload Plugin and activate it.
2. Open Site Manager > Dashboard and Diagnostics.
3. Review discovered capabilities before granting any remote access.
4. If required, use Site Manager > Connection to configure a scoped read-only connection first, then grant only supported write permissions.
5. Connect a compatible Site Manager MCP client using a protected credential store.
6. Use Site Manager > Tests to verify supported operations on disposable fixtures before managing existing content.

== Frequently Asked Questions ==

= Does this plugin require a specific theme? =

No. Discovery and supported native WordPress capabilities are independent of the theme. Provider-specific operations depend on a supported adapter.

= Does it publish automatically after installation? =

No. Installing the plugin grants no remote authority. Existing material writes require explicit approval. The recurring editorial pilot is not enabled in this candidate.

= Can I reverse changes? =

Supported changes offer guarded rollback when the target is still safe to restore. Media uploads are not automatically deleted; public media may persist.

= Where is the source code? =

https://github.com/Emmakex/Site-Manager

Build instructions: see `scripts/build-wordpress-release.sh` in the source repository.

== Changelog ==

= 1.0.0 =
* Release candidate for the existing verified WordPress management capabilities.
* Clarifies installation, optional remote services, provider boundaries and media rollback limits.
* Experimental recurring editorial controls remain hidden on ordinary installations; no new production authorization is granted.

= 0.12.4 =
* Reports exact stored image byte count for verified native image uploads, after WordPress re-encoding. Existing image upload safeguards remain unchanged.
* Includes internal staging-only native self-update, package validation, private code-only recovery and fresh-runtime verification primitives. Supports a dedicated private host recovery directory outside the web root.
* Production self-update transport remains disabled pending independent hosting acceptance and explicit authorization. No additional public write endpoints, new grants, automatic updates, or changes to existing content.

= 0.12.3 =
* Adds bounded public image discovery, governed native featured image assignment and explicit shared attachment ALT updates, with verification and guarded rollback.
* Adds manifest-only image upload planning and separately confirmed exact-byte upload for editable drafts, limited to JPEG, PNG and WebP (2 MB, 4096 pixels per side, 12 megapixels). Requires GD raster validation; verifies the re-encoded native attachment and stored digest.
* Image upload cannot automatically roll back by deleting an attachment; uncertain operations require reconciliation. A media URL may be public even when its parent is a draft.
* The Gateway supports a pinned, synthetic-only CI artifact source. Direct ChatGPT attachment intake and production multimedia acceptance remain pending. No new scopes, theme dependency or publication authorization.

= 0.12.2 =
* Adds governed native post/page draft creation through separate content.create plan/apply/verify/rollback routes under the existing content.write scope.
* Rejects direct publication, unsupported fields, duplicate slugs and unconfirmed writes; rollback moves an unchanged draft to recoverable trash.
* Preserves existing content, navigation and SEO governance. Publication remains an independently confirmed content.update operation.
* Includes contract tests and disposable native WordPress post/page creation acceptance.

= 0.12.1 =
* Adds an explicitly confirmed, admin-only new-identity flow for independently installed WordPress clones whose Site Manager connection ID and bearer were copied with the database.
* Requires nonce and stale connection ID verification; generates a fresh independent connection ID and token on this WordPress only, and starts with the currently governable read-only scopes.
* Keeps existing connection rotation and revocation unchanged. Production MCP and the protected environment must be configured separately before migration cleanup.


= 0.12.0 =
* Adds dedicated, explicitly granted `theme.package.write` governance for the active standalone WordPress Theme on staging/development/local environments; it does not inherit content editing permissions.
* Plan/Apply/Verify/Rollback of official immutable Theme release ZIPs, with checked source identity, strict archive and runtime integrity, private snapshot, native WordPress Theme_Upgrader, installed file-tree SHA-256 readback, and guarded automatic recovery.
* Adds a read-only installed Theme package fingerprint to Site Manager REST and MCP for byte-level verification of the live installation.
* Requires a trusted GitHub Command Gateway, an updated Site Manager MCP image, an explicit administrator grant of the code deployment scope, and an explicitly declared staging environment. This release does not automatically change any Theme or update other sites.
* Certifies the native WordPress install/rollback against disposable WordPress/MariaDB and the large-package path against the genuine Node MCP transport.
* First-time upgrade from 0.11.13 is a one-time WordPress administrator bootstrap. Subsequent Theme code changes are intended to be applied through Site Manager, not repeated Theme ZIP uploads.


= 0.11.13 =
* Adds a separate site.read-only published content page endpoint using existing 40-post / 80-page bounds, with true totals, total pages and has_more; no private or draft records, article bodies or writes. The original content/targets summary remains intact.

= 0.11.12 =
* Adds a separate, optional Theme semantic first-adoption workflow to Site Manager, governed by the active Theme's own Corporate contract.
* Requires explicit complete authored text and same-site HTTPS links for all Theme-required fields; rejects unverified proof/case-study slots, arbitrary target pages, legacy pattern placeholders and foreign SEO/Theme providers.
* Preserves the exact original Gutenberg page body while installing only a validated Site Manager-owned Theme semantic model through a private WordPress override.
* Reuses connection-scoped Plan/Apply/Verify/Rollback with idempotent plan identity, expiry, stale-state refusal, verified Theme resolver readback and guarded exact restoration.
* Adds fixed MCP/Gateway business action theme.bootstrap; GitHub result records only slot IDs and bounded plan evidence, never WordPress post bodies or private model snapshots.
* First-time adoption remains a distinct operation from ordinary theme.update editing. Installing this release does not initialize or modify any site automatically.



= 0.11.10 =
* Adds an optional SEO/GEO Theme semantic-homepage readiness probe to the existing scoped `site.diagnostics` response.
* Distinguishes unavailable providers, missing published homepage, missing Theme contract, missing native markers, resolver rejection, incomplete required slots and inventory rejection through fixed codes.
* Only safe booleans, bounded counts and published homepage ID leave WordPress; no semantic values, raw page body, post metadata, URLs or secrets.
* Generic Site Manager WordPress discovery, content, navigation and SEO governance remain usable with any unrelated theme.
* No homepage mutations, new write grants, manual terminal steps or new WordPress plugin dependencies.



= 0.11.9 =
* Direct Site Manager governance for SEO/GEO Theme Corporate homepage text slots; no additional manager plugin required.
* Preserves Theme-owned public rendering and original Gutenberg source blocks.
* Requires a bounded private WordPress plan and preview, exact semantic readback verification, explicit confirmation, and stale-safe rollback.
* Rejects unsupported link/list slots, verified proof claims, arbitrary HTML, caller-selected pages, and conflicting Theme model owners.


= 0.11.8 =
* Adds read-only Theme semantic-model inspection for the active SEO/GEO Corporate homepage without SEO/GEO Manager.
* Exposes only slot names, types and completeness states, never original copy, Gutenberg HTML, private posts or write permissions.
* Maintains plan/apply/verify/rollback as separate governed editing capabilities; no Theme mutation introduced.


= 0.11.7 =
* Adds scoped, read-only `content/targets` WordPress REST inventory for published pages and posts.
* Restricts results to 80 pages and 40 posts and reports truncation and the homepage ID.
* Excludes drafts, private fields, content bodies, excerpts and cross-site permalinks.
* Preserves existing read/write scope boundaries and preview/verify/rollback lifecycles.


= 0.11.6 =
* Adds one six-phase SEO-only acceptance profile and a fixed MCP-authenticated REST start route.
* Requires scoped site.read, content.write and seo.write; validates active-run concurrency and forbids menu fixtures.
* Reuses the WordPress-owned SEO provider registry, existing plan/apply/verify/rollback, and safe draft deletion.

= 0.11.5 =
* Adds a navigation-only temporary classic-menu acceptance profile and scoped REST start endpoint.
* Preserves single-run concurrency and authorizes cleanup by the current fixture profile and run ID.
* Refuses unexpected cross-profile post/menu fixtures and failed WordPress menu deletions; does not touch assigned menus or SEO.

= 0.11.4 =
* Reuses the existing remote draft fixture and plan/apply/verify/rollback/cleanup lifecycle through a content-only profile.
* Adds a strictly scoped acceptance start endpoint for the MCP without arbitrary post IDs or new content-write paths.
* Rejects concurrent fixture acceptance or active full-suite jobs; preserves the existing full Acceptance Center.
* Restricts acceptance to site.read and explicitly authorized content.write, and does not touch navigation/SEO.

= 0.11.3 =
* Refreshes Site Manager > Tests once when an MCP acceptance run transitions from active to `completed` or `failed`.
* Keeps server-rendered failure evidence and Recent runs synchronized with the persisted terminal run.
* Does not reload when the initial page state is already terminal, preventing refresh loops.
* Leaves MCP polling cadence, scopes, concurrency and execution behavior unchanged.

= 0.11.2 =
* Gives the temporary classic-menu acceptance fixture an explicit initial menu position.
* Prevents WordPress from normalizing a zero-position fixture during apply/rollback housekeeping.
* Keeps exact rollback verification and stale-plan/stale-rollback protection unchanged.

= 0.11.1 =
* Adds a bounded MCP acceptance evidence panel to Site Manager > Tests after failed remote acceptance runs.
* Reads only the acceptance fixture plan ids already stored in the failed run and only for the current connection id/generation.
* Shows safe plan/verification/rollback statuses and fingerprints without exposing bearer tokens or plaintext connection credentials.
* Keeps the existing fail-closed MCP sequence and cleanup behavior unchanged while diagnosing the remaining live classic-menu rollback mismatch.

= 0.11.0 =
* Completes the connection-first Acceptance Center with a single MCP-driven acceptance job path.
* Queues MCP acceptance from WordPress without asking WordPress to store or recover the plaintext bearer token.
* Adds bounded authenticated remote acceptance job, fixture, report and cleanup routes dedicated to Site Manager-owned test fixtures.
* Keeps active execution sequential: one bounded phase at a time, concurrency 1 and at least two seconds between active phases.
* Uses low-frequency polling while idle so persistent MCP presence does not overload small WordPress hosts.
* Reuses the existing scoped content/navigation/SEO plan, confirmed apply, verification and rollback routes; no generic write proxy is added.
* Requires the exact scopes under test (`site.read`, `content.write`, `navigation.write`, `seo.write`) before a remote acceptance run can start.
* Stores local and MCP acceptance outcomes in the same bounded history surface.
* Changes navigation stale/rollback fingerprints to Site Manager-owned navigation fields only, preventing false stale rollback failures caused solely by WordPress `post_modified_gmt` drift while preserving stale protection for governed field edits.

= 0.10.1 =
* Distinguishes generated/enabled connection credentials from an actually active MCP client.
* Tracks only bounded authenticated remote-client metadata and recent presence; bearer tokens and bearer digests are not copied into client-presence state.
* Identifies `site-manager-mcp/<version>` traffic and invalidates prior MCP presence after connection generation changes.
* Adds explicit MCP connected/not connected status to Site Manager > Connection.
* Makes Site Manager > Tests connection-first and disables the duplicate local sequence while MCP is connected.
* Prepares the Acceptance Center for a single MCP-driven acceptance job path rather than running both local and remote tests.

= 0.10.0 =
* Adds `Site Manager > Tests` as a WordPress-native Acceptance Center.
* Uses a low-resource sequential runner: exactly one bounded phase per request, concurrency limit 1 and a pause between phases.
* Persists active-run state so a page reload can resume without repeating completed phases.
* Creates only Site Manager-owned temporary fixtures: one draft page and one unassigned classic menu/item.
* Exercises the existing WordPressAdapter governance path for content, navigation and provider-aware SEO: plan, confirmed apply, verification and confirmed rollback.
* Resolves SEO through the existing provider registry instead of selecting or writing provider storage in the dashboard.
* On failure, stops further write tests and transitions directly to cleanup.
* Removes temporary fixtures during cleanup and retains only bounded acceptance evidence/history.
* Keeps the MCP/remote connection contract unchanged.

= 0.9.0 =
* Adds fixed remote `seo.write` plan/apply/rollback routes.
* Routes remote SEO plans through the existing provider registry instead of selecting or writing provider storage in the bridge.
* Supports the stable semantic request fields `title`, `description`, `canonical` and `indexability`; the active provider remains responsible for accepting only fields it actually governs.
* Preserves provider ownership/conflict checks, explicit confirmation, connection-generation binding, stale-site and stale-target protection, verification and guarded rollback.
* Returns a provider-aware plan preview showing requested semantic fields, current owned storage snapshot, planned storage and derived outputs.
* Completes the first content/navigation/SEO scoped write surface without adding a generic REST or write-anything proxy.

= 0.8.0 =
* Adds fixed remote `navigation.write` plan/apply/rollback routes for discovered native WordPress navigation providers.
* Supports classic-menu item updates and block-navigation targets through the existing provider-aware navigation governance service.
* Requires explicit `navigation.write` scope and the administrator principal bound to the connection.
* Preserves explicit confirmation, connection-generation binding, site and target stale-plan protection, verification and guarded rollback.
* Adds plan capability/operation matching so a plan cannot be applied or rolled back through a different scoped write route.
* Keeps SEO remote writes disabled until their separate implementation and acceptance slice.

= 0.7.0 =
* Adds the first governed remote write surface for native WordPress posts/pages behind `content.write`.
* Adds fixed content plan/apply/rollback routes with short-lived plans and retained rollback evidence.
* Binds write authorization to the administrator principal who grants write scopes.
* Adds connection-generation binding, stale-site and stale-target protection, explicit confirmation, verification and rollback.
* Adds the authenticated `/connection` introspection resource used by the MCP bridge to discover granted scopes.

= 0.6.0 =
* Adds `Site Manager > Connection` as the neutral remote-access control surface.
* Adds stable `smc_` connection ids, token generation/rotation, revocation, generation and last-use tracking.
* Stores only SHA-256 bearer-token digests; plaintext tokens are returned once and never persisted.
* Adds scope policy derived from the current governable capability graph.
* Keeps write scopes opt-in and unavailable when their matching capability is not governable.
* Adds scoped bearer access to existing read REST resources while preserving local WordPress administrator access.
* Requires `site.read` for discovery/capabilities and `site.diagnostics` for diagnostics.
* Makes dashboard authorization counts reflect the scopes of the active connection.
* Adds regression contracts for token secrecy, scope enforcement, rotation, revocation and authorization summary.

= 0.5.2 =
* Normalizes `CapabilityGraph::jsonSerialize()` so persisted capabilities are plain arrays rather than nested `Capability` objects.
* Aligns WordPress option persistence, dashboard reads, REST output and future MCP consumers on the same stable structure.
* Replaces the 0.5.1 synthetic dashboard regression fixture with a test built from real `Capability` and `CapabilityGraph` objects.
* Forces discovery refresh on upgrade through the normal version guard so legacy object-backed state is rewritten automatically.

= 0.5.1 =
* Fixes dashboard capability lookup when capabilities are persisted using the `CapabilityGraph` envelope.
* Keeps compatibility with direct capability-list input.
* Makes the SEO ownership row, provider adapter, write mode and governable inputs reflect the same `seo.write` capability used by the capability counters.

= 0.5.0 =
* Adds the generic `SeoProviderAdapter` contract and provider registry.
* Routes SEO planning and execution through the resolved provider adapter rather than theme-specific code.
* Adds guarded Yoast SEO support for title, description, canonical and indexability using Yoast's own `WPSEO_Meta` API.
* Adds guarded Rank Math support for title, description and canonical using verified provider post-meta keys.
* Adds guarded AIOSEO support for title, description and canonical using the plugin's own `aioseo_meta_data` REST contract through local WordPress REST dispatch.
* Preserves provider conflicts as write-blocking states.
* Keeps unknown providers and unverified provider surfaces read/diagnostic only.
* Exposes the resolved provider adapter, write mode and governable SEO inputs in the dashboard/capability metadata.

= 0.4.0 =
* Adds the first verified theme-native semantic SEO writer for `seo-geo-theme`.
* Promotes `seo.write` to governable only when source evidence proves the native-derived contract.
* Maps SEO title to native `post_title` and SEO description to native `post_excerpt` instead of creating parallel metadata.
* Keeps canonical, robots, Open Graph, schema, hreflang and sitemap as derived outputs unless a provider contract proves direct storage.
* Adds plan, explicit confirmation, stale-target protection, verification and rollback for semantic SEO updates.

= 0.3.3 =
* Adds bounded read-only tracing of data sources referenced by SEO-focused theme code.
* Detects native WordPress content, permalink, taxonomy and site-identity API usage.

= 0.3.2 =
* Adds bounded read-only static inspection of the active/parent theme PHP source.
* Adds Site Manager > Diagnostics for detailed provider-contract evidence.

= 0.3.1 =
* Adds bounded local SEO ownership discovery.
* Detects known SEO plugin ownership candidates and reports conflicts.

= 0.3.0 =
* Adds discovery and guarded governance for native WordPress classic menus and block navigation.

= 0.2.0 =
* Adds safe native WordPress content governance for posts and pages.

= 0.1.2 =
* Adds English/Spanish localization for the WordPress dashboard.

= 0.1.1 =
* Fixes dashboard rendering and moves Site Manager into its own top-level WordPress admin menu.

= 0.1.0 =
* First installable WordPress acceptance build.
