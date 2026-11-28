<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Pure decision layer for the proposed recurring editorial capability.
 * Not a REST endpoint, a permission grant, or an executable publication path.
 * Grant and context MUST be assembled by the trusted local adapter, never
 * hydrated from an editorial caller's request. Clock is injected by that adapter.
 */
final class RecurringEditorialPolicy
{
    public const SCOPE = 'editorial.daily.write';
    public const MAX_DAYS = 30;

    /**
     * @return array{allowed:bool,reason:string,local_day:?string}
     */
    public function decide(?array $grant, array $context, DateTimeImmutable $now): array
    {
        $deny = static fn(string $reason): array => ['allowed'=>false,'reason'=>$reason,'local_day'=>null];
        if (null === $grant || ($grant['enabled'] ?? null) !== true) {
            return $deny('grant_disabled');
        }
        foreach (['grant_id','site_identity','connection_id','timezone','language'] as $key) {
            if (!is_string($grant[$key] ?? null) || trim($grant[$key]) === '') {
                return $deny('invalid_grant');
            }
        }
        foreach (['revision','generation','principal_id','owner_id','author_id','category_id','activated_epoch','expires_epoch'] as $key) {
            if (!is_int($grant[$key] ?? null) || $grant[$key] < 1) {
                return $deny('invalid_grant');
            }
        }
        if (($grant['max_posts_per_day'] ?? null) !== 1 || ($grant['media_required'] ?? null) !== true) {
            return $deny('invalid_grant');
        }
        if (!preg_match('/^smc_[a-f0-9]{32}$/D', $grant['connection_id'])
            || !preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/D', $grant['language'])) {
            return $deny('invalid_grant');
        }
        try {
            $tz = new DateTimeZone($grant['timezone']);
            $start = (new DateTimeImmutable('@'.$grant['activated_epoch']))->setTimezone($tz);
            $limit = $start->modify('+'.self::MAX_DAYS.' days')->getTimestamp();
        } catch (Throwable) {
            return $deny('invalid_grant');
        }
        if ($grant['expires_epoch'] <= $grant['activated_epoch'] || $grant['expires_epoch'] > $limit) {
            return $deny('invalid_grant');
        }
        if ($now->getTimestamp() < $grant['activated_epoch'] || $now->getTimestamp() >= $grant['expires_epoch']) {
            return $deny('grant_outside_window');
        }
        if (($context['connection_enabled'] ?? null) !== true
            || ($context['native_permissions_verified'] ?? null) !== true
            || !is_array($context['scopes'] ?? null)
            || !in_array(self::SCOPE, $context['scopes'], true)) {
            return $deny('scope_or_permission_denied');
        }
        foreach (['site_identity','connection_id','generation','principal_id','timezone'] as $key) {
            if (($context[$key] ?? null) !== $grant[$key]) {
                return $deny('binding_mismatch');
            }
        }
        // Reservation snapshots are bound to a particular grant revision.
        if (($context['grant_id'] ?? null) !== $grant['grant_id']
            || ($context['revision'] ?? null) !== $grant['revision']) {
            return $deny('grant_revision_mismatch');
        }
        if (($context['operation'] ?? null) !== 'editorial.daily'
            || ($context['post_type'] ?? null) !== 'post'
            || ($context['language'] ?? null) !== $grant['language']
            || ($context['author_id'] ?? null) !== $grant['author_id']
            || ($context['category_id'] ?? null) !== $grant['category_id']
            || ($context['new_article_only'] ?? null) !== true) {
            return $deny('outside_editorial_scope');
        }
        $day = $now->setTimezone($tz)->format('Y-m-d');
        if (($context['reserved_day'] ?? $day) !== $day) {
            return $deny('reservation_day_mismatch');
        }
        return ['allowed'=>true,'reason'=>'eligible_for_reservation','local_day'=>$day];
    }
}
