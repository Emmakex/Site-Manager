# WordPress.org publishing runbook

## Security and activation

The public WordPress.org repository is separate from GitHub Releases and any live website. Do not copy SVN credentials into chat, repository files, logs, command-line arguments, repository-level secrets or self-hosted runner storage.

Before enabling production publishing, review and merge the complete green PR on main. In Settings > Environments, create `wordpress-org` and restrict deployment branches to the selected branch `main` only (no tags). Configure required reviewers and disable administrator bypass where available. If there is a second trusted reviewer, prevent self-review; if the owner is the only reviewer, document that owner confirmation is not independent review. Protect main and restrict who can change workflows and environments.

Keep the environment variable `WORDPRESS_SVN_ENABLED=false` initially. Only after verifying these controls, create the environment secret `WORDPRESS_SVN_PASSWORD` with the existing WordPress.org SVN password for eduardoyauri. Never set the secret or enable variable at repository or organization level. Do not enable until an actual new version has passed all applicable CI checks and its release package and plan have been accepted by the owner.

## Read-only audit and plan

Run WordPress.org Release Guard from main in audit mode with the exact stable version and independently obtained ZIP SHA-256. For Site Manager additionally specify the successful Directory Preflight run ID and exact source SHA. This must not publish the commercial site-manager ZIP. AI Transparency must use the official stable GitHub Release asset.

For a new version, require successful CI and release readiness (AI Transparency) or successful full Directory Preflight from main (Site Manager). Site Manager's independent directory Stable tag, first changelog entry, filename, PHP header and runtime constant must agree; the commercial version is independent. Run plan mode, inspect the resulting publication-plan.json including the previous version, file changes and digest. A new version must be strictly greater than the existing stable version and its SVN tag must not exist.

## Publish only on explicit owner authorization

In the protected environment enable `WORDPRESS_SVN_ENABLED=true` only for the approved release. Dispatch publish from main with the exact same version, source and SHA-256. Enter `PUBLICAR VERSION SHA256` using the actual version and full digest. Inspect the new guard/plan artifact before approving the protected deployment; do not approve a changed plan. The publish job uses the same run's verified package, revalidates the current SVN baseline, commits trunk and a new tag atomically and checks remote manifests. Do not publish from a PR or use a tag overwrite to retry a release. Disable the enable variable after the authorized job.

WordPress.org may delay propagation and may require release confirmation through its own site. Check the directory and run audit mode with the same source after rollout. If an authenticated transaction fails or its result is uncertain, inspect SVN first; never retry the write blindly. A successful SVN commit is not proof of public ZIP availability or clean-install acceptance. Record the revision, SHA-256, audit result and clean-install evidence in the tracking issue.

No automatic SVN publishing on push or merge is enabled. Existing releases are never rebuilt and overwritten.
