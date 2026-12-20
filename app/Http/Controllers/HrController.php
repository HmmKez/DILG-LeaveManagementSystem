<?php

namespace App\Http\Controllers;
use App\Mail\CTOApprovalMail;
use App\Models\User;
use App\Models\HRSupervisor;
use App\Models\Leave;
use App\Models\LeaveViolation;
use App\Models\OvertimeRequest;
use App\Models\YearlyHoliday;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use App\Models\VisitorLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Http\Requests\ProfileUpdateRequest;
use App\Http\Requests\EmailUpdateRequest;
use App\Services\HolidayService;
use App\Notifications\LeaveStatusNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use App\Mail\LeaveApprovalMail;
use Illuminate\Support\Facades\Mail;
use App\Models\Holiday;
use App\Models\CocLog;


class HrController extends Controller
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
            return view('hr.partials.employee-list', compact('employees'))->render();
        }


        $pendingLeaves = Leave::where('admin_status', 'approved')->get();

        $totalEmployees = User::count();
        $totalPendingLeaves = Leave::where('status', 'pending')->where('admin_status', 'approved')->count();

        $totalApprovedLeaves = Leave::where('status', 'approved')->count();
        $totalRejectedLeaves = Leave::where('status', 'rejected')->count();

        $totalPendingOvertime = OvertimeRequest::whereIn('admin_status', ['Ready for Review'])
        ->where('hr_status', '!=', 'approved')
        ->where('hr_status', '!=', 'rejected')
        ->count();
        $totalApprovedOvertime = OvertimeRequest::where('status', 'approved')->count();
        $totalRejectedOvertime = OvertimeRequest::where('status', 'rejected')->count();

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

        return view('hr.dashboard', compact('employees', 'pendingLeaves', 'totalEmployees', 'leaveStats', 'cocStats', 'search', 'months', 'visitorCounts', 'selectedYear'));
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
        return view('hr.on_leave', compact('teamLeaves', 'birthdays', 'month', 'overtimeRequests'));
    }

    public function makeLeaveRequest()
    {
        $leaves = Leave::where('user_id', Auth::id())->latest()->get();
        $gender = Auth::user()->gender;
        return view('hr.make_leave_request', compact('leaves', 'gender'));
    }

    public function makeCTORequest()
    {
        $overtimereq = OvertimeRequest::where('user_id', auth()->id())->get();

        $appliedDates = OvertimeRequest::where('user_id', auth()->id())
                    ->get('inclusive_dates');
        $holidays = Holiday::select('date')->get();

        return view('hr.make_cto_request', compact('overtimereq', 'appliedDates', 'holidays'));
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
        if (Auth::user()->role !== 'hr') {
            abort(403, 'Unauthorized access.');
        }

        $notifications->markSeen(Auth::user());

        $leaveApplications = Leave::where('status', 'pending')->where('admin_status', 'approved')
            ->orderBy('created_at', 'desc')
            ->paginate(5, ['*'], 'leave_page');

        $ctoApplications = OvertimeRequest::where('admin_status', 'Ready for Review')
            ->orderBy('created_at', 'desc')
            ->paginate(5, ['*'], 'cto_page');

        $officials = HRSupervisor::all();

        return view('hr.requests', compact('leaveApplications', 'ctoApplications', 'officials'));
    }

    public function myRequests() {
        $user = auth()->user();

        if (!$user) {
            return redirect()->route('login')->with('error', 'Please log in to view your reservations.');
        }

        $leaves = $user->leaves()->orderBy('created_at', 'desc')->paginate(10);

        return view('hr.my_requests', compact('leaves',));
    }

    public function myExtendLeaveApplications(Request $request){

        // Get users who have leave violations with count
        $usersWithViolations = User::whereHas('leaveViolations', function ($query) use ($request) {
            $query
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['rejected', 'cancelled']);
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
            ->whereHas('leave', function($q) {
                $q->whereNotIn('status', ['rejected', 'cancelled']);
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

        return view('hr.extend_leave_application', compact('usersWithViolations'));
    }

    public function getUserLeaveApplications(Request $request, $userId)
    {
        $leaveApplications = LeaveViolation::with(['user', 'leave'])
            ->where('user_id', $userId)
            ->whereHas('leave', function ($q) {
                $q->whereNotIn('status', ['rejected', 'cancelled']);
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

        return view('hr.untimely_sick_leave_applications', compact('usersWithViolations'));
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

        return view('hr.leave_show', compact('leave'));
    }


    public function showLeaveCertification($leaveId)
    {
        $leave = Leave::findOrFail($leaveId);
        $daysRequested = Carbon::parse($leave->start_date)->diffInDays(Carbon::parse($leave->end_date)) + 1;

        return view('hr.leave_certification', compact('leave', 'daysRequested'));
    }

    public function showleave($id) {
        $leave = Leave::findOrFail($id);

        return view('hr.leave_details', compact('leave'));
    }

    public function showcto($id) {
        $cto = OvertimeRequest::findOrFail($id);

        return view('hr.cto_details', compact('cto'));
    }

    public function review(Request $request, $leaveId)
    {
        $request->validate([
            'status' => 'required|in:Approved,Rejected',
            'disapproval_reason' => 'nullable|string',
        ]);

        $status = strtolower($request->status);
        $leave = DB::transaction(function () use ($request, $leaveId, $status) {
            $leave = Leave::lockForUpdate()->findOrFail($leaveId);
            abort_unless($leave->canBeCancelled(), 403, 'This leave request has already been finalized.');
            abort_unless($leave->admin_status === 'approved', 403, 'Admin review is required first.');

            $updateData = [
                'hr_status' => $status,
                'status' => $status,
                'disapproval_reason' => $request->disapproval_reason,
                'approved_days_with_pay' => $request->approved_days_with_pay,
                'approved_days_without_pay' => $request->approved_days_without_pay,
                'others' => $request->others,
                'hr_officer_id' => auth()->id(),
            ];

            if ($status === 'approved') {
                app(\App\Services\LeaveDateReview::class)->apply($leave, $request, true);
                if ($leave->date_decisions !== null) {
                    $request->validate([
                        'approved_days_with_pay' => 'nullable|numeric|min:0',
                        'approved_days_without_pay' => 'nullable|numeric|min:0',
                    ]);
                    $withoutPay = (float) ($request->approved_days_without_pay ?? 0);
                    $withPay = (float) ($request->approved_days_with_pay ?? ($leave->approvedDayCount() - $withoutPay));
                    if ($withPay < 0 || abs($withPay + $withoutPay - $leave->approvedDayCount()) > 0.001) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['date_status' => 'Approved days with and without pay must total the selected approved dates.']);
                    }
                    $updateData['approved_days_with_pay'] = $withPay;
                    $updateData['approved_days_without_pay'] = $withoutPay;
                }
                $updateData['supervisor_status'] = 'approved';
                $updateData['supervisor_id'] = auth()->id();
            } else {
                $user = User::lockForUpdate()->findOrFail($leave->user_id);
                app(EmployeeController::class)->restoreLeaveBalance($user, $leave);
                app(\App\Services\LeaveDateReview::class)->rejectAll($leave, $request);
            }

            $leave->update($updateData);
            return $leave;
        });

        $user = $leave->user;
        $user->notify(new LeaveStatusNotification($leave,
            "Your leave request has been <span class='" .
            ($status === 'approved' ? 'text-green-500' : 'text-red-500') . "'>" .
            $status . "</span> by the HR.",
            $leave,
            'leave'
        ));

        try {
            Mail::to($user->email)->queue(new LeaveApprovalMail($leave, $status));
        } catch (\Exception $e) {
            \Log::error('Failed to send leave approval email: ' . $e->getMessage());
        }

        notify()->success('Leave application reviewed successfully!');
        return redirect()->route('hr.requests');
    }

    // public function ctoreview(Request $request, OvertimeRequest $cto)
    // {
    //     $request->validate([
    //         'hr_status' => 'required|in:Approved,Rejected',
    //         'disapproval_reason' => 'nullable|string',
    //     ]);

    //     $hrStatus = strtolower($request->hr_status);
    //     $status = $hrStatus;
    //     $supervisorStatus = $cto->supervisor_status;

    //     if ($hrStatus === 'approved') {
    //         $supervisorStatus = 'approved';

    //         $user = $cto->user;
    //         $hours = $cto->working_hours_applied;

    //         if ($user->overtime_balance >= $hours) {
    //             $user->decrement('overtime_balance', $hours);

    //             $remaining = $hours;
    //             $logs = $user->cocLogs()
    //                 ->where('coc_earned', '>', 0)
    //                 ->orderBy('expires_at', 'asc')
    //                 ->get();

    //             foreach ($logs as $log) {
    //                 if ($remaining <= 0) break;

    //                 if ($log->coc_earned >= $remaining) {
    //                     $log->decrement('coc_earned', $remaining);
    //                     $remaining = 0;
    //                 } else {
    //                     $remaining -= $log->coc_earned;
    //                     $log->decrement('coc_earned', $log->coc_earned);
    //                 }
    //             }
    //         } else {
    //             notify()->error('User does not have enough overtime balance.');
    //             return redirect()->back();
    //         }
    //     }

    //     $cto->update([
    //         'hr_status' => $hrStatus,
    //         'supervisor_status' => $supervisorStatus,
    //         'status' => $status,
    //         'disapproval_reason' => $request->disapproval_reason,
    //         'hr_officer_id' => auth()->id(),
    //     ]);

    //     $color = $status === 'approved' ? 'text-green-500' : 'text-red-500';

    //     $cto->user->notify(new LeaveStatusNotification(
    //         $cto,
    //         "Your CTO request has been <span class='{$color}'>{$status}</span> by the HR.",
    //         $cto,
    //         'leave'
    //     ));

    //     try {
    //         Mail::to($cto->user->email)->queue(new CTOApprovalMail($cto, $status));
    //     } catch (\Exception $e) {
    //         \Log::error('Failed to send CTO email: ' . $e->getMessage());
    //     }

    //     notify()->success('CTO application reviewed by HR.');
    //     return redirect()->route('hr.requests');
    // }

    public function ctoreview(Request $request, OvertimeRequest $cto)
    {
        $request->validate([
            'hr_status' => 'required|in:Approved,rejected',
            'disapproval_reason' => 'nullable|string',
        ]);

        $status = strtolower($request->hr_status);
        $cto = DB::transaction(function () use ($request, $cto, $status) {
            $cto = OvertimeRequest::lockForUpdate()->findOrFail($cto->id);
            abort_unless($cto->canBeCancelled(), 403, 'This CTO request has already been finalized.');

            if ($status === 'rejected') {
                $user = User::lockForUpdate()->findOrFail($cto->user_id);
                $this->restoreNewestCocLog($user, $cto->working_hours_applied);
                $user->increment('overtime_balance', $cto->working_hours_applied);
            }

            $cto->update([
                'hr_status' => $status,
                'status' => $status,
                'disapproval_reason' => $request->disapproval_reason,
                'hr_officer_id' => auth()->id(),
            ]);
            return $cto;
        });

        $color = $status === 'approved' ? 'text-green-500' : 'text-red-500';
        $cto->user->notify(new LeaveStatusNotification(
            $cto,
            "Your CTO request has been <span class='{$color}'>{$status}</span> by the HR.",
            $cto,
            'leave'
        ));

        try {
            Mail::to($cto->user->email)->queue(new CTOApprovalMail($cto, $status));
        } catch (\Exception $e) {
            \Log::error('Failed to send CTO email: ' . $e->getMessage());
        }

        notify()->success('CTO application reviewed by HR.');
        return redirect()->route('hr.requests');
    }

        public function generateLeaveReport($leaveId)
    {
        $leave = Leave::findOrFail($leaveId);
        $user = $leave->user;

        $vacationDeduction = in_array($leave->leave_type, ['Vacation Leave', 'Mandatory Leave']) ? $leave->creditDeduction() : 0;
        $sickDeduction = $leave->leave_type === 'Sick Leave' ? $leave->creditDeduction() : 0;
        $vacationBefore = $leave->vacation_balance_before ?? ($user->vacation_leave_balance + $vacationDeduction);
        $sickBefore = $leave->sick_balance_before ?? ($user->sick_leave_balance + $sickDeduction);
        $vacationBalance = $vacationBefore - $vacationDeduction;
        $sickBalance = $sickBefore - $sickDeduction;

        $data = [
            'user' => $user,
            'leave' => $leave,
            'vacationBalance' => $vacationBalance,
            'sickBalance' => $sickBalance,
            'vacationBefore' => $vacationBefore,
            'sickBefore' => $sickBefore,
            'vacationDeduction' => $vacationDeduction,
            'sickDeduction' => $sickDeduction,
            'date' => now()->format('F d, Y'),
        ];

        $pdf = Pdf::loadView('hr.leave_report', $data);

        return $pdf->download('leave_certificate.pdf');
    }

    public function showOvertime($id) {
        $overtimeRequests = OvertimeRequest::findOrFail($id);

        return view('hr.CTO.show_overtime_request', compact('overtimeRequests'));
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

        return view('hr.profile.index', compact('user', 'usedMandatoryLeaveDays', 'remainingLeaveDays', 'mandatoryBalance', 'gender'));
    }

    public function profile_edit(Request $request): View
    {
        return view('hr.profile.partials.update-profile-information-form', [
            'user' => $request->user(),
        ]);
    }
    public function password_edit(Request $request): View
    {
        return view('hr.profile.partials.update-password-form', [
            'user' => $request->user(),
        ]);
    }

    public function updateProfile(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->update($request->validated());

        notify()->success('Profile Updated Successfully!');

        return Redirect::route('hr.profile.partials.update-profile-information-form')->with('status', 'profile-updated');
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

        return Redirect::route('hr.profile.partials.update-profile-information-form')->with('status', 'email-updated');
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
        return view('hr.leaderboard', compact('employees'));
    }

    public function showHrModal()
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

        return view('hr.partials.hr-modal', compact('employees'));
    }

    public function calendar(Request $request)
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

        $availableYears = $this->getAvailableYears();

        return view('hr.holiday-calendar', compact(
            'groupedHolidays',
            'calendarData',
            'selectedYear',
            'availableYears'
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


    protected function getAvailableYears()
    {
        $minYear = YearlyHoliday::min('date')
            ? \Carbon\Carbon::parse(YearlyHoliday::min('date'))->year
            : date('Y');

        $maxYear = YearlyHoliday::max('date')
            ? \Carbon\Carbon::parse(YearlyHoliday::max('date'))->year
            : date('Y');

        $years = range($minYear, $maxYear + 1);
        return array_combine($years, $years);
    }
    public function holiday()
    {
        $holidays = YearlyHoliday::orderBy('date')->get();
        return view('hr.holidays.index', compact('holidays'));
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


    public function create()
    {
        return view('hr.holidays.create');
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'date' => 'required|date',
            'type' => 'required|in:regular,special,national',
            'repeats_annually' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        YearlyHoliday::create([
            'name' => $request->name,
            'date' => $request->date,
            'type' => $request->type,
            'repeats_annually' => $request->boolean('repeats_annually'),
        ]);

        return redirect()->route('hr.holidays.index')
            ->with('success', 'Holiday created successfully.');
    }

    public function edit(YearlyHoliday $holiday)
    {
        return view('hr.holidays.edit', compact('holiday'));
    }

    public function update(Request $request, YearlyHoliday $holiday)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'date' => 'required|date',
            'type' => 'required|in:regular,special,national',
            'repeats_annually' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $holiday->update([
            'name' => $request->name,
            'date' => $request->date,
            'type' => $request->type,
            'repeats_annually' => $request->boolean('repeats_annually'),
        ]);

        return redirect()->route('hr.holidays.index')
            ->with('success', 'Holiday updated successfully.');
    }

    public function destroy(YearlyHoliday $holiday)
    {
        $holiday->delete();

        return redirect()->route('hr.holidays.index')
            ->with('success', 'Holiday deleted successfully.');
    }
    public function approve($id, Request $request)
    {
        return DB::transaction(function () use ($id) {
            $cto = OvertimeRequest::lockForUpdate()->findOrFail($id);
            abort_unless($cto->canBeCancelled(), 403, 'This CTO request has already been finalized.');

            if (strtolower($cto->admin_status) !== 'ready for review') {
                notify()->error('Cannot approve. Admin review is required first.');
                return redirect()->back();
            }

            $cto->update(['hr_status' => 'approved', 'status' => 'approved', 'hr_officer_id' => auth()->id()]);
            notify()->success('CTO approved by HR.');
            return redirect()->back();
        });
    }

    public function reject($id)
    {
        return DB::transaction(function () use ($id) {
            $cto = OvertimeRequest::lockForUpdate()->findOrFail($id);
            abort_unless($cto->canBeCancelled(), 403, 'This CTO request has already been finalized.');
            $user = User::lockForUpdate()->findOrFail($cto->user_id);
            $this->restoreNewestCocLog($user, $cto->working_hours_applied);
            $user->increment('overtime_balance', $cto->working_hours_applied);
            $cto->update(['hr_status' => 'rejected', 'status' => 'rejected', 'hr_officer_id' => auth()->id()]);
            notify()->success('Overtime request rejected successfully.');
            return redirect()->back();
        });
    }

    public function cocLogs()
    {
        $logs = CompensatoryTimeLog::orderBy('created_at', 'desc')->paginate(10);
        return view('hr.CTO.coclog', compact('logs'));
    }

    public function users(Request $request)
    {
        $query = User::query();

        if ($request->has('search') && !empty($request->search)) {
            $searchTerm = $request->search;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('first_name', 'LIKE', "%{$searchTerm}%")
                ->orWhere('last_name', 'LIKE', "%{$searchTerm}%")
                ->orWhere('email', 'LIKE', "%{$searchTerm}%")
                ->orWhere('employee_code', 'LIKE', "%{$searchTerm}%");
            });
        }

        if ($request->has('order_by') && !empty($request->order_by)) {
            if ($request->order_by == 'created_at') {
                $query->orderBy('created_at', 'desc');
            } elseif ($request->order_by == 'last_name') {
                $query->orderBy('last_name', 'asc');
            }
        } else {
            $query->orderBy('first_name', 'asc');
        }

        if ($request->has('export') && $request->export == 'pdf') {
            $users = $query->get();
            $pdf = Pdf::loadView('hr.partials.user-pdf', compact('users'));
            return $pdf->download('users-list-'.now()->format('Y-m-d').'.pdf');
        }

        $users = $query->paginate(10);

        if ($request->ajax()) {
            return view('hr.partials.user-list', compact('users'));
        }

        return view('hr.users', compact('users'));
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
        $notification = auth()->user()->notifications()->find($id);

        if ($notification) {
            $notification->delete();
            return response()->json(['success' => true]);
        }

        return response()->json(['success' => false, 'message' => 'Notification not found']);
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
        return view('hr.CTO.my_cto_list', compact('overtimereq', 'overtime'));
    }

    public function myCtoRequests($id) {
        $overtime = OvertimeRequest::findOrFail($id);

        return view('hr.CTO.my_cto_show', compact('overtime'));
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
