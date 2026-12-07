<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppliesPerimeterScopeTrait;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** An old path with the access coordinates it had when the item left it. */
#[Fillable(['item_id', 'source_id', 'organisation_id', 'company_id', 'product_id', 'path', 'area', 'visibility', 'vault_version_id', 'personal_data_consent_id'])]
class ItemAlias extends Model
{
    use AppliesPerimeterScopeTrait, HasUuids;

    public $timestamps = false;
}
