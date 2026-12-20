<?php

namespace App\Http\Controllers;

use App\Models\HRSupervisor;
use App\Notifications\LeaveStatusNotification;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use App\Models\CocLog;
use App\Models\Leave;
use App\Models\YearlyHoliday;
use App\Models\OvertimeRequest;
use Illuminate\Support\Facades\DB;
use App\Models\VisitorLog;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use App\Http\Requests\ProfileUpdateRequest;
use App\Http\Requests\EmailUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use App\Models\Holiday;
use App\Models\LeaveViolation;

class AdminController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->input('search');

        $query = User::query();

        if ($search) {
            $query->where('name', 'like', "%{$search}%")
                  ->orWhere('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('position', 'like', "%{$search}%");
        }

        $employees = $query->paginate(10)->withQueryString();

        if ($request->ajax()) {
            return view('admin.partials.employee-list', compact('employees'))->render();
        }


        $pendingLeaves = Leave::where('status', 'pending')->get();

        $totalEmployees = User::count();
        $totalPendingLeaves = Leave::where('admin_status', 'pending')->count();
        $totalApprovedLeaves = Leave::where('admin_status', 'approved')->count();
        $totalRejectedLeaves = Leave::where('admin_status', 'rejected')->count();
        $totalApprovedOvertime = OvertimeRequest::where('admin_status', 'Ready for Review')->count();
        $totalPendingOvertime = OvertimeRequest::where('admin_status', 'pending')->count();
        $totalRejectedOvertime = OvertimeRequest::where('admin_status', 'rejected')->count();

        $leaveStats = [
            'Pending' => $totalPendingLeaves,
            'Approved' => $totalApprovedLeaves,
            'Rejected' => $totalRejectedLeaves,
        ];

        $cocStats = [
            'Pending' => $totalPendingOvertime,
            'Approved' => $totalApprovedOvertime,
            'Rejected' => $totalRejectedOvertime,
        ];

        $selectedYear = $request->input('year', now()->year);

        $rawData = VisitorLog::selectRaw('COUNT(*) as count, MONTH(visited_at) as month')
        ->whereYear('visited_at', $selectedYear)
        ->groupBy('month')
        ->pluck('count', 'month');

        $months = collect(range(1, 12))->map(function ($month) {
            return \Carbon\Carbon::create()->month($month)->format('F');
        });

        $visitorCounts = $months->map(function ($monthName, $index) use ($rawData) {
            return $rawData->get($index + 1, 0);
        });

        return view('admin.dashboard', compact('employees', 'pendingLeaves', 'totalEmployees', 'leaveStats', 'cocStats', 'search', 'months', 'visitorCounts', 'selectedYear'));
    }

    public function makeLeaveRequest()
    {
        $leaves = Leave::where('user_id', Auth::id())->latest()->get();
        $gender = Auth::user()->gender;
        return view('admin.make_leave_request', compact('leaves', 'gender'));
    }


    public function makeCTORequest()
    {
        $overtimereq = OvertimeRequest::where('user_id', auth()->id())->get();

        $appliedDates = OvertimeRequest::where('user_id', auth()->id())
                    ->get('inclusive_dates');
        $holidays = Holiday::select('date')->get();

        return view('admin.make_cto_request', compact('overtimereq', 'appliedDates', 'holidays'));
    }

    public function storeCTO(Request $request)
{
    //CHANGE 4 to 5 and 8 to 10
    $ctoHoursMap = [
        'halfday_morning' => 4,
        'halfday_afternoon' => 4,
        'wholeday' => 8,
    ];

    $datesArray = explode(', ', $request->inclusive_dates);
    $validDates = [];

    foreach ($datesArray as $date) {
        if (!strtotime($date)) {
            return back()->withErrors(['inclusive_dates' => 'Invalid date format detected']);
        }
        $validDates[] = $date;
    }

    $totalHours = 0;
    if ($request->cto_type !== 'none') {
        $dayCount = count($validDates);
        $hoursPerDay = $ctoHoursMap[$request->cto_type] ?? 0;
        $totalHours = $dayCount * $hoursPerDay;
    }

    $request->validate([
        'inclusive_dates' => 'required|string',
        'cto_type' => 'nullable|in:none,halfday_morning,halfday_afternoon,wholeday',
        'signature' => auth()->user()->signature_path
            ? 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120'
            : 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
    ]);


    // if ($totalHours < 4 || $totalHours % 4 !== 0) {
    //     return back()->withErrors([
    //         'cto_type' => 'Working hours must be a multiple of 4 and at least 4 hours.'
    //     ])->withInput();
    // }

    // Handle signature BEFORE transaction
    $signaturePath = auth()->user()->signature_path;

    if ($request->hasFile('signature')) {
        $signatureFile = $request->file('signature');
        $filename = $signatureFile->hashName();

        $signaturePath = $signatureFile->storeAs(
            'signatures',
            $filename,
            'local'
        );

        auth()->user()->update([
            'signature_path' => $signaturePath
        ]);
    }

    // 🔥 SYNC CHECK - SEPARATE TRANSACTION BEFORE MAIN ONE
    DB::transaction(function () use (&$user) {

        $user = User::where('id', auth()->id())->lockForUpdate()->first();

        $actualBalance = $user->cocLogs()
            ->where('is_expired', false)
            ->sum('coc_earned');

        if ($user->overtime_balance != $actualBalance) {
            \Log::warning('Auto-syncing COC balance before request submission', [
                'user_id' => $user->id,
                'user_name' => $user->name,
                'old_balance' => $user->overtime_balance,
                'actual_balance' => $actualBalance,
            ]);

            $user->overtime_balance = $actualBalance;
            $user->save();

            // Update auth cache immediately
            auth()->setUser($user->fresh());
        }
    });

    // Refresh user after sync transaction
    $user = User::find(auth()->id());

    // Check balance BEFORE starting main transaction
    if ($totalHours > $user->overtime_balance) {
        notify()->error('You cannot apply more than your available COC balance (' . $user->overtime_balance . ' hours).');
        return back()->withErrors([
            'cto_type' => 'You cannot apply more than your available COC balance (' . $user->overtime_balance . ' hours).'
        ])->withInput();
    }

    // 🔥 MAIN TRANSACTION - For deduction and request creation
    DB::beginTransaction();
    try {
        // Get fresh locked user instance
        $user = User::where('id', auth()->id())->lockForUpdate()->first();

        // Deduct from COC logs
        $this->deductOldestCocLog($user, $totalHours);

        // Deduct from user balance
        $user->overtime_balance -= $totalHours;
        $user->save();

        // Create request
        OvertimeRequest::create([
            'user_id' => $user->id,
            'date_filed' => now(),
            'working_hours_applied' => $totalHours,
            'signature' => $signaturePath,
            'inclusive_dates' => $request->inclusive_dates,
            'admin_status' => 'pending',
            'hr_status' => 'pending',
            'total_earned_cocs' => $user->overtime_balance + $totalHours,
            'used_cocs' => $totalHours,
            'remaining_cocs' => $user->overtime_balance
        ]);

        DB::commit();

        // Update auth cache with latest data
        auth()->setUser($user->fresh());

        notify()->success('Overtime request submitted successfully! Pending admin review.');
        return redirect()->back();

    } catch (\Exception $e) {
        DB::rollBack();

        notify()->error($e->getMessage());
        return back()->withErrors(['error' => $e->getMessage()])->withInput();
    }
}

    private function deductOldestCocLog($user, int $totalHours): void
        {
            // Get COC logs with lock to prevent concurrent modifications
            $cocLogs = $user->cocLogs()
                ->where('is_expired', false)
                ->where('coc_earned', '>', 0)
                ->orderBy('expires_at', 'asc')
                ->lockForUpdate()
                ->get();

            $originalTotalHours = $totalHours; // Keep track for error message

            foreach ($cocLogs as $cocLog) {
                if ($totalHours <= 0) {
                    break;
                }

                $available = $cocLog->coc_earned;

                if ($available <= 0) {
                    continue;
                }

                if ($available >= $totalHours) {
                    // Enough balance in this log
                    $cocLog->coc_earned -= $totalHours;
                    $cocLog->consumed += $totalHours;
                    $totalHours = 0;
                } else {
                    // Not enough → consume everything
                    $cocLog->consumed += $available;
                    $cocLog->coc_earned = 0;
                    $totalHours -= $available;
                }

                $cocLog->save();
            }

            // If there are still hours remaining, throw exception
            if ($totalHours > 0) {
                throw new \Exception('Not enough COC balance to deduct. Required: ' . $originalTotalHours . ' hours, but only ' . ($originalTotalHours - $totalHours) . ' hours available in COC logs.');
            }
        }

    public function requests(\App\Services\RequestListNotifications $notifications)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403, 'Unauthorized access.');
        }

        $notifications->markSeen(Auth::user());

        $leaveApplications = Leave::where('admin_status', 'pending')
            ->orderBy('created_at', 'desc')
            ->paginate(10, ['*'], 'leave_page');

        $ctoApplications = OvertimeRequest::where('admin_status', 'pending')
            ->orderBy('created_at', 'desc')
            ->paginate(10, ['*'], 'cto_page');

        return view('admin.requests', compact('leaveApplications', 'ctoApplications'));
    }

    public function myRequests() {
        $user = auth()->user();

        if (!$user) {
            return redirect()->route('login')->with('error', 'Please log in to view your reservations.');
        }

        $leaves = $user->leaves()->orderBy('created_at', 'desc')->paginate(10);

        return view('admin.my_requests', compact('leaves',));
    }

    public function myExtendLeaveApplications(Request $request)
    {
        // Get users who have leave violations with count
        $usersWithViolations = User::whereHas('leaveViolations', function ($query) use ($request) {
            $query
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['cancelled', 'rejected']);
            })
            ->when($request->filled('from_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '<=', $request->to_date);
            });
        })
        ->withCount(['leaveViolations' => function ($query) use ($request) {
            $query
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['cancelled', 'rejected']);
            })
            ->when($request->filled('from_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '<=', $request->to_date);
            });
        }])
        ->orderBy('leave_violations_count', 'desc')
        ->paginate(10)
        ->withQueryString();

        return view('admin.extend_leave_applications', compact('usersWithViolations'));
    }

    // Add this new method to fetch leave applications for a specific user via AJAX
    public function getUserLeaveApplications(Request $request, $userId)
    {
        $leaveApplications = LeaveViolation::with(['user', 'leave'])
            ->where('user_id', $userId)
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['cancelled', 'rejected']);
            })
            ->when($request->filled('from_date'), function ($query) use ($request) {
                $query->whereDate('created_at', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($query) use ($request) {
                $query->whereDate('created_at', '<=', $request->to_date);
            })
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($violation) {

                // Format leave_details as a simple string
                $leaveDetailsText = 'N/A';
                $leaveDetails = $violation->leave->leave_details ?? null;

                if ($leaveDetails) {
                    $decoded = json_decode($leaveDetails, true);
                    if (is_array($decoded) && !empty($decoded)) {
                        // Convert to readable string like "key1: value1, key2: value2"
                        $parts = [];
                        foreach ($decoded as $key => $value) {
                            $parts[] = "$key: $value";
                        }
                        $leaveDetailsText = implode(', ', $parts);
                    }
                }

                return [
                    'type' => $violation->leave->leave_type ?? 'N/A',
                    'leave_details' => $leaveDetailsText ?? 'N/A',
                    'reason' => $violation->leave->reason ?? 'No reason provided',
                    'start_date' => $violation->leave->start_date ?? 'N/A',
                    'end_date' => $violation->leave->end_date ?? 'N/A',
                    'status' => $violation->leave->status ?? 'Pending',
                    'days_applied' => $violation->leave->days_applied ?? 0,
                    'filed_date' => $violation->created_at->format('Y-m-d H:i:s'),
                ];
            });

        return response()->json($leaveApplications);
    }


    public function untimelySickLeave(Request $request){

          $usersWithViolations = User::whereHas('leaveViolations', function ($query) use ($request) {
            $query
            ->where('violation_type', 'sick_leave')
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['cancelled', 'rejected']);
            })
            ->when($request->filled('from_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '<=', $request->to_date);
            });
          })
          ->withCount(['leaveViolations' => function ($query) use ($request) {
            $query
            ->where('violation_type', 'sick_leave')
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['cancelled', 'rejected']);
            })
            ->when($request->filled('from_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '<=', $request->to_date);
            });
        }])
        ->orderBy('leave_violations_count', 'desc')
        ->paginate(10)
        ->withQueryString();

        return view('admin.untimely_sick_leave_applications', compact('usersWithViolations'));
    }

    public function getUserUntimelySickLeaveApplications(Request $request, $userId)
    {
        $leaveApplications = LeaveViolation::with(['user', 'leave'])
            ->where('user_id', $userId)
            ->where('violation_type', 'sick_leave')
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['cancelled', 'rejected']);
            })
            ->when($request->filled('from_date'), function ($query) use ($request) {
                $query->whereDate('created_at', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($query) use ($request) {
                $query->whereDate('created_at', '<=', $request->to_date);
            })
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($violation) {

                // Format leave_details as a simple string
                $leaveDetailsText = 'N/A';
                $leaveDetails = $violation->leave->leave_details ?? null;

                if ($leaveDetails) {
                    $decoded = json_decode($leaveDetails, true);
                    if (is_array($decoded) && !empty($decoded)) {
                        // Convert to readable string like "key1: value1, key2: value2"
                        $parts = [];
                        foreach ($decoded as $key => $value) {
                            $parts[] = "$key: $value";
                        }
                        $leaveDetailsText = implode(', ', $parts);
                    }
                }

                return [
                    'type' => $violation->leave->leave_type ?? 'N/A',
                    'leave_details' => $leaveDetailsText ?? 'N/A',
                    'reason' => $violation->leave->reason ?? 'No reason provided',
                    'start_date' => $violation->leave->start_date ?? 'N/A',
                    'end_date' => $violation->leave->end_date ?? 'N/A',
                    'status' => $violation->leave->status ?? 'Pending',
                    'days_applied' => $violation->leave->days_applied ?? 0,
                    'filed_date' => $violation->created_at
                        ->timezone('Asia/Manila')
                        ->format('Y-m-d h:i A'),
                    'leave_files' => $violation->leave->leave_files ? $violation->leave->leave_files : null,
                ];
            });

        return response()->json($leaveApplications);
    }


    public function show($id) {
        $leave = Leave::findOrFail($id);

        return view('admin.leave_show', compact('leave'));
    }

    public function viewPdf($id)
    {
        $leave = Leave::findOrFail($id);
        $officials = HRSupervisor::all();

        $supervisor = User::where('role', 'supervisor')->first();
        $hr = User::where('role', 'hr')->first();

        $pdf = PDF::loadView('pdf.leave_details', compact('leave', 'supervisor', 'hr', 'officials'));

        return $pdf->stream('leave_request_' . $leave->id . '.pdf');
    }

    public function viewCtoPdf($id)
{
    $overtime = OvertimeRequest::findOrFail($id);

     $earned = CocLog::whereNotNull('certification_coc')
            ->orderByDesc(DB::raw('GREATEST(created_at, updated_at)'))
            ->first();

    $supervisor = User::where('role', 'supervisor')->first();
    $hr = User::where('role', 'hr')->first();

    $pdf = PDF::loadView('pdf.overtime_details', compact('overtime', 'supervisor', 'hr', 'earned'));

    return $pdf->stream('overtime_request_' . $overtime->id . '.pdf');
}



    public function review(Request $request, Leave $leave)
    {
        $request->validate([
            'admin_status' => 'required|in:Approved,Rejected',
            'disapproval_reason' => 'nullable|string',
        ]);

        $adminStatus = strtolower($request->admin_status);

        $leave = DB::transaction(function () use ($request, $leave, $adminStatus) {
            $leave = Leave::lockForUpdate()->findOrFail($leave->id);
            abort_unless($leave->canBeCancelled(), 403, 'This leave request has already been finalized.');
            abort_unless($leave->admin_status === 'pending', 403, 'Admin review has already been completed.');

            if ($adminStatus === 'rejected') {
                $user = User::lockForUpdate()->findOrFail($leave->user_id);
                app(EmployeeController::class)->restoreLeaveBalance($user, $leave);
                app(\App\Services\LeaveDateReview::class)->rejectAll($leave, $request);
            } else {
                app(\App\Services\LeaveDateReview::class)->apply($leave, $request, false);
            }
            $leave->update([
                'admin_status' => $adminStatus,
                'status' => $adminStatus === 'rejected' ? 'rejected' : $leave->status,
                'disapproval_reason' => $request->disapproval_reason,
                'admin_id' => Auth::id(),
            ]);

            return $leave;
        });

        if ($leave->status !== 'pending') {
            $leave->user->notify(new LeaveStatusNotification(
                $leave,
                "Your leave request has been <span class='text-red-500'>returned</span> by the Admin.",
                $leave,
                'leave'
            ));
        }

        return Redirect::route('admin.requests');
    }

    public function ctoreview(Request $request, OvertimeRequest $cto)
    {
        $request->validate([
            'admin_status' => 'required|in:Ready for Review,rejected',
        ]);

        $adminStatus = $request->admin_status;

        DB::transaction(function () use ($cto, $adminStatus) {
            $cto = OvertimeRequest::lockForUpdate()->findOrFail($cto->id);
            abort_unless($cto->canBeCancelled(), 403, 'This CTO request has already been finalized.');

            if ($adminStatus === 'rejected') {
                $user = User::lockForUpdate()->findOrFail($cto->user_id);
                $this->restoreNewestCocLog($user, $cto->working_hours_applied);
                $user->increment('overtime_balance', $cto->working_hours_applied);
            }

            $cto->update([
                'admin_status' => $adminStatus,
                'admin_id' => Auth::id(),
            ]);
        });

        return Redirect::route('admin.requests');
    }

    public function showleave($id) {
        $leave = Leave::findOrFail($id);

        return view('admin.leave_details', compact('leave'));
    }

    public function showcto($id) {
        $cto = OvertimeRequest::findOrFail($id);

        return view('admin.cto_details', compact('cto'));
    }


    public function onLeave(Request $request) {
        $month = $request->query('month', now()->month);
        $today = now()->toDateString();

        $birthdays = User::whereMonth('birthday', $month)
        ->orderByRaw('DAY(birthday) ASC')
        ->get();

        $teamLeaves = Leave::whereMonth('start_date', $month)
                            ->where('status', 'approved')
                            ->where('end_date', '>=', $today)
                            ->with('user')
                            ->get()->filter(fn (Leave $leave) => !$leave->hasPartialDateReview() || collect($leave->approvedDates())->contains(fn ($date) => $date >= $today));
        $monthPadded = str_pad($month, 2, '0', STR_PAD_LEFT);
        $year = now()->year;

        $overtimeRequests = OvertimeRequest::where('status', 'approved')
            ->where('inclusive_dates', 'LIKE', "%-{$monthPadded}-%")
            ->where('inclusive_dates', 'LIKE', "{$year}-%")
            ->get();
        return view('admin.on_leave', compact('teamLeaves', 'birthdays', 'month', 'overtimeRequests'));
    }

    public function profile() {
        $user = Auth::user();
        $gender = $user->gender;
        $currentYear = date('Y');


        $usedMandatoryLeaveDays = Leave::where('user_id', $user->id)
            ->where('leave_type', 'Mandatory Leave')
            ->whereYear('start_date', $currentYear)
            ->where('status', 'approved')
            ->get()->sum(fn (Leave $leave) => $leave->approvedDayCount());

        $mandatoryBalance = $user->mandatory_leave_balance;
        $mandatoryLeaveDays = 5;
        $remainingLeaveDays = $mandatoryLeaveDays - $usedMandatoryLeaveDays;

        return view('admin.profile.index', compact('user', 'usedMandatoryLeaveDays', 'remainingLeaveDays', 'gender', 'mandatoryBalance'));
    }

    public function profile_edit(Request $request): View
    {
        return view('admin.profile.partials.update-profile-information-form', [
            'user' => $request->user(),
        ]);
    }
    public function password_edit(Request $request): View
    {
        return view('admin.profile.partials.update-password-form', [
            'user' => $request->user(),
        ]);
    }

    public function updateProfile(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->update($request->validated());

        notify()->success('Profile Updated Successfully!');

        return Redirect::route('admin.profile.partials.update-profile-information-form')->with('status', 'profile-updated');
    }


    public function updateEmail(EmailUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->update($request->validated());

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        notify()->success('Email Updated Successfully!');

        return Redirect::route('admin.profile.partials.update-profile-information-form')->with('status', 'email-updated');
    }

    public function leaderboard()
    {
        $employees = User::with(['leaves' => function ($query) {
            $query->where('status', 'approved')
                  ->whereMonth('start_date', now()->month)
                  ->whereYear('start_date', now()->year);
        }])->get();

        $employees->each(function ($employee) {
            $employee->total_absences = $employee->leaves->sum(function ($leave) {
                return $leave->absenceDays();
            });
        });
        $employees = $employees->sortBy('total_absences')->take(10)->values();
        return view('admin.leaderboard', compact('employees'));
    }

    public function holiday(Request $request)
    {
        $selectedYear = (int) $request->input('year', date('Y'));

        $holidays = YearlyHoliday::whereYear('date', $selectedYear)
            ->orWhere('repeats_annually', true)
            ->orderBy('date')
            ->get()
            ->map(function ($holiday) use ($selectedYear) {
                if ($holiday->repeats_annually) {
                    $date = Carbon::parse($holiday->date);

                    $holiday->date = Carbon::create((int) $selectedYear, (int) $date->month, (int) $date->day)->format('Y-m-d');
                }
                return $holiday;
            });

        $groupedHolidays = $holidays->groupBy(function ($item) {
            return Carbon::parse($item->date)->format('F Y');
        });

        $calendarData = $this->prepareCalendarData($holidays, $selectedYear);

        return view('admin.holiday-calendar', compact(
            'groupedHolidays',
            'calendarData',
            'selectedYear',
        ));
    }

    protected function prepareCalendarData($holidays, $year)
{
    $months = [];

    for ($month = 1; $month <= 12; $month++) {
        $year = (int) $year;
        $month = (int) $month;

        $date = Carbon::create($year, $month, 1);
        $daysInMonth = $date->daysInMonth;

        $monthData = [
            'name' => $date->format('F'),
            'year' => $year,
            'days' => []
        ];

        $monthHolidays = $holidays->filter(function ($holiday) use ($month) {
            return (int) Carbon::parse($holiday->date)->month === $month;
        });

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $currentDate = Carbon::create($year, $month, $day);

            $dayHolidays = $monthHolidays->filter(function ($holiday) use ($day) {
                return (int) Carbon::parse($holiday->date)->day === $day;
            });

            $monthData['days'][$day] = [
                'date' => $currentDate,
                'holidays' => $dayHolidays,
                'isWeekend' => $currentDate->isWeekend()
            ];
        }

        $months[$month] = $monthData;
    }

    return $months;
}

    public function approveByAdmin($id)
    {
        $request = OvertimeRequest::findOrFail($id);

        if ($request->admin_status === 'pending') {
            $request->update(['admin_status' => 'approved']);
            notify()->success('CTO approved by admin. Now pending HR review.');
        } else {
            notify()->error('This request has already been processed by the admin.');
        }

        return redirect()->back();
    }

    public function showAdminsModal()
    {
        $employees = User::with(['leaves' => function ($query) {
            $query->where('status', 'approved')
                  ->whereMonth('start_date', now()->month)
                  ->whereYear('start_date', now()->year);
        }])
        ->orderBy('last_name', 'asc')
        ->get();
        $employees->each(function ($employee) {
            $employee->total_absences = $employee->leaves->sum(function ($leave) {
                return $leave->absenceDays();
            });
        });
        $employees = $employees
        ->sortBy(['total_absences', 'last_name'])
        ->values();

        return view('admin.partials.admins-modal', compact('employees'));
    }

    public function markAsRead()
    {
        $user = auth()->user();

        if ($user) {
            $user->unreadNotifications->markAsRead();
        }

        return response()->json(['success' => true, 'message' => 'Notifications marked as read.']);
    }

    public function delete($id)
    {
        $user = Auth::user();

        if ($user) {
            $notification = $user->notifications()->find($id);
            if ($notification) {
                $notification->delete();
                return response()->json(['success' => true, 'message' => 'Notification deleted.']);
            }
        }

        return response()->json(['success' => false, 'message' => 'Notification not found.']);
    }

    public function deleteAll()
    {
        $user = Auth::user();

        if ($user) {
            $user->notifications()->delete();
            return response()->json(['success' => true, 'message' => 'All notifications deleted.']);
        }

        return response()->json(['success' => false, 'message' => 'No notifications found.']);
    }

    public function ctoRequests()
    {
        $overtimereq = OvertimeRequest::where('user_id', Auth::id())->latest()->paginate(10);
        $overtime = OvertimeRequest::where('user_id', Auth::id())->first();

        return view('admin.CTO.my_cto_list', compact('overtimereq', 'overtime'));
    }

    public function myCtoRequests($id) {
        $overtime = OvertimeRequest::findOrFail($id);

        return view('admin.CTO.my_cto_show', compact('overtime'));
    }

    public function updateCTO(Request $request, $id)
    {
        $request->validate([
            'inclusive_dates' => 'required|string',
            'working_hours_applied' => 'required|integer|min:0|multiple_of:4',
        ]);

        $overtime = OvertimeRequest::findOrFail($id);
        $user = Auth::user();

        $oldHours = $overtime->working_hours_applied;
        $newHours = $request->working_hours_applied;
        $diff = $newHours - $oldHours;

        if ($diff > 0 && $diff > $user->overtime_balance) {
            notify()->error('You do not have enough available COC balance to increase the hours.');
            return redirect()->back()->withInput();
        }

        if ($diff !== 0) {
            if ($diff > 0) {
                $user->decrement('overtime_balance', $diff);
            } else {
                $user->increment('overtime_balance', abs($diff));
            }
        }

        $overtime->update([
            'inclusive_dates' => $request->inclusive_dates,
            'working_hours_applied' => $newHours,
        ]);

        notify()->success('Overtime request updated successfully.');
        return redirect()->back();
    }



    private function restoreNewestCocLog($user, int $totalHours): void
    {
        $cocLogs = $user->cocLogs()
            ->where('consumed', '>', 0)
            ->orderBy('expires_at', 'desc') // NEWEST first
            ->lockForUpdate()
            ->get();

        foreach ($cocLogs as $cocLog) {
            if ($totalHours <= 0) {
                break;
            }

            $restorable = $cocLog->consumed;

            if ($restorable <= 0) {
                continue;
            }

            if ($restorable >= $totalHours) {
                // Can fully restore here
                $cocLog->consumed -= $totalHours;
                $cocLog->coc_earned += $totalHours;
                $totalHours = 0;
            } else {
                // Restore everything and continue
                $cocLog->coc_earned += $restorable;
                $cocLog->consumed = 0;
                $totalHours -= $restorable;
            }

            $cocLog->save();
        }

        if ($totalHours > 0) {
            throw new \Exception('Unable to fully restore COC balance.');
        }
    }

}
