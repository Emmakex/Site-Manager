=== Emmake Site Manager ===
Contributors: eduardoyauri
Tags: site management, diagnostics, automation, seo, mcp
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage your WordPress site with an assistant while keeping control of permissions and changes.

== Description ==

Emmake Site Manager is the WordPress.org edition of Site Manager. It helps administrators discover their website's structure, understand available capabilities and manage supported content with explicit approval.

Local discovery and diagnostics work independently of an external assistant. An optional, separately deployed compatible MCP (Model Context Protocol) client can use the plugin's authenticated REST interface for supported operations.

* Discover site structure, active themes, plugins and supported integrations.
* Create and edit posts and pages, manage supported images and alternative text.
* Manage supported per-post/page SEO fields; local discovery reports navigation and theme capabilities.
* Preview and explicitly confirm changes, verify WordPress state and roll back supported operations.
* Grant only supported connection scopes and revoke or rotate the connection at any time.

Compatibility depends on the active theme, plugins, and verified provider contracts. Unknown integrations remain unavailable for writes. If another plugin extends the dedicated editorial role's capabilities, remote editorial writes are refused rather than silently granting the added privileges. In particular, All in One SEO installations that alter this role are not supported for remote writes; local discovery remains available. Media uploads may be publicly accessible even for drafts and do not have automatic deletion rollback.

This edition does not install or update executable code, manage users, change administrative settings, or expose remote navigation, theme management or remote acceptance fixture routes. The experimental recurring editorial pilot is not included. Setup checks run locally in the authenticated WordPress dashboard. Plugin updates are distributed through WordPress.org.

== Installation ==

1. Install and activate Emmake Site Manager.
2. Open Site Manager > Dashboard and review the detected capabilities.
3. For optional remote editing, first create a dedicated user with the Emmake Site Editor role in WordPress > Users. Do not assign administrator privileges or extra capabilities. Open Site Manager > Connection, enter that user ID and grant only the required scopes. A read-only connection does not require an editorial user.
4. Configure a compatible external MCP client with your site's HTTPS endpoint and the one-time token in its protected credential store.
5. Use Site Manager > Check setup to verify the supported operations.

Version 1.0.2 uses separate directory-specific identifiers and connection storage. If you tested an earlier prerelease, create a new connection and token; prior credentials are not reused. The documented MCP REST protocol remains compatible.

Do not run the separately distributed full Site Manager edition alongside this edition. Deactivate the other edition before switching.

== External services ==

No third-party account or subscription is required for local discovery or diagnostics. The plugin does not include an AI model or a hosted MCP service. Remote management requires an administrator-configured external MCP client; deployment and operation of that client are separate from this ZIP.

The open-source Site Manager MCP implementation and setup documentation are available at https://github.com/Emmakex/Site-Manager (see docs/COMMAND_GATEWAY.md in the repository).

The plugin responds to authenticated requests from the authorized client. Depending on the scopes and operation, the response may contain site structure, public post and page metadata, requested editorial content, media metadata, read-only navigation information, per-content SEO information and verification evidence. The client supplies the requested changes and, for image uploads, the image bytes. WordPress stores a digest of the connection token, permission scopes, and bounded operational state. Remote access is disabled until explicitly enabled by an administrator. The remote connection cannot act as an administrator. Editorial writes require a dedicated account with the restricted Emmake Site Editor role, and are refused if its privileges change. Each supported write uses its own scope and target capability checks. Revoking the connection prevents further authorized client requests.

The reference orchestration can use GitHub Actions and ChatGPT outside WordPress. These are optional components configured and operated separately; neither service is contacted directly by this plugin as a built-in AI or update service. If you choose this workflow, commands, permitted site information and sanitized operation results may be processed by those services.

* GitHub: https://github.com/ — [Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) and [Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).
* ChatGPT: https://chatgpt.com/ — [Terms and privacy policies](https://openai.com/policies/).

Self-hosted clients and alternative providers are subject to the operator's own configuration, privacy notice and applicable service terms. Review the external client's handling and retention of site data before granting access. Never share credentials in chat, public repositories or support tickets.

== Frequently Asked Questions ==

= Can I use the plugin without an AI service? =

Yes. Local discovery, diagnostics and local setup checks do not require a remote connection. Assistant-driven management requires a compatible external client.

= Does it publish automatically after installation? =

No. Installing the plugin grants no remote authority. Material changes require explicit confirmation. Automatic recurring publication is not included in this edition.

= Does it require a specific theme or SEO plugin? =

No. Local discovery is theme-independent. Supported editing and SEO capabilities depend on the verified adapters available for the installation.

= Can changes be reversed? =

Supported changes have guarded rollback when the target is still safe to restore. Media uploads are not automatically deleted.

= Where is the source code? =

https://github.com/Emmakex/Site-Manager

Directory build: scripts/build-wordpress-directory.sh. The repository also contains the separately distributed full edition; its external executable-package functions are not included in this ZIP.

Copyright (C) 2026 Eduardo Yauri. GPL-2.0-or-later. The full license is included in src/LICENSE.txt; third-party license notices remain applicable.

== Screenshots ==

1. Dashboard showing connection status and supported website management capabilities.
2. Connection setup with explicit permissions and a restricted editorial user for remote writes.
3. Local diagnostics and technical support information.
4. Guided local setup checks using temporary test content.

== Changelog ==

= 1.0.2 =
* Isolate PHP, WordPress storage, admin actions and assets under Emmake-specific names.
* Use the public repository URL for documentation.

= 1.0.1 =
* Initial WordPress.org edition with local discovery and optional scoped remote governance.
* Reviewed content, media and per-content SEO operations with a non-administrative editorial identity.
* Navigation and theme administration are not exposed to the remote client; setup checks are local.
* External executable-package installation and self-update implementations are excluded.
