<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use App\Models\Product;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stores client and product logos privately and exposes routes that recheck the record's access.
 * Only raster images are accepted by the upload requests and served inline.
 */
final class LogoStorageService
{
    public function __construct(private readonly PrivateFileStorageService $files) {}

    /**
     * The logo path to keep after a form save.
     *
     * @param  'companies'|'products'  $folder
     */
    public function update(string $organisationId, ?string $currentPath, ?UploadedFile $upload, bool $shouldRemove, string $folder): ?string
    {
        if ($upload === null && ! $shouldRemove) {
            return $currentPath;
        }

        if ($upload === null) {
            $this->delete($organisationId, $currentPath, $folder);

            return null;
        }

        $prefix = 'logos/'.$folder.'/';
        $filename = $upload->hashName();
        $path = $prefix.$filename;
        $objectPath = $this->files->scopedPath($organisationId, $path, $prefix);
        $storedPath = $this->files->disk()->putFileAs(dirname($objectPath), $upload, $filename, ['visibility' => 'private']);

        if ($storedPath === false) {
            throw new RuntimeException('Could not store the private logo.');
        }

        $this->delete($organisationId, $currentPath, $folder);

        return $path;
    }

    /** @param 'companies'|'products' $folder */
    public function delete(string $organisationId, ?string $path, string $folder): void
    {
        if ($path !== null && $path !== '') {
            $objectPath = $this->files->scopedPath($organisationId, $path, 'logos/'.$folder.'/');
            $this->files->disk()->delete($objectPath);
        }
    }

    public function url(Company|Product $record): ?string
    {
        if ($record->logo_path === null || $record->logo_path === '') {
            return null;
        }

        return $record instanceof Company
            ? route('clients.logo', ['company' => $record], absolute: false)
            : route('clients.products.logo', ['company' => $record->company_id, 'product' => $record], absolute: false);
    }

    /** @param 'companies'|'products' $folder */
    public function stream(string $organisationId, ?string $path, string $folder): StreamedResponse
    {
        abort_if($path === null, 404);

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => abort(404),
        };

        return $this->files->stream($organisationId, $path, 'logos/'.$folder.'/', ['Content-Type' => $mime]);
    }
}
