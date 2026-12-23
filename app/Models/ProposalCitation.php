<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A quote the server found word for word in a section when the draft was saved (#753).
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $proposal_id
 * @property string $item_id
 * @property string|null $item_revision_id
 * @property string $anchor
 * @property string $section_hash
 * @property string|null $quote Cleared with the native draft body once a person decides.
 */
#[Hidden(['quote'])]
final class ProposalCitation extends Model
{
    use HasUuids;
}
