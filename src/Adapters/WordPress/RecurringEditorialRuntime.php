<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

/**
 * Internal ports for a single editorial reservation. Implementations must
 * resolve trusted local identity, grant, source and ownership, never accept
 * caller assertions of these facts. No production implementation is wired.
 */
interface RecurringEditorialRuntime
{
    /** Strict normalized manifest and immutable source verified, no mutation. */
    public function preflight(array $manifest): ?array;
    /** Reserve using the atomic local ledger; returns reserved or readback-only. */
    public function reserve(array $prepared): array;
    /** Re-read policy, reservation, grant revision and target fingerprints. */
    public function authorizePhase(string $phase, array $prepared, int $reservationId, array $evidence): bool;
    /** Durable write-ahead journal; false means stop, never execute a step. */
    public function beginPhase(int $reservationId, string $phase): bool;
    /** Durable receipt; false means stop and require reconciliation. */
    public function finishPhase(int $reservationId, string $phase, array $receipt): bool;
    /** Each method returns native read-back evidence, not just a successful call. */
    public function createDraft(array $prepared, int $reservationId): array;
    public function uploadImage(array $prepared, int $reservationId, int $postId): array;
    public function applyAlt(array $prepared, int $reservationId, int $postId, int $attachmentId): array;
    public function assignFeatured(array $prepared, int $reservationId, int $postId, int $attachmentId): array;
    public function publish(array $prepared, int $reservationId, int $postId, int $attachmentId): array;
    /** Independent public-only verification; no mutation. */
    public function publicReadback(array $prepared, int $postId, int $attachmentId): array;
}
