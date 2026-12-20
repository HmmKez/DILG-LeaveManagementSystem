<?php

namespace App\Http\Controllers;
use App\Models\Holiday;
use App\Models\YearlyHoliday;
use App\Services\YearlyHolidayService;
use App\Models\OvertimeRequest;
use App\Models\HRSupervisor;
use App\Models\Leave;
use App\Models\User;
use App\Models\TimeManagement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDF;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use App\Http\Requests\ProfileUpdateRequest;
use App\Http\Requests\EmailUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmployeeController extends Controller
{
    public function indexLMS(Request $request) {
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

        return view('employee.dashboard', compact('teamLeaves', 'birthdays', 'month', 'overtimeRequests'));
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
        return view('employee.leaderboard', compact('employees'));
    }


    public function showUsersModal()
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

        $employees = $employees
                        ->sortBy(['total_absences', 'last_name'])
                        ->values();

        return view('employee.partials.users-modal', compact('employees'));
    }


    public function loginLmsCto() {
        return view('main_resources.logins.lms_cto_login');
    }

    public function makeRequest()
    {
        $leaves = Leave::where('user_id', Auth::id())->latest()->get();
        $gender = Auth::user()->gender;
        return view('employee.make_request', compact('leaves', 'gender'));
    }


    public function store(Request $request, YearlyHolidayService $yearlyHolidayService)
{

    $leaveValidationRules = [];
    $isViolatesPriorDays = false;

    switch ($request->leave_type) {
        case 'Vacation Leave':
        case 'Special Privilege Leave':
            $leaveValidationRules = [
                'within_philippines' => 'required_without:abroad_details|string|nullable',
                'abroad_details' => 'required_without:within_philippines|string|nullable',
            ];
            break;

        case 'Sick Leave':
            $leaveValidationRules = [
                'in_hospital_details' => 'required_without:out_patient_details|string|nullable',
                'out_patient_details' => 'required_without:in_hospital_details|string|nullable',
                'leave_files' => 'nullable|array',
                'leave_files.*' => 'file|mimes:pdf,jpg,jpeg,png|max:1048'

            ];
            break;

        case 'Study Leave':
            $leaveValidationRules = [
                'completion_masters' => 'required_without:bar_review|boolean|nullable',
                'bar_review' => 'required_without:completion_masters|boolean|nullable',
            ];
            break;

        case 'Other Purposes':
            $leaveValidationRules = [
                'monetization' => 'required_without:terminal_leave|boolean|nullable',
                'terminal_leave' => 'required_without:monetization|boolean|nullable',
            ];
            break;
        case 'Wellness Leave':

            $leaveValidationRules = [];

            if ($request->wellness_leave_type === 'sick') {
                $leaveValidationRules = array_merge($leaveValidationRules, [
                    'in_hospital_details' => 'required_without:out_patient_details|string|nullable',
                    'out_patient_details' => 'required_without:in_hospital_details|string|nullable',
                    'leave_files' => 'nullable|array',
                    'leave_files.*' => 'file|mimes:pdf,jpg,jpeg,png|max:1048',
                ]);
            }

            break;

        case 'Others':
            $leaveValidationRules = [
                'others_details' => 'required|string|nullable'
            ];
            break;
    }

    $advanceFilingRules = [
        'Vacation Leave' => 5,
        'Special Privilege Leave' => 7,
        'Solo Parent Leave' => 5,
        'Special Leave Benefits for Women Leave' => 5,
        'Sick Leave' => 0,
        'Maternity Leave' => 0,
        'Paternity Leave' => 0,
        'Mandatory Leave' => 0,
    ];

    $isViolatesPriorDays = false;
    $request->validate(array_merge([
        'leave_type' => 'required|string',
        'start_date' => [
            'required',
            'date',
            function ($attribute, $value, $fail) use ($request, $advanceFilingRules, &$isViolatesPriorDays) {
                $leaveType = $request->leave_type;
                $startDate = Carbon::parse($value);
                $today = Carbon::now();
                $advanceDaysRequired = $advanceFilingRules[$leaveType] ?? 0;

                if ($advanceDaysRequired > 0) {
                    $minStartDate = $today->copy()->addDays($advanceDaysRequired);

                    if ($startDate->lt($minStartDate)) {
                        $isViolatesPriorDays = true;
                    }
                }
            }
        ],
        'end_date' => 'required|date|after_or_equal:start_date',
        'reason' => 'nullable|string',
        'leave_files.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
        'four_day_workweek' => 'required|boolean',
        'signature' => auth()->user()->signature_path ? 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120' : 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        'commutation' => 'required|boolean',
        'leave_details' => 'nullable|array',
        'abroad_details' => 'nullable|string',
    ], $leaveValidationRules));

    $startDate = Carbon::parse($request->start_date)->startOfDay();
    $endDate = Carbon::parse($request->end_date)->startOfDay();
    $requestedDates = $yearlyHolidayService->leaveDates($startDate, $endDate, $request->leave_type);
    $daysApplied = count($requestedDates);
    if ($daysApplied < 1 || ($request->leave_type === 'Wellness Leave' && $daysApplied > 3)) {
        throw ValidationException::withMessages(['days_applied' => 'Invalid number of leave days.']);
    }

    $medicalLeave = $request->leave_type === 'Sick Leave'
        || ($request->leave_type === 'Wellness Leave' && $request->wellness_leave_type === 'sick');
    $requiresDocuments = in_array($request->leave_type, ['Maternity Leave', 'Paternity Leave'])
        || ($medicalLeave && ($startDate->gt(now()->startOfDay()) || $daysApplied > 5));
    if ($requiresDocuments && !$request->hasFile('leave_files')) {
        throw ValidationException::withMessages(['leave_files' => 'Please upload the required supporting documents for this leave request.']);
    }

    $uploadedPaths = [];
    try {
        DB::transaction(function () use ($request, $daysApplied, $requestedDates, $startDate, $endDate, $isViolatesPriorDays, &$uploadedPaths) {
            $user = User::lockForUpdate()->findOrFail(auth()->id());
            $leave = new Leave([
                'user_id' => $user->id,
                'leave_type' => $request->leave_type,
                'leave_details' => json_encode($this->leaveDetails($request)),
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'salary_file' => $request->salary_file,
                'days_applied' => $daysApplied,
                'requested_dates' => $requestedDates,
                'four_day_workweek' => $request->boolean('four_day_workweek'),
                'commutation' => $request->commutation,
                'date_filing' => now(),
                'reason' => $request->reason,
                'status' => 'pending',
                'vacation_balance_before' => $user->vacation_leave_balance,
                'sick_balance_before' => $user->sick_leave_balance,
            ]);

            $this->validateLeaveEntitlement($user, $leave);
            $this->deductLeaveBalance($user, $leave);

            $leaveFiles = [];
            foreach ($request->file('leave_files', []) as $file) {
                $path = $file->store('leave_files', 'local');
                if ($path === false) {
                    throw ValidationException::withMessages(['leave_files' => 'Unable to store the attachment.']);
                }
                $leaveFiles[] = $path;
                $uploadedPaths[] = $path;
            }

            $signaturePath = $user->signature_path;
            if ($request->hasFile('signature')) {
                $signaturePath = $request->file('signature')->store('signatures', 'local');
                if ($signaturePath === false) {
                    throw ValidationException::withMessages(['signature' => 'Unable to store the signature.']);
                }
                $uploadedPaths[] = $signaturePath;
                $user->update(['signature_path' => $signaturePath]);
            }

            $leave->signature = $signaturePath;
            $leave->leave_files = json_encode($leaveFiles);
            $leave->save();

            if ($isViolatesPriorDays) {
                $leave->violations()->create(['user_id' => $user->id]);
            }
            if ($request->leave_type === 'Sick Leave' && $endDate->diffInDays(now()) >= 7 && $startDate < now()) {
                $leave->violations()->create(['user_id' => $user->id, 'violation_type' => 'sick_leave']);
            }
        });
    } catch (\Throwable $exception) {
        Storage::disk('local')->delete($uploadedPaths);
        throw $exception;
    }

    notify()->success('Leave request submitted successfully! It is now pending approval.');
    return redirect()->back();
}

    public function estimateLeaveDays(Request $request, YearlyHolidayService $yearlyHolidayService)
    {
        $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'leave_type' => 'required|string',
        ]);

        $days = $yearlyHolidayService->countLeaveDays(
            Carbon::parse($request->start_date),
            Carbon::parse($request->end_date),
            $request->leave_type
        );

        $deductsBalance = Leave::balanceColumnsFor($request->leave_type) !== [];
        return response()->json([
            'days_applied' => $days,
            'standard_deduction' => $deductsBalance ? Leave::creditDaysFor($days, false) : 0,
            'four_day_deduction' => $deductsBalance ? Leave::creditDaysFor($days, true) : 0,
        ]);
    }

    private function leaveDetails(Request $request): array
    {
        $details = [];
        $type = $request->leave_type;
        if (in_array($type, ['Vacation Leave', 'Special Privilege Leave'])
            || ($type === 'Wellness Leave' && $request->wellness_leave_type === 'vacation')) {
            if ($request->filled('within_philippines')) {
                $details['Within the Philippines'] = $request->within_philippines;
            }
            if ($request->filled('abroad_details')) {
                $details['Abroad'] = $request->abroad_details;
            }
        }

        if ($type === 'Sick Leave' || ($type === 'Wellness Leave' && $request->wellness_leave_type === 'sick')) {
            if ($request->has('in_hospital') || $request->filled('in_hospital_details')) {
                $details['In Hospital'] = $request->input('in_hospital_details') ?? 'Yes';
            }
            if ($request->has('out_patient') || $request->filled('out_patient_details')) {
                $details['Out Patient'] = $request->input('out_patient_details') ?? 'Yes';
            }
        }

        if ($type === 'Study Leave') {
            if ($request->has('completion_masters')) {
                $details[] = "Completion of Master's Degree";
            }
            if ($request->has('bar_review')) {
                $details[] = 'BAR Review';
            }
        }
        if ($type === 'Other Purposes') {
            if ($request->has('monetization')) {
                $details[] = 'Monetization of Leave Credits';
            }
            if ($request->has('terminal_leave')) {
                $details[] = 'Terminal Leave';
            }
        }
        if ($type === 'Others' && $request->filled('others_details')) {
            $details[] = 'Other Details';
            $details[] = $request->others_details;
        }

        return $details;
    }

    private function validateLeaveEntitlement(User $user, Leave $leave): void
    {
        if (Leave::balanceColumnsFor($leave->leave_type) !== []) {
            return;
        }

        $available = match ($leave->leave_type) {
            'Maternity Leave' => $user->maternity_leave,
            'Paternity Leave' => $user->paternity_leave,
            'Solo Parent Leave' => $user->solo_parent_leave,
            'Study Leave' => $user->study_leave,
            '10-Day VAWC Leave' => $user->vawc_leave,
            'Rehabilitation Privilege' => $user->rehabilitation_leave,
            'Special Leave Benefits for Women Leave' => $user->special_leave_benefit,
            'Special Emergency Leave' => $user->special_emergency_leave,
            default => 0,
        };

        if ($available < $leave->days_applied) {
            throw ValidationException::withMessages(['days_applied' => 'Insufficient leave balance.']);
        }
    }


public function cancel(Leave $leave)
{
        DB::transaction(function () use ($leave) {
            $leave = Leave::lockForUpdate()->findOrFail($leave->id);
            $this->authorize('cancel', $leave);
            $user = User::lockForUpdate()->findOrFail($leave->user_id);
            $this->restoreLeaveBalance($user, $leave);
            $leave->update(['status' => 'cancelled']);
        });
        return redirect()->back()->with('success', 'Leave request cancelled and held credits restored.');
    }


    public function cancelCTO(OvertimeRequest $cto)
    {
        DB::transaction(function () use ($cto) {
            $cto = OvertimeRequest::lockForUpdate()->findOrFail($cto->id);
            $this->authorize('cancel', $cto);
            $user = User::lockForUpdate()->findOrFail($cto->user_id);
            $this->restoreNewestCocLog($user, $cto->working_hours_applied);
            $user->increment('overtime_balance', $cto->working_hours_applied);
            $cto->update(['status' => 'cancelled']);
        });
        return redirect()->back()->with('success', 'CTO request cancelled and held COC hours restored.');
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
            throw ValidationException::withMessages(['working_hours_applied' => 'Unable to fully restore COC balance. Please contact HR.']);
        }
    }


public function restore(Leave $leave)
{
        $this->authorize('restore', $leave);
        DB::transaction(function () use ($leave) {
            $leave = Leave::lockForUpdate()->findOrFail($leave->id);
            abort_unless($leave->status === 'cancelled', 403);
            $user = User::lockForUpdate()->findOrFail($leave->user_id);
            $this->deductLeaveBalance($user, $leave);
            $leave->update(['status' => $leave->hr_status === 'approved' ? 'approved' : 'pending']);
        });
        return redirect()->back();
    }


public function restoreCTO(OvertimeRequest $cto)
{
        $this->authorize('restore', $cto);
        DB::transaction(function () use ($cto) {
            $cto = OvertimeRequest::lockForUpdate()->findOrFail($cto->id);
            abort_unless($cto->status === 'cancelled', 403);
            $user = User::lockForUpdate()->findOrFail($cto->user_id);
            if ($user->overtime_balance < $cto->working_hours_applied) {
                throw ValidationException::withMessages(['working_hours_applied' => 'Insufficient COC balance.']);
            }
            $this->deductOldestCocLog($user, $cto->working_hours_applied);
            $user->decrement('overtime_balance', $cto->working_hours_applied);
            $cto->update(['status' => $cto->hr_status === 'approved' ? 'approved' : 'pending']);
        });
        return redirect()->back();
    }



private function deductOldestCocLog($user, int $totalHours): void
    {
        $cocLogs = $user->cocLogs()
            ->where('is_expired', false)
            ->where('coc_earned', '>', 0)
            ->orderBy('expires_at', 'asc')
            ->lockForUpdate()
            ->get();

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

        if ($totalHours > 0) {
            throw new \Exception('Not enough COC balance to deduct.');
        }
    }

public function restoreLeaveBalance($user, $leave)
    {
        $credits = $leave->creditDeduction();
        foreach (Leave::balanceColumnsFor($leave->leave_type) as $column) {
            $user->$column += $credits;
        }
        $user->save();
    }

    private function deductLeaveBalance($user, $leave)
    {
        $credits = $leave->creditDeduction();
        $columns = Leave::balanceColumnsFor($leave->leave_type);
        foreach ($columns as $column) {
            if ($user->$column < $credits) {
                throw ValidationException::withMessages(['days_applied' => 'Insufficient leave balance.']);
            }
            $user->$column -= $credits;
        }
        $user->save();
    }

    public function showRequests() {
        $user = auth()->user();

        if (!$user) {
            return redirect()->route('login')->with('error', 'Please log in to view your reservations.');
        }

        $leaves = $user->leaves()->orderBy('created_at', 'desc')->paginate(10);

        return view('employee.leave_request', compact('leaves',));
    }

    public function show(Leave $leave) {
        $this->authorize('view', $leave);

        return view('employee.leave_show', compact('leave'));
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

        return view('employee.profile.index', compact('user', 'usedMandatoryLeaveDays', 'remainingLeaveDays', 'mandatoryBalance', 'gender'));
    }


    public function profile_edit(Request $request): View
    {
        return view('employee.profile.partials.update-profile-information-form', [
            'user' => $request->user(),
        ]);
    }
    public function password_edit(Request $request): View
    {
        return view('employee.profile.partials.update-password-form', [
            'user' => $request->user(),
        ]);
    }

    public function updateProfile(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->update($request->validated());

        notify()->success('Profile Updated Successfully!');

        return Redirect::route('employee.profile.partials.update-profile-information-form')->with('status', 'profile-updated');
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

        return Redirect::route('employee.profile.partials.update-profile-information-form')->with('status', 'email-updated');
    }

    public function getLeaves(Request $request)
    {
        $month = $request->month ?? date('m');

        $leaves = Leave::with('user:id,name,first_name,last_name,profile_image')
            ->whereMonth('start_date', $month)
            ->orderBy('start_date', 'asc')
            ->get();

        return response()->json($leaves->map(function ($leave) {
            return [
                "id" => $leave->id,
                "first_name" => $leave->user->first_name,
                "last_name" => $leave->user->last_name,
                "start" => \Carbon\Carbon::parse($leave->start_date)->format('F j, Y'),
                "end" => \Carbon\Carbon::parse($leave->end_date)->format('F j, Y'),
                "status" => ucfirst($leave->status),
                "duration" => $leave->absenceDays(),
                "approved_dates" => $leave->status === 'approved' && $leave->hasPartialDateReview()
                    ? array_map(fn ($date) => Carbon::parse($date)->format('F j, Y'), $leave->approvedDates())
                    : null,
                "profile_image" => $leave->user->profile_image ? asset('storage/profile_images/' . $leave->user->profile_image) : asset('images/default.png')
            ];
        }));
    }

    public function getOvertimes(Request $request)
    {
        $month = $request->month ?? date('m');

        $overtimes = OvertimeRequest::with('user:id,name,first_name,last_name,profile_image')
            ->where('inclusive_dates', 'LIKE', '%-'.str_pad($month, 2, '0', STR_PAD_LEFT).'-%')
            ->orderByRaw("SUBSTRING_INDEX(inclusive_dates, ',', 1) ASC")
            ->get();

        return response()->json($overtimes->map(function ($overtime) {
            $dates = explode(', ', $overtime->inclusive_dates);
            $firstDate = \Carbon\Carbon::parse($dates[0]);
            $lastDate = \Carbon\Carbon::parse(end($dates));

            $dateDisplay = count($dates) === 1
                ? $firstDate->format('F j, Y')
                : $firstDate->format('F j, Y') . ' to ' . $lastDate->format('F j, Y');

            return [
                "id" => $overtime->id,
                "first_name" => $overtime->user?->first_name ?? 'Unknown',
                "last_name" => $overtime->user?->last_name ?? '',
                "date" => $dateDisplay,
                "admin_status" => ucfirst($overtime->admin_status ?? 'Pending'),
                "hours" => $overtime->working_hours_applied ?? 0,
                "profile_image" => $overtime->user?->profile_image
                    ? asset('storage/profile_images/' . $overtime->user->profile_image)
                    : asset('images/default.png'),
                "all_dates" => array_map(fn($d) => \Carbon\Carbon::parse($d)->format('F j, Y'), $dates)
            ];
        }));
    }

    public function updateProfileImage(Request $request)
    {
        $request->validate([
            'profile_image' => 'nullable|image|mimes:jpg,png,jpeg,gif,svg|max:2048',
        ]);

        $user = Auth::user();

        if ($request->hasFile('profile_image')) {
            if ($user->profile_image) {
                Storage::delete('public/profile_pictures/' . $user->profile_image);
            }

            $imagePath = $request->file('profile_image')->store('profile_images', 'public');
            $filename = basename($imagePath);


            $user->update(['profile_image' => $filename]);
        }

        return back()->with('success', 'Profile image updated successfully!');
    }

    public function viewPdf(Leave $leave)
    {
        $this->authorize('view', $leave);
        $officials = HRSupervisor::all();

        $supervisor = User::where('role', 'supervisor')->first();
        $hr = User::where('role', 'hr')->first();

        $pdf = PDF::loadView('pdf.leave_details', compact('leave', 'supervisor', 'hr', 'officials'));

        return $pdf->stream('leave_request_' . $leave->id . '.pdf');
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

        return view('employee.holiday-calendar', compact(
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

    public function editLeave(Leave $leave) {
        $this->authorize('update', $leave);
        abort_unless($leave->status === 'pending' && $leave->admin_status === 'pending' && $leave->hr_status === 'pending' && $leave->supervisor_status === 'pending', 403);
        $id = $leave->id;
        return view(auth()->user()->role . '.edit', compact('id', 'leave'));
    }

    public function updateLeave(Request $request, Leave $leave, YearlyHolidayService $yearlyHolidayService)
{
    $this->authorize('update', $leave);
    abort_unless($leave->status === 'pending' && $leave->admin_status === 'pending' && $leave->hr_status === 'pending' && $leave->supervisor_status === 'pending', 403);

    $leaveValidationRules = [];

    switch ($request->leave_type) {
        case 'Vacation Leave':
        case 'Special Privilege Leave':
            $leaveValidationRules = [
                'within_philippines' => 'required_without:abroad_details|string|nullable',
                'abroad_details' => 'required_without:within_philippines|string|nullable',
            ];
            break;

        case 'Sick Leave':
            $leaveValidationRules = [
                'in_hospital_details' => 'required_without:out_patient_details|string|nullable',
                'out_patient_details' => 'required_without:in_hospital_details|string|nullable',
            ];
            break;

        case 'Study Leave':
            $leaveValidationRules = [
                'completion_masters' => 'required_without:bar_review|boolean|nullable',
                'bar_review' => 'required_without:completion_masters|boolean|nullable',
            ];
            break;

        case 'Other Purposes':
            $leaveValidationRules = [
                'monetization' => 'required_without:terminal_leave|boolean|nullable',
                'terminal_leave' => 'required_without:monetization|boolean|nullable',
            ];
            break;

        case 'Others':
            $leaveValidationRules = [
                'others_details' => 'required|string|nullable'
            ];
            break;
    }

    $advanceFilingRules = [
        'Vacation Leave' => 5,
        'Special Privilege Leave' => 7,
        'Solo Parent Leave' => 5,
        'Special Leave Benefits for Women Leave' => 5,
        'Sick Leave' => 0,
        'Maternity Leave' => 0,
        'Paternity Leave' => 0,
        'Mandatory Leave' => 0,
    ];

    $request->validate(array_merge([
        'leave_type' => ['required', Rule::in(['Vacation Leave', 'Mandatory Leave', 'Sick Leave', 'Wellness Leave', 'Special Privilege Leave', 'Maternity Leave', 'Paternity Leave', 'Solo Parent Leave', 'Study Leave', '10-Day VAWC Leave', 'Rehabilitation Privilege', 'Special Leave Benefits for Women Leave', 'Special Emergency Leave'])],
        'start_date' => [
            'required',
            'date',
            function ($attribute, $value, $fail) use ($request, $advanceFilingRules) {
                $leaveType = $request->leave_type;
                $startDate = Carbon::parse($value);
                $today = Carbon::now();
                $advanceDaysRequired = $advanceFilingRules[$leaveType] ?? 0;

                if ($advanceDaysRequired > 0) {
                    $minStartDate = $today->copy()->addDays($advanceDaysRequired);

                    if ($startDate->lt($minStartDate)) {
                        $fail("You must request {$leaveType} at least {$advanceDaysRequired} days in advance.");
                    }
                }
            }
        ],
        'end_date' => 'required|date|after_or_equal:start_date',
        'reason' => 'nullable|string',
        'leave_files.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048', // Multiple files
        'four_day_workweek' => 'required|boolean',
        'commutation' => 'required|boolean',
        'leave_details' => 'nullable|array',
        'abroad_details' => 'nullable|string',
    ], $leaveValidationRules));

    $startDate = Carbon::parse($request->start_date)->startOfDay();
    $endDate = Carbon::parse($request->end_date)->startOfDay();
    $requestedDates = $yearlyHolidayService->leaveDates($startDate, $endDate, $request->leave_type);
    $days_applied = count($requestedDates);
    if ($days_applied < 1 || ($request->leave_type === 'Wellness Leave' && $days_applied > 3)) {
        throw ValidationException::withMessages(['days_applied' => 'Invalid number of leave days.']);
    }

    return DB::transaction(function () use ($request, $leave, $days_applied, $requestedDates) {
        $leave = Leave::lockForUpdate()->findOrFail($leave->id);
        abort_unless($leave->status === 'pending' && $leave->admin_status === 'pending' && $leave->hr_status === 'pending' && $leave->supervisor_status === 'pending', 403);
        $user = User::lockForUpdate()->findOrFail($leave->user_id);
        $this->restoreLeaveBalance($user, $leave);

        $leaveFiles = json_decode($leave->leave_files ?? '[]', true) ?: [];
        if ($request->hasFile('leave_files')) {
            foreach ($request->file('leave_files') as $file) {
                $path = $file->store('leave_files', 'local');
                $leaveFiles[] = $path;
            }
        }

        $leaveDetails = $this->leaveDetails($request);
        if ($request->leave_type === 'Wellness Leave' && $leave->leave_type === 'Wellness Leave' && !$request->filled('wellness_leave_type')) {
            $leaveDetails = json_decode($leave->leave_details ?? '[]', true) ?: [];
        }

        $leave->update([
            'leave_type' => $request->leave_type,
            'leave_details' => json_encode($leaveDetails),
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'salary_file' => $request->salary_file,
            'days_applied' => $days_applied,
            'requested_dates' => $requestedDates,
            'four_day_workweek' => $request->boolean('four_day_workweek'),
            'commutation' => $request->commutation,
            'reason' => $request->reason,
            'signature' => $leave->signature,
            'leave_files' => json_encode($leaveFiles),
            'status' => 'pending',
            'vacation_balance_before' => $user->vacation_leave_balance,
            'sick_balance_before' => $user->sick_leave_balance,
        ]);

        $this->validateLeaveEntitlement($user, $leave);
        $this->deductLeaveBalance($user, $leave);
        notify()->success('Leave request updated successfully!');
        return redirect()->back()->with('success', 'Leave request updated successfully.');
    });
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
}
