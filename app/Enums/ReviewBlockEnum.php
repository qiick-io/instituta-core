<?php

declare(strict_types=1);

namespace App\Enums;

/** Why an entry cannot be prepared or confirmed as the person chose it (#784, #812). */
enum ReviewBlockEnum: string
{
    case FourEyes = 'four_eyes';
    /** The person's own key proposed the lesson and someone else can approve it. They can still reject it. */
    case LessonIssuer = 'lesson_issuer';
    /** The key behind the proposal was revoked, expired, replaced by one that may not do this, or lost its access. */
    case ProposerKeyRevoked = 'proposer_key_revoked';
    case ProposerKeyExpired = 'proposer_key_expired';
    case ProposerKeyReplaced = 'proposer_key_replaced';
    case ProposerAccess = 'proposer_access';
    case Permission = 'permission';
    case Expired = 'expired';
    case HighRiskAlone = 'high_risk_alone';
    case ConflictingChange = 'conflicting_change';
    case TooManyDocuments = 'too_many_documents';
    case Changed = 'changed';
    case ChangeUnavailable = 'change_unavailable';
    /** The task record of a lesson was deleted, so its text is hidden and it can only be discarded. */
    case LessonRecordDeleted = 'lesson_record_deleted';
    /** A task record of a lesson changed or is hidden from this reader. */
    case LessonRecordUnavailable = 'lesson_record_unavailable';
    case OwnAccess = 'own_access';
    case AlreadyMember = 'already_member';
    case NoChange = 'no_change';
    case NoRoleLeft = 'no_role_left';
    case NotShorter = 'not_shorter';

    /** Only the proposal lost its proposer. A person can still reject it. */
    public function isProposerGone(): bool
    {
        return in_array($this, [self::ProposerKeyRevoked, self::ProposerKeyExpired, self::ProposerKeyReplaced, self::ProposerAccess], true);
    }
}
