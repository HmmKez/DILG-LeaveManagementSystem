<?php

namespace App\Http\Controllers;

use App\Models\Leave;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Models\HRSupervisor;
use Illuminate\Support\Facades\Storage;

class PrivateFileController extends Controller
{
    public function show(string $path)
    {
        if (!auth()->check()) {
            return redirect()->route('login');
        }

        abort_unless(preg_match('#^(signatures|leave_files)/[^/\\\\]+$#D', $path) && !str_contains($path, '..'), 404);
        $user = auth()->user();
        $allowed = false;
        foreach (Leave::where('signature', $path)->orWhereJsonContains('leave_files', $path)->get() as $leave) {
            $medical = in_array($leave->leave_type, ['Sick Leave', 'Wellness Leave'], true);
            if ($user->can('view', $leave) && ($leave->signature === $path || !$medical || $user->id === $leave->user_id || $user->role === 'hr')) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed && str_starts_with($path, 'signatures/')) {
            $allowed = $user->signature_path === $path
                || OvertimeRequest::where('signature', $path)->get()->contains(fn ($record) => $user->can('view', $record))
                || ($user->role === 'hr' && HRSupervisor::where('hr_signature', $path)->orWhere('supervisor_signature', $path)->exists());
        }
        abort_unless($allowed, 403);
        abort_unless(Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }
}
