<?php

declare(strict_types=1);

namespace App\Http\Controllers\Brain;

use App\Actions\UploadNativeDocumentAction;
use App\Data\DocumentReplacementData;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Exceptions\ContractException;
use App\Exceptions\DocumentUploadRejectedException;
use App\Http\Requests\Brain\StoreDocumentUploadRequest;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/** Saves one uploaded file as a native document and reports its status to the drop zone (#338). */
final class DocumentUploadController
{
    public function __invoke(StoreDocumentUploadRequest $request, SessionPerimeterService $sessions, UploadNativeDocumentAction $upload): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        try {
            $proposal = $upload->execute(
                $sessions->requirePerimeter($request),
                $user,
                $file,
                (string) $request->validated('request_id'),
                (string) $request->validated('scope_id'),
                DocumentReplacementData::fromValidated($request->validated()),
            );
        } catch (DocumentUploadRejectedException $exception) {
            return response()->json(['status' => 'rejected', 'reason' => $exception->reason->value], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ContractException $exception) {
            // Screening, stale versions and path conflicts keep the message every other surface shows.
            return response()->json([
                'status' => 'rejected', 'reason' => 'refused', 'code' => $exception->errorCode->value, 'message' => $exception->getMessage(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $isPublished = $proposal->materialisation_status === ProposalMaterialisationStatusEnum::Applied;

        return response()->json([
            'status' => $isPublished ? 'published' : 'in_review',
            'proposal_id' => $proposal->id,
            'stable_key' => $proposal->stable_key,
            'url' => $isPublished ? route('explorer.show', $proposal->stable_key) : route('review.proposals.show', $proposal),
        ], Response::HTTP_CREATED);
    }
}
