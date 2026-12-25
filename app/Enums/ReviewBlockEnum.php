<?php

declare(strict_types=1);

namespace App\Enums;

/** Why an entry cannot be prepared or confirmed as the person chose it (#784, #812). */
enum ReviewBlockEnum: string
{
    case FourEyes = 'four_eyes';
    /** The person's own key proposed the lesson and someone else can approve it. They can still reject it. */
    case LessonIssuer = 'lesson_issuer';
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
}
