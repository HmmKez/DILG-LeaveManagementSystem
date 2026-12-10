<?php

namespace App\Http\Controllers;

use App\Exceptions\LeaveActionException;

use App\Http\Controllers\Concerns\ManagesOwnCtoRequests;
use App\Http\Controllers\Concerns\ManagesOwnLeaveRequests;
use App\Services\LeaveRequestService;
use App\Support\PrivateFiles;
use App\Mail\CTOApprovalMail;
use App\Models\User;
use App\Models\HRSupervisor;
use App\Models\Leave;
use App\Models\LeaveViolation;
use App\Models\OvertimeRequest;
use App\Models\YearlyHoliday;
use App\Services\YearlyHolidayService;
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
    use ManagesOwnLeaveRequests, ManagesOwnCtoRequests;

    protected function viewPrefix(): string
    {
        return 'hr';
    }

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
                            ->get();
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

    public function storeLeave(Request $request, YearlyHolidayService $yearlyHolidayService, LeaveRequestService $service)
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
                'days_applied' => 'required|integer|max:3',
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
        'days_applied' => 'required|integer|min:1',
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

    if (in_array($request->leave_type, $inclusiveLeaveTypes)) {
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

    public function makeCTORequest()
    {
        $overtimereq = OvertimeRequest::where('user_id', auth()->id())->get();

        $appliedDates = OvertimeRequest::where('user_id', auth()->id())
                    ->get('inclusive_dates');
        $holidays = Holiday::select('date')->get();

        return view('hr.make_cto_request', compact('overtimereq', 'appliedDates', 'holidays'));
    }

    public function requests()
    {
        if (Auth::user()->role !== 'hr') {
            abort(403, 'Unauthorized access.');
        }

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
                    // Authorized download URLs only; raw storage paths are no longer public.
                    'leave_files' => $violation->leave && auth()->user()->can('viewAttachments', $violation->leave)
                        ? $violation->leave->attachmentUrls()
                        : null,
                ];
            });

        return response()->json($leaveApplications);
    }

    public function show($id) {
        $leave = Leave::findOrFail($id);
        $this->authorize('view', $leave);

        return view('hr.leave_show', compact('leave'));
    }
    













    public function showLeaveCertification($leaveId)
    {
        $leave = Leave::findOrFail($leaveId);
        $this->authorize('view', $leave);
        $daysRequested = Carbon::parse($leave->start_date)->diffInDays(Carbon::parse($leave->end_date)) + 1;

        return view('hr.leave_certification', compact('leave', 'daysRequested'));
    }

    public function showleave($id) {
        $leave = Leave::findOrFail($id);
        $this->authorize('view', $leave);

        return view('hr.leave_details', compact('leave'));
    }

    public function showcto($id) {
        $cto = OvertimeRequest::findOrFail($id);
        $this->authorize('view', $cto);

        return view('hr.cto_details', compact('cto'));
    }

    public function review(Request $request, $leaveId, LeaveRequestService $service)
    {

        // dd($request);


        $leave = Leave::findOrFail($leaveId);
        $this->authorize('view', $leave);
        $user = $leave->user;

        $request->validate([
            'status' => 'required|in:Approved,Rejected',
            'approved_days_with_pay' => 'nullable|decimal:0,3|min:0|max:99.999',
            'approved_days_without_pay' => 'nullable|decimal:0,3|min:0|max:99.999',
            'disapproval_reason' => 'nullable|string',
        ]);

        $hr_status = strtolower($request->status);

        $updateData = [
            'hr_status' => $hr_status,
            'status' => $hr_status === 'rejected' ? 'rejected' : $leave->status,
            'disapproval_reason' => $request->disapproval_reason,
            'approved_days_with_pay' => $request->approved_days_with_pay,
            'approved_days_without_pay' => $request->approved_days_without_pay,
            'others' => $request->others,
            'hr_officer_id' => auth()->id(),
        ];

        if ($hr_status === 'approved') {
            $updateData['supervisor_status'] = 'approved';
            $updateData['supervisor_id'] = auth()->id();
            $updateData['status'] = 'approved';
        }

        if ($hr_status === 'rejected') {
            // Returns the days to the owner once, only if the request still holds them.
            $service->reject($leave, $updateData);
        } else {
            try {
                $service->approve($leave, $updateData);
            } catch (LeaveActionException $e) {
                notify()->warning($e->getMessage());
                return redirect()->route('hr.requests');
            }
        }

        $user->notify(new LeaveStatusNotification($leave,
            "Your leave request has been <span class='" .
            ($leave->status === 'approved' ? 'text-green-500' : 'text-red-500') . "'>" .
            $leave->status . "</span> by the HR.",
            $leave,
            'leave'
        ));



        $status = $leave->status;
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

    public function ctoreview(Request $request, OvertimeRequest $cto, LeaveRequestService $service)
{
    // dd('here');
    $request->validate([
        'hr_status' => 'required|in:Approved,rejected',
        'disapproval_reason' => 'nullable|string',
    ]);

    $hrStatus = strtolower($request->hr_status);
    $status = $hrStatus;
    $supervisorStatus = $cto->supervisor_status;
    $user = $cto->user;


    if ($hrStatus === 'approved') {
        $supervisorStatus = 'approved';

        $user = $cto->user;
        $hours = $cto->working_hours_applied;

        // Mark as deducted
        // $cto->is_balance_deducted = true;
        // Only deduct if not already deducted
        // if (!$cto->is_balance_deducted) {
        //     if ($user->overtime_balance >= $hours) {
        //         $user->decrement('overtime_balance', $hours);

        //         $remaining = $hours;
        //         $logs = $user->cocLogs()
        //             ->where('coc_earned', '>', 0)
        //             ->orderBy('expires_at', 'asc')
        //             ->get();

        //         foreach ($logs as $log) {
        //             if ($remaining <= 0) break;

        //             if ($log->coc_earned >= $remaining) {
        //                 $log->decrement('coc_earned', $remaining);
        //                 $remaining = 0;
        //             } else {
        //                 $remaining -= $log->coc_earned;
        //                 $log->decrement('coc_earned', $log->coc_earned);
        //             }
        //         }


        //     } else {
        //         notify()->error('User does not have enough overtime balance.');
        //         return redirect()->back();
        //     }
        // }
    }

    if ($hrStatus === 'approved' && ! $cto->holdsBalance()) {
        notify()->warning('This CTO request is cancelled or rejected and cannot be approved.');
        return redirect()->route('hr.requests');
    }

    $attributes = [
        'hr_status' => $hrStatus,
        'status' => $status,
        'disapproval_reason' => $request->disapproval_reason,
        'hr_officer_id' => auth()->id(),
    ];

    if ($hrStatus === 'rejected') {
        // Returns the hours to the owner once, only if the request still holds them.
        $service->rejectCto($cto, $attributes);
    } else {
        try {
            $service->approveCto($cto, $attributes);
        } catch (LeaveActionException $e) {
            notify()->warning($e->getMessage());
            return redirect()->route('hr.requests');
        }
    }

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
        $this->authorize('view', $leave);
        $user = $leave->user;

        $daysRequested = Carbon::parse($leave->start_date)->diffInDays(Carbon::parse($leave->end_date)) + 1;
        $vacationBalance = $user->vacation_leave_balance - ($leave->leave_type == 'Vacation Leave' ? $daysRequested : 0);
        $sickBalance = $user->sick_leave_balance - ($leave->leave_type == 'Sick Leave' ? $daysRequested : 0);

        $data = [
            'user' => $user,
            'leave' => $leave,
            'vacationBalance' => $vacationBalance,
            'sickBalance' => $sickBalance,
            'daysRequested' => $daysRequested,
            'date' => now()->format('F d, Y'),
        ];

        $pdf = Pdf::loadView('hr.leave_report', $data);

        return $pdf->download('leave_certificate.pdf');
    }

    public function showOvertime($id) {
        $overtimeRequests = OvertimeRequest::findOrFail($id);
        $this->authorize('view', $overtimeRequests);

        return view('hr.CTO.show_overtime_request', compact('overtimeRequests'));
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
                return \Carbon\Carbon::parse($leave->start_date)
                        ->diffInDays(\Carbon\Carbon::parse($leave->end_date)) + 1;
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
                return \Carbon\Carbon::parse($leave->start_date)
                        ->diffInDays(\Carbon\Carbon::parse($leave->end_date)) + 1;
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
        $this->authorize('view', $leave);
        $officials = HRSupervisor::all();

        $supervisor = User::where('role', 'supervisor')->first();
        $hr = User::where('role', 'hr')->first();

        $pdf = PDF::loadView('pdf.leave_details', compact('leave', 'supervisor', 'hr', 'officials'));

        return $pdf->stream('leave_request_' . $leave->id . '.pdf');
    }

    public function viewCtoPdf($id)
{
    $overtime = OvertimeRequest::findOrFail($id);
    $this->authorize('view', $overtime);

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
    public function approve($id, LeaveRequestService $service)
    {
        $request = OvertimeRequest::findOrFail($id);
        $this->authorize('view', $request);

        if ($request->admin_status !== 'Ready for Review') {
            notify()->error('Cannot approve. Admin review is required first.');
            return redirect()->back();
        }

        if ($request->hr_status === 'pending') {
            try {
                $service->approveCto($request, ['hr_status' => 'approved']);
                notify()->success('CTO approved by HR.');
            } catch (LeaveActionException $e) {
                notify()->warning($e->getMessage());
            }
        } else {
            notify()->error('This request has already been processed by HR.');
        }

        return redirect()->back();
    }

    public function reject($id, LeaveRequestService $service)
    {
        $overtime = OvertimeRequest::findOrFail($id);
        $this->authorize('view', $overtime);

        // Used to set hr_status only, so the hours deducted at filing were lost.
        $service->rejectCto($overtime, ['hr_status' => 'rejected', 'status' => 'rejected', 'hr_officer_id' => auth()->id()]);

        notify()->success('Overtime request rejected successfully.');
        return redirect()->back();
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
        $this->authorize('view', $overtime);

        return view('hr.CTO.my_cto_show', compact('overtime'));
    }

    

    

    

    

    
}
