<?php

declare(strict_types=1);

namespace App\Actions;

use App\Services\PrivateFileStorageService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stores the uploaded logo, dark logo and favicon on the private files disk (`branding/`) and saves
 * their paths in settings. A removed or replaced file is deleted from the disk.
 */
final class SaveBrandingFilesAction
{
    public function __construct(private SettingsRepositoryService $settings, private PrivateFileStorageService $files) {}

    /**
     * @param  array<string, UploadedFile>  $uploads  setting key (`project_logo`, …) → new file
     * @param  list<string>  $removals  setting keys to clear
     * @return array<string, string|null> the saved setting values
     */
    public function execute(array $uploads, array $removals): array
    {
        $current = $this->settings->all();
        $values = [];

        foreach (SettingsRepositoryService::BRANDING_ASSETS as $key) {
            $upload = $uploads[$key] ?? null;

            if ($upload === null && ! in_array($key, $removals, true)) {
                continue;
            }

            $values[$key] = $upload === null ? null : $this->store($upload);
        }

        if ($values !== []) {
            $this->settings->save($values);

            foreach (array_keys($values) as $key) {
                $this->delete($current[$key] ?? null);
            }
        }

        return $values;
    }

    /**
     * @throws RuntimeException when the disk refuses the file
     */
    private function store(UploadedFile $upload): string
    {
        $path = $upload->storeAs('branding', Str::random(20).'.'.strtolower($upload->getClientOriginalExtension()), $this->files->diskName());

        if ($path === false) {
            throw new RuntimeException('The branding file could not be stored.');
        }

        return $path;
    }

    private function delete(mixed $path): void
    {
        if (is_string($path) && $path !== '') {
            $this->files->diskWithLegacyBranding($path)->delete($path);
        }
    }
}
