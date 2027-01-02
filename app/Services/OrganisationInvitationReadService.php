<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\CursorPaginator;

/** Reads pending invitations and scope choices within the active organisation. */
final class OrganisationInvitationReadService
{
    public const int PAGE_SIZE = 25;

    /** @return CursorPaginator<int, OrganisationInvitation> */
    public function pending(Organisation $organisation): CursorPaginator
    {
        return OrganisationInvitation::query()->where('organisation_id', $organisation->id)->whereNull('accepted_at')
            ->with(['company:id,name', 'product:id,name'])
            ->orderByDesc('created_at')->orderByDesc('public_id')->cursorPaginate(self::PAGE_SIZE);
    }

    /** @return CursorPaginator<int, Company>|CursorPaginator<int, Product> */
    public function options(Organisation $organisation, string $kind, string $search): CursorPaginator
    {
        $companies = Company::query()->where('organisation_id', $organisation->id);
        $query = $kind === 'product'
            ? Product::query()->whereIn('company_id', $companies->select('id'))
            : $companies;

        $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $query->when($search !== '', fn (Builder $choices) => $choices->whereRaw("lower(name) like lower(?) escape '!'", [$pattern]))
            ->orderBy('name')->orderBy('id')->cursorPaginate(self::PAGE_SIZE, ['id', 'name'])->withQueryString();
    }
}
