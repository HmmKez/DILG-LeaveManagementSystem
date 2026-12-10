<?php

namespace App\Http\Controllers;

use App\Models\HRSupervisor;
use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Support\PrivateFiles;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves attachments and signature images from private storage, after the
 * login check (route group) and the policy check here (flaws S4, C8).
 * Files are sent inline so images and PDFs still open in the browser.
 */
class FileController extends Controller
{
    public function leaveAttachment(Leave $leave, int $index): BinaryFileResponse
    {
        $this->authorize('viewAttachments', $leave);

        $path = $leave->attachmentPaths()[$index] ?? null;

        return $this->send($path);
    }

    public function leaveSignature(Leave $leave): BinaryFileResponse
    {
        $this->authorize('view', $leave);

        return $this->send($leave->signature);
    }

    public function ctoSignature(OvertimeRequest $overtimeRequest): BinaryFileResponse
    {
        $this->authorize('view', $overtimeRequest);

        return $this->send($overtimeRequest->signature);
    }

    /** The logged-in user's own saved signature (shown as a preview on filing forms). */
    public function mySignature(): BinaryFileResponse
    {
        return $this->send(Auth::user()->signature_path);
    }

    /** Signatures of the official signatories, managed by HR. */
    public function officialSignature(HRSupervisor $official, string $which): BinaryFileResponse
    {
        abort_unless(Auth::user()->role === 'hr', 403);

        return $this->send($which === 'hr' ? $official->hr_signature : $official->supervisor_signature);
    }

    private function send(?string $path): BinaryFileResponse
    {
        $absolute = PrivateFiles::absolutePath($path);

        abort_if($absolute === null, 404);

        $response = response()->file($absolute, ['X-Content-Type-Options' => 'nosniff']);

        // BinaryFileResponse defaults to "public"; never let a proxy cache these files.
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
