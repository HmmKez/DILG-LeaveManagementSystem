<?php

namespace App\Http\Controllers;

use App\Models\CocActivity;
use App\Models\CocLog;
use App\Models\User;
use App\Notifications\CocLogCreatedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class CocLogController extends Controller
{
    public function indexHR(Request $request)
    {
        $search = $request->input('search');
        $activities = CocActivity::query()->with('creator')->withCount('cocLogs')
            ->when($search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('activity_name', 'like', "%{$search}%")
                        ->orWhere('issuance', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate(10, ['*'], 'activities_page')
            ->withQueryString();

        $cocLogs = $this->logs($search)->paginate(10, ['*'], 'logs_page')->withQueryString();

        return view('hr.CTO.coclog', compact('activities', 'cocLogs', 'search'));
    }

    public function indexAdmin(Request $request)
    {
        $search = $request->input('search');
        $cocLogs = $this->logs($search)->paginate(10)->withQueryString();
        $users = User::orderBy('last_name')->orderBy('first_name')->get();
        $activities = CocActivity::orderByDesc('activity_date')->orderByDesc('id')->get();

        return view('admin.CTO.coclog', compact('cocLogs', 'users', 'activities', 'search'));
    }

    private function logs(?string $search)
    {
        return CocLog::where('is_expired', false)
            ->with(['user', 'creator', 'activity'])
            ->when($search, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('activity_name', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($query) use ($search) {
                            $query->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%")
                                ->orWhere('position', 'like', "%{$search}%");
                        });
                });
            })
            ->orderByDesc('expires_at')
            ->orderByDesc('id');
    }

    public function showHRCocLogs($id)
    {
        $coc = CocLog::find($id);
        return view('hr.CTO.show_coc', compact('coc'));
    }

    public function showAdminCocLogs($id)
    {
        $coc = CocLog::find($id);
        return view('admin.CTO.show_coc', compact('coc'));
    }

    public function storeActivity(Request $request)
    {
        $validated = $request->validateWithBag('createCocActivity', [
            'activity_name' => 'required|string|max:255',
            'activity_date' => 'required|date_format:Y-m-d',
            'issuance' => 'required|string|max:255',
            'attachments' => 'nullable|array',
            'attachments.*' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx|max:10240',
        ]);

        $attachments = [];
        try {
            foreach ($request->file('attachments', []) as $file) {
                $path = $file->store('coc-activity-attachments', 'local');
                if ($path === false) {
                    throw ValidationException::withMessages(['attachments' => 'The attachment could not be stored.'])
                        ->errorBag('createCocActivity');
                }
                $attachments[] = ['path' => $path, 'name' => $file->getClientOriginalName()];
            }

            CocActivity::create([
                'created_by' => auth()->id(),
                'activity_name' => $validated['activity_name'],
                'activity_date' => $validated['activity_date'],
                'issuance' => $validated['issuance'],
                'attachments' => $attachments,
            ]);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete(array_column($attachments, 'path'));
            throw $exception;
        }

        notify()->success('COC activity created successfully.');
        return redirect()->route('coc_logs.hr');
    }

    public function downloadAttachment(CocActivity $activity, int $attachment)
    {
        $file = ($activity->attachments ?? [])[$attachment] ?? null;
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->download($file['path'], $file['name'], ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request)
    {
        $validated = $request->validateWithBag('createCocLog', [
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'required|integer|distinct|exists:users,id',
            'coc_activity_id' => 'required|integer|exists:coc_activities,id',
            'coc_earned' => 'required|numeric|min:0.5|max:40|decimal:0,2',
        ]);

        $logs = DB::transaction(function () use ($validated) {
            $activity = CocActivity::lockForUpdate()->findOrFail($validated['coc_activity_id']);
            $users = User::whereIn('id', $validated['user_ids'])->orderBy('id')->lockForUpdate()->get();
            if ($users->count() !== count($validated['user_ids'])) {
                throw ValidationException::withMessages(['user_ids' => 'One or more selected employees no longer exist.'])
                    ->errorBag('createCocLog');
            }

            $alreadyIssued = $activity->cocLogs()->whereIn('user_id', $users->modelKeys())->pluck('user_id');
            if ($alreadyIssued->isNotEmpty()) {
                $names = $users->whereIn('id', $alreadyIssued)->map(fn ($user) => $user->first_name . ' ' . $user->last_name);
                throw ValidationException::withMessages([
                    'user_ids' => 'COC is already issued for this activity to: ' . $names->implode(', ') . '.',
                ])->errorBag('createCocLog');
            }

            $logs = [];
            foreach ($users as $user) {
                $log = $user->cocLogs()->create([
                    'coc_activity_id' => $activity->id,
                    'created_by' => auth()->id(),
                    'activity_name' => $activity->activity_name,
                    'activity_date' => $activity->activity_date->toDateString(),
                    'issuance' => $activity->issuance,
                    'coc_earned' => $validated['coc_earned'],
                    'certification_coc' => now(),
                ]);
                $user->increment('overtime_balance', $validated['coc_earned']);
                $logs[] = $log->setRelation('user', $user);
            }

            return $logs;
        });

        // Notify only after the entire batch has been committed.
        foreach ($logs as $log) {
            try {
                $log->user->notify(new CocLogCreatedNotification($log));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        notify()->success('COC issued to ' . count($logs) . ' employee(s).');
        return redirect()->route('coc_logs.admin');
    }

    public function update(Request $request, CocLog $cocLog)
    {
        $validated = $request->validateWithBag('updateCocLog' . $cocLog->id, [
            'coc_earned' => 'required|numeric|min:0.5|max:40|decimal:0,2',
        ]);

        $difference = DB::transaction(function () use ($cocLog, $validated) {
            $user = User::lockForUpdate()->findOrFail($cocLog->user_id);
            $cocLog = CocLog::lockForUpdate()->findOrFail($cocLog->id);
            abort_if($cocLog->consumed || $cocLog->is_expired, 403);

            $difference = $validated['coc_earned'] - $cocLog->coc_earned;
            $cocLog->update([
                'coc_earned' => $validated['coc_earned'],
                'certification_coc' => now(),
            ]);
            if ($difference != 0) {
                $user->increment('overtime_balance', $difference);
            }

            return $difference;
        });

        $message = 'COC Log updated successfully';
        if ($difference != 0) {
            $message .= ' - Balance adjusted by ' . abs($difference) . ' hour(s) ' .
                ($difference > 0 ? 'added' : 'deducted');
        }

        notify()->success($message);
        return redirect()->back();
    }

    public function destroy(CocLog $cocLog)
    {
        DB::transaction(function () use ($cocLog) {
            $user = User::lockForUpdate()->findOrFail($cocLog->user_id);
            $cocLog = CocLog::lockForUpdate()->findOrFail($cocLog->id);
            abort_if($cocLog->consumed || $cocLog->is_expired, 403);

            $cocEarned = $cocLog->coc_earned;
            $cocLog->delete();
            $user->update(['overtime_balance' => max(0, $user->overtime_balance - $cocEarned)]);
        });

        notify()->success('COC Log deleted successfully and overtime balance adjusted.');
        return redirect()->back();
    }
}
