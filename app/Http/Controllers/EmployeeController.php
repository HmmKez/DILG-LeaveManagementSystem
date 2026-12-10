<?php

namespace App\Http\Controllers;

use App\Exceptions\LeaveActionException;

use App\Services\LeaveRequestService;
use App\Services\LeaveDayCounter;

use App\Http\Controllers\Concerns\ManagesOwnCtoRequests;
use App\Http\Controllers\Concerns\ManagesOwnLeaveRequests;
use App\Support\PrivateFiles;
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
    use ManagesOwnLeaveRequests, ManagesOwnCtoRequests;

    protected function viewPrefix(): string
    {
        return 'employee';
    }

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
                            ->get();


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
                return \Carbon\Carbon::parse($leave->start_date)
                        ->diffInDays(\Carbon\Carbon::parse($leave->end_date)) + 1;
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
                return \Carbon\Carbon::parse($leave->start_date)
                        ->diffInDays(\Carbon\Carbon::parse($leave->end_date)) + 1;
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


    private function isDocumentRequired(Request  $request){
        if($request->start_date < now() && $request->days_applied > 5){
            return true;
        }

        if($request->start_date > now()){
            return true;
        }

        if($request->days_applied > 5){
            return true;
        }

        return false;
    }

    public function store(Request $request, YearlyHolidayService $yearlyHolidayService, LeaveRequestService $service, LeaveDayCounter $counter)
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
                'leave_files' => $this->isDocumentRequired($request) ? 'required|array' : 'array',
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

            $leaveValidationRules = [
                'days_applied' => $request->boolean('half_day') ? 'required|numeric|in:0.5' : 'required|integer|min:1|max:3',
            ];

            if ($request->wellness_leave_type === 'sick') {
                $leaveValidationRules = array_merge($leaveValidationRules, [
                    'in_hospital_details' => 'required_without:out_patient_details|string|nullable',
                    'out_patient_details' => 'required_without:in_hospital_details|string|nullable',
                    'leave_files' => $this->isDocumentRequired($request) ? 'required|array' : 'array',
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

    $inclusiveLeaveTypes = [
        'Maternity Leave',
        'Study Leave',
        'Rehabilitation Privilege',
        'Special Leave Benefits for Women Leave'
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
        'half_day' => 'sometimes|boolean',
        'days_applied' => $request->boolean('half_day') ? 'required|numeric|in:0.5' : 'required|integer|min:1',
        'signature' => auth()->user()->signature_path ? 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120' : 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        'commutation' => 'required|boolean',
        'leave_details' => 'nullable|array',
        'abroad_details' => 'nullable|string',
    ], $leaveValidationRules));



    $user = Auth::user();
    $startDate = Carbon::parse($request->start_date);
    $endDate = Carbon::parse($request->end_date);
    $daysBetween = $endDate->diffInDays(now());



    $requiredDocs = [
        'Maternity Leave' => 'Proof of Pregnancy (Ultrasound, Doctor’s Certificate)',
        'Paternity Leave' => 'Proof of Child Delivery (Birth Certificate, Medical Certificate, Marriage Contract)'
    ];

    $requiresDocs = in_array($request->leave_type, ['Maternity Leave', 'Paternity Leave']);

    if ($requiresDocs && !$request->hasFile('leave_files')) {
        return redirect()->back()->withErrors([
            'leave_files' => "For {$request->leave_type}, please upload the required documents: " . $requiredDocs[$request->leave_type]
        ]);
    }



    if ($request->boolean('half_day')) {
        $daysApplied = $counter->halfDay($request->leave_type, $startDate, $endDate);
    } elseif (in_array($request->leave_type, $inclusiveLeaveTypes)) {
        $daysApplied = $startDate->diffInDays($endDate) + 1;

        // ADDING 0.25 TO SOME LEAVE APPLICATIONS
        // if (in_array($request->leave_type, ['Sick Leave', 'Vacation Leave', 'Mandatory Leave'])){
        //     $temp = $daysApplied * 0.25;
        //     $daysApplied = $temp + $daysApplied;
        // }
        //-----------------------------------



    } else {
        $daysApplied = 0;
        $currentDate = $startDate->copy();
        $holidays = $yearlyHolidayService->getHolidaysBetweenDates($startDate, $endDate);

        while ($currentDate->lte($endDate)) {
            if (!$currentDate->isWeekend() && !in_array($currentDate->format('Y-m-d'), $holidays)) {
                $daysApplied++;
            }
            $currentDate->addDay();
        }

        if ($daysApplied === 0) {
            $isValidStartDate = !$startDate->isWeekend() && !$yearlyHolidayService->isHoliday($startDate);

            if ($isValidStartDate) {
                $daysApplied = 1;
                // ADDING 0.25 TO SOME LEAVE APPLICATIONS
                // if (in_array($request->leave_type, ['Sick Leave', 'Vacation Leave', 'Mandatory Leave'])){
                //     $temp = $daysApplied * 0.25;
                //     $daysApplied = $temp + $daysApplied;
                // }
                //-----------------------------------
            } else {
                return redirect()->back()->withErrors([
                    'start_date' => 'Your selected dates only include weekends/holidays which are not counted for this leave type.'
                ]);
            }
        }

        // ADDING 0.25 TO SOME LEAVE APPLICATIONS
        // if (in_array($request->leave_type, ['Sick Leave', 'Vacation Leave', 'Mandatory Leave'])){
        //     $temp = $daysApplied * 0.25;
        //     $daysApplied = $temp + $daysApplied;
        // }
        //-----------------------------------
    }

    $leaveFiles = [];
    if ($request->hasFile('leave_files')) {
        foreach ($request->file('leave_files') as $file) {
            $path = PrivateFiles::store($file, 'leave_files');
            $leaveFiles[] = $path;
        }
    }

    $leaveDetails = [];



    if ($request->leave_type === 'Vacation Leave') {

        if ($request->filled('within_philippines')) {
            $leaveDetails['Within the Philippines'] = $request->within_philippines;
        }
        if ($request->filled('abroad_details')) {
            $leaveDetails['Abroad'] = $request->abroad_details;
        }




    }





    if ( $request->leave_type === 'Special Privilege Leave') {

        if ($request->filled('within_philippines')) {
            $leaveDetails['Within the Philippines'] = $request->within_philippines;
        }
        if ($request->filled('abroad_details')) {
            $leaveDetails['Abroad'] = $request->abroad_details;
        }




    }



    if ($request->leave_type === 'Sick Leave') {
        if ($request->has('in_hospital')) {
            $leaveDetails['In Hospital'] = $request->input('in_hospital_details', 'Yes');
        }
        if ($request->has('out_patient')) {
            $leaveDetails['Out Patient'] = $request->input('out_patient_details', 'Yes');
        }


    }

    // WELLNESS
    if($request->leave_type === 'Wellness Leave'){

        if($request->wellness_leave_type === 'vacation'){
            if ($request->filled('within_philippines')) {
            $leaveDetails['Within the Philippines'] = $request->within_philippines;
            }
            if ($request->filled('abroad_details')) {
                $leaveDetails['Abroad'] = $request->abroad_details;
            }
        }

        if($request->wellness_leave_type === 'sick'){
            if ($request->has('in_hospital')) {
            $leaveDetails['In Hospital'] = $request->input('in_hospital_details', 'Yes');
            }
            if ($request->has('out_patient')) {
                $leaveDetails['Out Patient'] = $request->input('out_patient_details', 'Yes');
            }
        }

    }

    if ($request->leave_type === 'Study Leave') {
        if ($request->has('completion_masters')) {
            $leaveDetails[] = 'Completion of Master\'s Degree';
        }
        if ($request->has('bar_review')) {
            $leaveDetails[] = 'BAR Review';
        }
    }

    if ($request->leave_type === 'Other Purposes') {
        if ($request->has('monetization')) {
            $leaveDetails[] = 'Monetization of Leave Credits';
        }
        if ($request->has('terminal_leave')) {
            $leaveDetails[] = 'Terminal Leave';
        }
    }

    if ($request->leave_type === 'Others') {
        if ($request->filled('others_details')) {
            $leaveDetails[] = 'Other Details';
            $leaveDetails[] = $request->others_details;
        }
    }


    // if ($request->leave_type === 'Mandatory Leave') {
    //     $currentYear = Carbon::now()->year;

    //     $mandatoryLeaveUsed = Leave::where('user_id', $user->id)
    //         ->where('leave_type', 'Mandatory Leave')
    //         ->whereYear('start_date', $currentYear)
    //         ->whereIn('status', ['approved'])
    //         ->sum('days_applied');

    //     $remainingMandatoryLeave = 5 - $mandatoryLeaveUsed;

    //     if ($daysApplied > $remainingMandatoryLeave) {
    //         return redirect()->back()->withErrors(['end_date' => 'You have exceeded the 5-day Mandatory Leave for the year.']);
    //     }


    //     $user->vacation_leave_balance = $user->vacation_leave_balance - $daysApplied;
    //     $user->save();

    // }



    $newSignature = $request->hasFile('signature') ? PrivateFiles::store($request->file('signature'), 'signatures') : null;

    $violations = [];
    if ($isViolatesPriorDays) {
        $violations[] = [];
    }
    if ($request->leave_type === 'Sick Leave' && $daysBetween >= 7 && $startDate < now()) {
        $violations[] = ['violation_type' => 'sick_leave'];
    }

    try {
        $service->file($user, [
            'leave_type' => $request->leave_type,
            'leave_details' => json_encode($leaveDetails),
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'salary_file' => $request->salary_file,
            'days_applied' => $daysApplied,
            'commutation' => $request->commutation,
            'date_filing' => now(),
            'reason' => $request->reason,
            'signature' => $newSignature,
            'leave_files' => json_encode($leaveFiles),
            'status' => 'pending',
        ], $violations);
    } catch (LeaveActionException $e) {
        foreach ($leaveFiles as $path) {
            PrivateFiles::delete($path);
        }
        PrivateFiles::delete($newSignature);
        return back()->withInput()->withErrors(['end_date' => $e->getMessage()]);
    }

    notify()->success('Leave request submitted successfully! It is now pending approval.');
    return redirect()->back();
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


        $usedMandatoryLeaveDays = Leave::where('user_id', $user->id)
            ->where('leave_type', 'Mandatory Leave')
            ->where('mandatory_approval_year', now('Asia/Manila')->year)
            ->where('status', 'approved')
            ->sum('days_applied');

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
                "duration" => (float) $leave->days_applied,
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
