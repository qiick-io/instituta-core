<?php

declare(strict_types=1);

namespace App\Enums;

/** The fixed reasons behind a risk level (#784). The first ones in this order explain it best. */
enum ProposalRiskReasonEnum: string
{
    case Governing = 'governing';
    case Authoritative = 'authoritative';
    case ClassificationChanged = 'classification_changed';
    case VisibilityChanged = 'visibility_changed';
    case AreaChanged = 'area_changed';
    case Deletes = 'deletes';
    case Restores = 'restores';
    case HiddenCharacters = 'hidden_characters';
    case SummaryNotInBody = 'summary_not_in_body';
    case Commands = 'commands';
    case EmbeddedContent = 'embedded_content';
    case CitationChanged = 'citation_changed';
    case BaseChanged = 'base_changed';
    case PathTaken = 'path_taken';
    case OverlappingProposal = 'overlapping_proposal';
    case ChangeUnavailable = 'change_unavailable';
    case NewLinks = 'new_links';
    case UpdatesExisting = 'updates_existing';
    case NoVerifiedSource = 'no_verified_source';
    case OtherType = 'other_type';
    case LongDocument = 'long_document';

    public function risk(): ProposalRiskEnum
    {
        return match ($this) {
            self::NewLinks, self::UpdatesExisting, self::NoVerifiedSource, self::OtherType, self::LongDocument => ProposalRiskEnum::Medium,
            default => ProposalRiskEnum::High,
        };
    }

    /** Completes "because …" in the summary sentence. */
    public function explanation(): string
    {
        return match ($this) {
            self::Governing => __('it changes a rule or decision that agents follow'),
            self::Authoritative => __('it changes authoritative content'),
            self::ClassificationChanged => __('it changes the type, status, severity or trust'),
            self::VisibilityChanged => __('it changes who can see the content'),
            self::AreaChanged => __('it moves the content to another area'),
            self::Deletes => __('it deletes a document'),
            self::Restores => __('it restores an earlier version'),
            self::HiddenCharacters => __('it contains hidden characters'),
            self::SummaryNotInBody => __('the statement agents receive differs from the document text'),
            self::Commands => __('it adds commands'),
            self::EmbeddedContent => __('it adds images or embedded content'),
            self::CitationChanged => __('a cited source changed since the draft was saved'),
            self::BaseChanged => __('the document changed since the proposal was written'),
            self::PathTaken => __('another document already uses this path'),
            self::OverlappingProposal => __('another open proposal changes the same content'),
            self::ChangeUnavailable => __('the change is too large or incomplete to compare line by line'),
            self::NewLinks => __('it adds links'),
            self::UpdatesExisting => __('it changes an existing document'),
            self::NoVerifiedSource => __('it has no verified source'),
            self::OtherType => __('it is not an ordinary note'),
            self::LongDocument => __('it is a long document'),
        };
    }
}
