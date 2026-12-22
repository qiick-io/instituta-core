<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Brain\Data\PerimeterData;
use App\Models\Company;
use App\Services\ApiKeyIssuerService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use App\Services\ClientExportService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'instituta:export')]
class InstitutaExportCommand extends Command
{
    protected $signature = 'instituta:export
        {company : Company UUID or slug}
        {--path= : Local destination directory (default: configured private files disk)}';

    protected $description = 'Export a client company subtree (manifest + index JSON)';

    public function handle(ClientExportService $exporter, ApiKeyIssuerService $keys, BrainRequestScopeService $scopes, BrainPerimeterQueryService $queries): int
    {
        $credential = $keys->verifiedConsoleCredential();

        if ($credential === null) {
            $this->error('Set INSTITUTA_API_KEY to a credential that can export this company.');

            return self::FAILURE;
        }

        try {
            $perimeter = $scopes->fromApiKey($credential);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return app(BrainPerimeterActorResolverService::class)->forConsoleCredential($credential, fn (): int => $this->export($exporter, $queries, $perimeter));
    }

    private function export(ClientExportService $exporter, BrainPerimeterQueryService $queries, PerimeterData $perimeter): int
    {
        $ref = (string) $this->argument('company');
        $company = $queries->restrict(Company::query(), $perimeter, BrainResourceRegistryService::EXPORT)
            ->where(function ($query) use ($ref): void {
                $query->where('slug', $ref);

                if (Str::isUuid($ref)) {
                    $query->orWhere('id', $ref);
                }
            })
            ->first();

        if ($company === null) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        try {
            $result = $exporter->export(
                company: $company,
                perimeter: $perimeter,
                destination: is_string($this->option('path')) && $this->option('path') !== ''
                    ? (string) $this->option('path')
                    : null,
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Client export written.');
        $this->line('path: '.$result['path']);
        $this->line('offboarding: '.$result['request']->id);
        $this->line('items: '.$result['manifest']['counts']['items']);

        return self::SUCCESS;
    }
}
