<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CocLog;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Exceptions\LeaveActionException;
use Illuminate\Support\Facades\DB;
use App\Notifications\CocLogCreatedNotification;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class CocLogController extends Controller
{
    public function indexHR(Request $request)
    {
        $search = $request->input('search');
        $query = CocLog::where('is_expired', false)
            ->with(['user', 'creator'])
            ->orderBy('expires_at', 'desc');

        // Apply search filter
        if ($search) {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('first_name', 'LIKE', "%{$search}%")
                ->orWhere('last_name', 'LIKE', "%{$search}%")
                ->orWhere('position', 'LIKE', "%{$search}%");
            });
        }

        // If it's an AJAX request, return a partial view
        if ($request->ajax()) {
            $cocLogs = $query->paginate(10)->withQueryString();
            return view('admin.CTO.partials.coclog_table', compact('cocLogs'))->render();
        }

        // Get cocLogs with pagination
        $cocLogs = $query->paginate(10)->withQueryString();
        $users = User::all();

        return view('hr.CTO.coclog', compact('cocLogs', 'users'));
    }

    public function indexAdmin(Request $request)
    {
        $search = $request->input('search');
        $query = CocLog::where('is_expired', false)
            ->with(['user', 'creator'])
            ->orderBy('expires_at', 'desc');

        // Apply search filter
        if ($search) {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('first_name', 'LIKE', "%{$search}%")
                ->orWhere('last_name', 'LIKE', "%{$search}%")
                ->orWhere('position', 'LIKE', "%{$search}%");
            });
        }

        // If it's an AJAX request, return a partial view
        if ($request->ajax()) {
            $cocLogs = $query->paginate(10)->withQueryString();
            return view('admin.CTO.partials.coclog_table', compact('cocLogs'))->render();
        }

        // Get cocLogs with pagination
        $cocLogs = $query->paginate(10)->withQueryString();
        $users = User::all();

        // Return the full view with data
        return view('admin.CTO.coclog', compact('cocLogs', 'users', 'search'));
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

    public function store(Request $request, LeaveBalanceService $balances)
    {
        // Route is limited to HR/Admin by the `can:manage-coc` middleware (flaw S1).
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'activity_name' => 'required|string|max:255',
            'activity_date' => 'required|string|max:255',
            'date_rendered' => 'required|date_format:Y-m-d',
            'coc_earned' => 'required|numeric|min:0.5|max:40',
            'issuance' => 'required|string|max:255',
        ]);

        $validated['coc_earned'] = round((float) $validated['coc_earned'], 2);
        $validated['issued_hours'] = $validated['coc_earned'];
        $validated['expires_at'] = $this->validateRenderedDate($validated['date_rendered']);
        $validated['certification_coc'] = now();
        $validated['created_by'] = auth()->id();

        $cocLog = DB::transaction(function () use ($validated, $balances, $request) {
            $user = User::whereKey($validated['user_id'])->lockForUpdate()->firstOrFail();
            $this->checkLimits($user, $validated);
            $cocLog = $user->cocLogs()->create($validated);
            $balances->recordCocChange($cocLog, 'CREDIT', $cocLog->coc_earned, 'COC issued', $request->user());

            return $cocLog;
        });

        $cocLog->user->notifyNow(new CocLogCreatedNotification($cocLog));

        notify()->success('COC Log created successfully.');
        return redirect()->back();
    }

    public function update(Request $request, CocLog $cocLog, LeaveBalanceService $balances)
    {
        $validated = $request->validate([
            'activity_name' => 'required|string|max:255',
            'activity_date' => 'required|string|max:255',
            'date_rendered' => 'required|date_format:Y-m-d',
            'coc_earned' => 'required|numeric|min:0.5|max:40',
            'issuance' => 'nullable|string'
        ]);

        $validated['coc_earned'] = round((float) $validated['coc_earned'], 2);
        $validated['issued_hours'] = $validated['coc_earned'];
        $validated['expires_at'] = $this->validateRenderedDate($validated['date_rendered']);
        $validated['certification_coc'] = now();

        try {
            $difference = DB::transaction(function () use ($cocLog, $validated, $balances, $request) {
                $user = User::whereKey($cocLog->user_id)->lockForUpdate()->firstOrFail();
                $locked = CocLog::whereKey($cocLog->id)->lockForUpdate()->firstOrFail();
                if ($locked->consumed || ! $locked->canReturnHours()) {
                    throw new LeaveActionException('Cannot modify a COC log that is used or expired.');
                }
                $this->checkLimits($user, $validated, $locked);
                $difference = round($validated['coc_earned'] - $locked->coc_earned, 2);
                $locked->update($validated);
                $balances->recordCocChange($locked, 'ADJUST', $difference, 'COC credit corrected', $request->user());
                return $difference;
            });
        } catch (LeaveActionException $e) {
            notify()->error($e->getMessage());
            return back();
        }

        $message = 'COC Log updated successfully';
        if ($difference != 0) {
            $message .= ' - Balance adjusted by ' . abs($difference) . ' hour(s) ' .
                    ($difference > 0 ? 'added' : 'deducted');
        }

        notify()->success($message);
        return redirect()->back();
    }

    public function destroy(CocLog $cocLog, LeaveBalanceService $balances)
    {
        DB::transaction(function () use ($cocLog, $balances) {
            User::whereKey($cocLog->user_id)->lockForUpdate()->firstOrFail();
            $locked = CocLog::whereKey($cocLog->id)->lockForUpdate()->firstOrFail();
            if ($locked->consumed != 0 || DB::table('cto_coc_allocations')->where('coc_log_id', $locked->id)->exists()) {
                throw ValidationException::withMessages(['coc_log' => 'COC used by a CTO request cannot be deleted.']);
            }
            $remaining = $locked->is_expired ? 0 : (float) $locked->coc_earned;

            $balances->recordCocChange($locked, 'ADJUST', -$remaining, 'COC log deleted', auth()->user());
            $locked->delete();
        });

        notify()->success('COC Log deleted successfully and overtime balance adjusted.');
        return redirect()->back();
    }

    private function validateRenderedDate(string $rendered): CarbonImmutable
    {
        $expires = CocLog::expiryFor($rendered);
        if ($rendered > now('Asia/Manila')->toDateString() || ! $expires->isFuture()) {
            throw ValidationException::withMessages(['date_rendered' => 'Choose a rendered date that has occurred and still qualifies for COC.']);
        }
        return $expires;
    }

    private function checkLimits(User $user, array $attributes, ?CocLog $replaced = null): void
    {
        $start = CarbonImmutable::parse($attributes['date_rendered'])->startOfMonth();
        $logs = $user->cocLogs();
        if ($replaced) {
            $logs->whereKeyNot($replaced->id);
        }
        $monthly = (clone $logs)->whereRaw('COALESCE(date_rendered, certification_coc, created_at) >= ?', [$start->toDateString()])
            ->whereRaw('COALESCE(date_rendered, certification_coc, created_at) < ?', [$start->addMonth()->toDateString()])
            ->sum('issued_hours');
        $unused = $logs->available()->sum('coc_earned');
        $hours = $attributes['coc_earned'];
        if (round($monthly + $hours, 2) > 40) {
            throw ValidationException::withMessages(['coc_earned' => 'An employee can earn up to 40 COC hours in the month rendered.']);
        }
        if (round($unused + $hours, 2) > 120) {
            throw ValidationException::withMessages(['coc_earned' => 'An employee can carry up to 120 unused COC hours when credits are issued.']);
        }
    }
}
