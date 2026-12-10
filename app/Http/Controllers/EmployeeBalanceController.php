<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\LeaveBalanceService;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;

class EmployeeBalanceController extends Controller
{
    public function index(Request $request)
    {
        $totalEmployees = User::count();
        $search = $request->input('search');
        $query = User::query();

        // Apply search filter
        if ($search) {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                      ->orWhere('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('position', 'like', "%{$search}%");
            });
        }

        // If it's an AJAX request, return a partial view
        if ($request->ajax()) {
            $employees = $query->paginate(10)->withQueryString();
            return view('admin.partials.employee-balances', compact('employees'))->render();
        }

        // Get employees with pagination
        $employees = $query->paginate(10)->withQueryString();

        $departments = User::select('department')
        ->whereNotNull('department')
        ->distinct()
        ->orderBy('department')  // Sorts alphabetically in ascending order
        ->pluck('department');


        // Return the full view with data
        return view('admin.employee-balances', compact('employees', 'departments', 'search', 'totalEmployees'));
    }



    public function update(Request $request, User $user, LeaveBalanceService $balances)
    {

        $validated = $request->validate([
            'vacation_leave_balance' => 'required|decimal:0,3|min:0|max:99999.999',
            'mandatory_leave_balance' => 'required|decimal:0,3|min:0|max:99999.999',
            'sick_leave_balance' => 'required|decimal:0,3|min:0|max:99999.999',
            'maternity_leave' => 'required|integer|min:0|max:2147483647',
            'paternity_leave' => 'required|integer|min:0|max:2147483647',
            'solo_parent_leave' => 'required|integer|min:0|max:2147483647',
            'study_leave' => 'required|integer|min:0|max:2147483647',
            'vawc_leave' => 'required|integer|min:0|max:2147483647',
            'rehabilitation_leave' => 'required|integer|min:0|max:2147483647',
            'special_leave_benefit' => 'required|integer|min:0|max:2147483647',
            'special_privilege_leave' => 'required|integer|min:0|max:2147483647',
            'special_emergency_leave' => 'required|integer|min:0|max:2147483647',
            'wellness_leave_balance' => 'required|decimal:0,3|min:0|max:99999.999',
            'reason' => 'required|string|max:1000',
            'expected' => 'sometimes|array',
            'expected.*' => 'required|numeric',
        ]);

        $balances->adjust($user, Arr::except($validated, ['reason', 'expected']), $validated['reason'], $request->user(), $validated['expected'] ?? []);

        return response()->json([
            'success' => true,
            'message' => 'Employee balances updated successfully.',
            'data' => $user->fresh()
        ]);
    }

    //HR
    public function indexHr(Request $request)
    {
        $totalEmployees = User::count();
        $search = $request->input('search');
        $query = User::query();

        // Apply search filter
        if ($search) {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                      ->orWhere('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('position', 'like', "%{$search}%");
            });
        }

        // If it's an AJAX request, return a partial view
        if ($request->ajax()) {
            $employees = $query->paginate(10)->withQueryString();
            return view('hr.partials.employee-balances', compact('employees'))->render();
        }

        // Get employees with pagination
        $employees = $query->paginate(10)->withQueryString();

        $departments = User::select('department')
        ->whereNotNull('department')
        ->distinct()
        ->orderBy('department')  // Sorts alphabetically in ascending order
        ->pluck('department');

        // Return the full view with data
        return view('hr.employee-balances', compact('employees', 'departments', 'search', 'totalEmployees'));
    }
}
