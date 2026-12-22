<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\IndexActivityLogRequest;
use App\Http\Resources\ActivityLogResource;
use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityLogQueryService;
use App\Services\FilterableActivityEventsService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Organisation-owner Activity (audit) log browser with JSON/CSV export.
 */
final class ActivityLogController extends Controller
{
    /**
     * ponytail: sync stream cap — queue/zip export if product needs more than 10k rows.
     */
    private const EXPORT_ROW_LIMIT = 10_000;

    public function __construct(
        private readonly ActivityLogQueryService $activityLogs,
        private readonly SettingsRepositoryService $settings,
    ) {}

    public function index(IndexActivityLogRequest $request): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        $organisationId = $this->activityLogs->organisationIdForOwner($user);
        $filters = $this->activityLogs->resolvedFilters($request);
        $retentionDays = $this->settings->activityRetentionDays();

        if ($organisationId === null) {
            return Inertia::render('activity/index', [
                'is_owner' => false,
                'activityLogs' => [
                    'data' => [],
                    'links' => [],
                    'meta' => [
                        'current_page' => 1,
                        'last_page' => 1,
                        'per_page' => IndexActivityLogRequest::LIST_DEFAULT_PER_PAGE,
                        'total' => 0,
                        'from' => null,
                        'to' => null,
                    ],
                ],
                'causers' => [],
                'events' => FilterableActivityEventsService::all(),
                'logNames' => $this->activityLogs->logNames(),
                'filters' => $filters,
                'retention_days' => $retentionDays,
                'exportRowLimit' => self::EXPORT_ROW_LIMIT,
            ]);
        }

        $paginator = $this->activityLogs
            ->paginate($organisationId, $filters, $request->perPage())
            ->withQueryString();

        return Inertia::render('activity/index', [
            'is_owner' => true,
            'activityLogs' => ActivityLogResource::collection($paginator),
            'causers' => $this->activityLogs->causersForOrganisation($organisationId),
            'events' => FilterableActivityEventsService::all(),
            'logNames' => $this->activityLogs->logNames(),
            'filters' => $filters,
            'retention_days' => $retentionDays,
            'exportRowLimit' => self::EXPORT_ROW_LIMIT,
        ]);
    }

    /**
     * Stream filtered activity logs as CSV or JSON (same filters and perimeter as index).
     *
     * Side effects: writes an `activity_exported` audit row after the stream finishes.
     */
    public function export(IndexActivityLogRequest $request): StreamedResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        $organisationId = $this->activityLogs->organisationIdForOwner($user);

        abort_if($organisationId === null, 403);

        $format = strtolower($request->string('format')->toString());

        if (! in_array($format, ['csv', 'json'], true)) {
            $format = 'csv';
        }

        $filters = $this->activityLogs->resolvedFilters($request);
        $activities = $this->activityLogs->filteredQuery($organisationId, $filters)
            ->limit(self::EXPORT_ROW_LIMIT)
            ->lazyByIdDesc(200);
        $stamp = now('UTC')->format('Y-m-d-His');
        $filename = "activity-logs-{$stamp}.{$format}";

        $logExport = function (int $rowCount) use ($user, $format, $filters, $organisationId): void {
            activity()
                ->causedBy($user)
                ->event('activity_exported')
                ->withProperties([
                    'format' => $format,
                    'filters' => $filters,
                    'row_count' => $rowCount,
                    'organisation_id' => $organisationId,
                ])
                ->useLog('default')
                ->log('Activity log exported');
        };

        if ($format === 'json') {
            return response()->streamDownload(function () use ($activities, $logExport): void {
                echo '[';
                $isFirst = true;
                $rowCount = 0;

                foreach ($activities as $activity) {
                    /** @var Activity $activity */
                    if (! $isFirst) {
                        echo ',';
                    }

                    $isFirst = false;
                    $rowCount++;
                    echo json_encode($this->exportRow($activity), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }

                echo ']';
                $logExport($rowCount);
            }, $filename, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }

        return response()->streamDownload(function () use ($activities, $logExport): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                return;
            }

            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'id',
                'created_at',
                'log_name',
                'event',
                'description',
                'causer_id',
                'causer_email',
                'subject_type',
                'subject_id',
                'properties',
            ]);

            $rowCount = 0;

            foreach ($activities as $activity) {
                /** @var Activity $activity */
                $row = $this->exportRow($activity);
                $rowCount++;
                fputcsv($output, [
                    $this->csvSafeCell($row['id']),
                    $this->csvSafeCell($row['created_at']),
                    $this->csvSafeCell($row['log_name']),
                    $this->csvSafeCell($row['event']),
                    $this->csvSafeCell($row['description']),
                    $this->csvSafeCell($row['causer_id']),
                    $this->csvSafeCell($row['causer_email']),
                    $this->csvSafeCell($row['subject_type']),
                    $this->csvSafeCell($row['subject_id']),
                    $this->csvSafeCell($row['properties']),
                ]);
            }

            fclose($output);
            $logExport($rowCount);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Same public fields as {@see ActivityLogResource}: UUIDs, short subject type names,
     * and a null email for soft-deleted causers (never database keys or trashed emails).
     *
     * @return array{
     *     id: string,
     *     created_at: string|null,
     *     log_name: string|null,
     *     event: string|null,
     *     description: string|null,
     *     causer_id: string|null,
     *     causer_email: string|null,
     *     subject_type: string|null,
     *     subject_id: string|null,
     *     properties: string
     * }
     */
    private function exportRow(Activity $activity): array
    {
        $causer = $activity->causer;
        $subject = $activity->subject;
        $causerEmail = null;

        if ($causer instanceof User && ! $causer->trashed()) {
            $causerEmail = $causer->email;
        }

        return [
            'id' => $activity->public_id,
            'created_at' => $activity->created_at?->toIso8601String(),
            'log_name' => $activity->log_name,
            'event' => $activity->event,
            'description' => $activity->description,
            'causer_id' => $this->publicIdForModel($causer),
            'causer_email' => $causerEmail,
            'subject_type' => $subject !== null ? class_basename((string) $activity->subject_type) : null,
            'subject_id' => $this->publicIdForModel($subject),
            'properties' => json_encode($activity->properties?->toArray() ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        ];
    }

    /**
     * A public UUID from the model's public_id or from a UUID primary key.
     */
    private function publicIdForModel(?Model $model): ?string
    {
        if ($model === null) {
            return null;
        }

        if (array_key_exists('public_id', $model->getAttributes())) {
            $publicId = $model->getAttribute('public_id');

            if (is_string($publicId) && Str::isUuid($publicId)) {
                return $publicId;
            }
        }

        $databaseKey = $model->getKey();

        return is_string($databaseKey) && Str::isUuid($databaseKey) ? $databaseKey : null;
    }

    private function csvSafeCell(mixed $value): string
    {
        $string = match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            default => '',
        };

        if ($string !== '' && preg_match('/^[=+\-@\t\r]/', $string) === 1) {
            return "'{$string}";
        }

        return $string;
    }
}
