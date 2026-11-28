<?php
declare(strict_types=1);

namespace SiteManager\Adapters\WordPress;

use Throwable;

/**
 * Internal fail-closed sequencing only. No public endpoint, native mutation
 * implementation, or grant bypass. Never resume a reserved run automatically.
 */
final class RecurringEditorialCoordinator
{
    private const PHASES = ['create_draft','upload_image','apply_alt','assign_featured','publish'];

    public function __construct(private readonly RecurringEditorialRuntime $runtime) {}

    /** @return array<string,mixed> Bounded evidence, no article body or asset bytes. */
    public function run(array $manifest): array
    {
        $result = ['status'=>'preflight_denied','reservation_id'=>null,'post_id'=>null,
            'attachment_id'=>null,'native_published'=>false,'public_verified'=>false,'completed_phases'=>[]];
        try {
            $prepared = $this->runtime->preflight($manifest);
            if (null === $prepared) { return $result; }
            $reservation = $this->runtime->reserve($prepared);
            $id = $reservation['reservation_id'] ?? null;
            if (($reservation['status'] ?? null) === 'readback_only' && is_int($id) && $id > 0) {
                $result['status']='readback_only';
                $result['reservation_id']=$id;
                return $result;
            }
            if (($reservation['status'] ?? null) !== 'reserved' || !is_int($id) || $id < 1) {
                $result['status']='reservation_denied_or_uncertain';
                return $result;
            }
        } catch (Throwable) {
            $result['status']='preflight_or_reservation_uncertain';
            return $result;
        }
        $result['reservation_id']=$id;
        $evidence=[];
        foreach (self::PHASES as $phase) {
            $result['phase']=$phase;
            $result['status']='requires_reconciliation';
            try {
                if (!$this->runtime->authorizePhase($phase,$prepared,$id,$evidence)) {
                    $result['status']='authorization_denied';
                    return $result;
                }
                if (!$this->runtime->beginPhase($id,$phase)) { return $result; }
                // A failed journal write or revoked grant must not lead to mutation.
                if (!$this->runtime->authorizePhase($phase,$prepared,$id,$evidence)) {
                    $this->runtime->finishPhase($id,$phase,['verified'=>false,'status'=>'not_executed']);
                    $result['status']='authorization_denied';
                    return $result;
                }
                $post=$result['post_id'];
                $image=$result['attachment_id'];
                $raw=match($phase) {
                    'create_draft'=>$this->runtime->createDraft($prepared,$id),
                    'upload_image'=>$this->runtime->uploadImage($prepared,$id,$post),
                    'apply_alt'=>$this->runtime->applyAlt($prepared,$id,$post,$image),
                    'assign_featured'=>$this->runtime->assignFeatured($prepared,$id,$post,$image),
                    'publish'=>$this->runtime->publish($prepared,$id,$post,$image),
                };
                $receipt=$this->receipt($phase,$raw,$post,$image);
                if (!$receipt['verified']) {
                    $this->runtime->finishPhase($id,$phase,$receipt);
                    return $result;
                }
                // Retain known native IDs/state even if durable receipt write fails.
                $result['post_id']=$receipt['post_id'];
                if (isset($receipt['attachment_id'])) { $result['attachment_id']=$receipt['attachment_id']; }
                if ($phase==='publish') { $result['native_published']=true; }
                if (!$this->runtime->finishPhase($id,$phase,$receipt)) { return $result; }
                $evidence[$phase]=$receipt;
                $result['completed_phases'][]=$phase;
            } catch (Throwable) {
                // A write may have happened. Leave the reservation consumed.
                return $result;
            }
        }

        $result['phase']='public_readback';
        $result['status']='published_public_verification_incomplete';
        try {
            if (!$this->runtime->beginPhase($id,'public_readback')) { return $result; }
            $public=$this->runtime->publicReadback($prepared,$result['post_id'],$result['attachment_id']);
            $checks=['canonical_exact','indexable','schema_present','description_present','featured_image_present'];
            $verified=($public['verified']??null)===true && ($public['http_status']??null)===200;
            $safe=['http_status'=>is_int($public['http_status']??null) && $public['http_status']>=100 && $public['http_status']<=599 ? $public['http_status']:null];
            foreach ($checks as $key) {
                $safe[$key]=($public[$key]??null)===true;
                $verified=$verified && $safe[$key];
            }
            $safe['verified']=$verified;
            $safe['status']=$verified?'verified':'public_verification_incomplete';
            if (!$this->runtime->finishPhase($id,'public_readback',$safe)) { return $result; }
            if ($verified) {
                $result['public_verified']=true;
                $result['status']='verified';
                $result['completed_phases'][]='public_readback';
            }
        } catch (Throwable) { /* Native publication is already verified. Never repeat. */ }
        return $result;
    }

    /** Normalize only the explicitly permitted evidence. */
    private function receipt(string $phase,array $raw,?int $post,?int $image): array
    {
        $failed=['verified'=>false,'status'=>'requires_reconciliation'];
        foreach (['post_id','attachment_id'] as $key) {
            if (is_int($raw[$key]??null) && $raw[$key]>0) { $failed['candidate_'.$key]=$raw[$key]; }
        }
        if (($raw['verified']??null)!==true || ($raw['status']??null)!=='verified'
            || ($raw['post_type']??null)!=='post'
            || ($raw['post_status']??null)!==($phase==='publish'?'publish':'draft')
            || !is_int($raw['post_id']??null) || $raw['post_id']<1
            || ($post!==null && $raw['post_id']!==$post)
            || !$this->digest($raw['post_fingerprint']??null)
            || !is_string($raw['plan_id']??null) || !preg_match('/^sm-plan-[a-f0-9]{24}$/D',$raw['plan_id'])) {
            return $failed;
        }
        $safe=['verified'=>true,'status'=>'verified','plan_id'=>$raw['plan_id'],'post_id'=>$raw['post_id'],
            'post_type'=>'post','post_status'=>$raw['post_status'],'post_fingerprint'=>$raw['post_fingerprint']];
        if ($phase!=='create_draft') {
            if (!is_int($raw['attachment_id']??null) || $raw['attachment_id']<1
                || $raw['attachment_id']===$raw['post_id']
                || ($image!==null && $raw['attachment_id']!==$image)
                || ($raw['attachment_parent_id']??null)!==$raw['post_id']
                || !$this->digest($raw['attachment_fingerprint']??null)
                || ($raw['mime']??null)!=='image/webp') { return $failed; }
            $safe+=['attachment_id'=>$raw['attachment_id'],'attachment_parent_id'=>$raw['post_id'],
                'attachment_fingerprint'=>$raw['attachment_fingerprint'],'mime'=>'image/webp'];
        }
        if (in_array($phase,['apply_alt','assign_featured','publish'],true)) {
            if (($raw['alt_verified']??null)!==true) { return $failed; }
            $safe['alt_verified']=true;
        }
        if (in_array($phase,['assign_featured','publish'],true)) {
            if (($raw['featured_image_id']??null)!==$raw['attachment_id']) { return $failed; }
            $safe['featured_image_id']=$raw['attachment_id'];
        }
        return $safe;
    }

    private function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D',$value)===1;
    }
}
