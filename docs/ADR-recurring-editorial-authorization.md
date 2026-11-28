# ADR proposal — Recurring editorial authorization

Status: APPROVED FOR DEVELOPMENT — product owner explicitly approved PR #165 on 2026-11-28. No production authorization is granted by this document.

## Context and decision

Site Manager 0.12.4 has verified individual editorial operations in Emmake production. Current `content.create`, `content.update`, `content.image_upload`, `content.featured_image` and `content.image_alt` require explicit plan-specific approval. RemotePlanStore has a 900-second plan TTL and 24-hour rollback retention. The Engineering Rules require preview, authorization, application and verified real state. Do not have a scheduled agent supply `confirmed:true` on its own or reuse a human's approval for another plan.

Introduce an optional, generic recurring editorial capability, separate from ordinary `content.write`. WordPress/Site Manager owns a revocable grant and authorization decision; the Gateway and MCP only transport typed requests. The existing per-plan approval behavior is unchanged. An explicit product-owner architecture decision must precede implementation, and an administrator must separately grant and activate the capability on the actual site. No hard-coded customer/domain logic in Core.

## Proposed pilot configuration (not enabled)

- Site: Emmake production only; bind to the live site identity, exact connection ID and generation, and a dedicated editorial scope/principal. Other sites and ordinary write operations remain unaffected.
- Duration: 30 calendar days from administrator activation, expiring automatically; renewal requires explicit approval. Use WordPress's configured timezone, confirmed Europe/Madrid for the pilot, not the caller's clock.
- At most one new native post per local calendar day, Spanish, in an administrator-approved editorial category/author. Never pages, existing posts, private human drafts, menus, theme, arbitrary meta/options, users, plugin code or other sites.
- One article, one first-party original optimized WebP, required descriptive ALT and featured assignment. Existing image ingress limits and approved immutable source provenance remain mandatory. No arbitrary fetch URLs, binaries in Git, or shared attachment modifications.
- Topic: corporate strategy, innovation, business development and knowledge. No fabricated facts, customer claims, unverified legal relationships or duplicate topics. These are editorial review criteria; a mechanical validator cannot prove factual truth or semantic originality. Missing evidence, policy violations, sensitive/high-risk subjects or unavailable approved media require human review instead of publication.

## Proposed lifecycle

1. Admin explicitly enables the recurring grant in Site Manager after viewing scope, duration, quotas, non-reversible media disclosure and revocation control. Store grant ID, revision, owner, site/connection binding, expiry and limits locally; never trust a grant or confirmation flag created by the scheduled caller.
2. Dedicated typed operation (working name `editorial.daily`) accepts only a new post manifest, article fields and approved image source manifest. No arbitrary existing target ID. Strict schema, native sanitization and permission checks, canonical digest, actual preview and validation before authorization. Use WordPress as editorial staging; GitHub carries only the authorized transport payload and sanitized evidence. Confidential material is forbidden in repository commands.
3. Site Manager evaluates grant, exact plan digest, connection generation, freshness, article/asset constraints and quota. Reserve the local day and unique article ID atomically before any mutation; persistent reservation survives a process crash. Recheck grant/revision before each material step. Revocation blocks further writes immediately; does not silently delete existing artifacts.
4. Create only a pipeline-owned draft, ingest verified media through existing bounded native adapter, verify attachment, ALT, featured image and normalized content. Prevent human-edited or foreign drafts and shared media from being overwritten. Plan and verify each step under a narrowly typed internal authority tied to this reservation, not the public manual confirmation boolean. Do not hold an unbounded transaction across network calls.
5. Publish only that unchanged pipeline-owned draft when all prerequisites pass and grant is still valid. Recheck revision, permissions, day, reservation, duplicate slug and content fingerprint, and native publication permission. Verify WordPress published state and permalink. Independent public GET checks HTTP, canonical, indexability, schema/metadata and image; public verification failure is reported separately from native publication.
6. Persist append-only bounded audit events: policy ID/revision, run/reservation ID, content and asset digests, local date, plan IDs, operation statuses, post/attachment IDs, verification and error codes. Never secrets, private content or raw media. Keep daily quota/idempotency ledger longer than the ordinary plan TTL, with documented bounded retention and durable uniqueness.
7. Same successful run is an idempotent readback. Different payload with same run ID is rejected. Ambiguous writes block further automatic attempts; manual reconciliation uses actual WordPress state and retains the consumed/reserved quota until a human decides. No backfill bursts. Rollback remains independently authorized and stale-safe; public media may remain after failure, and already published content may have been cached or indexed.

## Implementation sequence

A. Local policy/grant and reservation/ledger, strict scope checks, revocation UI and isolated tests; disabled by default.
B. WordPress-owned editorial coordinator reusing existing native content/media services, with failure reconciliation and actual verification. No change to public manual apply contracts.
C. Separate MCP/Gateway schema/registry/transport, immutable source handoff, sanitized receipts and scheduled agent integration. No generic executor.
D. Test against disposable WordPress, including concurrency, revocation and failure injection. Release official plugin/MCP only after green CI and reviewed evidence; production activation is a separate explicit operation.
E. Activate the bounded pilot only after admin approval and verify one real article end-to-end before declaring autonomous publishing operational.

## Mandatory acceptance cases

| Case | Expected |
|---|---|
| No grant, expired, revoked or wrong generation/site/principal | No mutation |
| Manual operation without exact human approval | Still rejected |
| Grant valid, eligible new post | One verified new public post |
| Two concurrent runs for same day | At most one reserved; no duplicate |
| Same ID and digest replay | Readback only |
| Same ID different digest, same slug, existing or human-edited target | Reject |
| Unapproved image source, wrong digest, missing ALT/featured image | No publication |
| Revocation or stale draft between phases | Stop, reconcile, no further writes |
| Failure after creation/upload/publish with uncertain outcome | Quarantine reservation, no automatic retry |
| Native publish verified, public HTTP check fails | Report published native / public verification incomplete |
| Unrelated WordPress with feature disabled | Existing behavior unchanged |

## Out of scope

General scheduled site edits, deleting content, publication of existing drafts, bulk/backdated publication, bypassing native capabilities, changes to other domains, relaxing manual approvals, and granting authority via an automation prompt or GitHub commit.

Approval of this ADR authorizes development of the proposed design only. It is not approval to activate a production grant or publish an article. The exact pilot configuration and deployment remain separately reviewable.
