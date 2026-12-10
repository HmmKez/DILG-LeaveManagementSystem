@extends('layouts.sidebar-header')
@section('content')
    <x-notify::notify />
    @foreach ($leaves as $leave)
        @include('employee.leave modal.cancel_leavel_request', ['leave' => $leave])
        @include('employee.leave modal.restore_leave_request', ['leave' => $leave])
        @include('employee.leave modal.delete_leave_request', ['leave' => $leave])
    @endforeach
    <div class="animate-fade-in">
        <div class="bg-white shadow-md rounded-lg p-4 sm:p-6">

            <h3 class="text-xl sm:text-2xl font-bold mb-3 text-gray-800">Your Leave Requests</h3>

            <!-- Mobile Cards View -->
            <div class="block sm:hidden space-y-4">
                @foreach ($leaves as $leave)
                    <div class="border rounded-lg p-4 hover:shadow-md transition">
                        <div class="flex justify-between items-start">
                            <div>
                                <h4 class="font-medium text-gray-800">{{ $leave->leave_type }}</h4>
                                <p class="text-sm text-gray-600 mt-1">
                                    {{ \Carbon\Carbon::parse($leave->start_date)->format('M d') }} -
                                    {{ \Carbon\Carbon::parse($leave->end_date)->format('M d, Y') }}
                                </p>
                            </div>
                            <div>
                                @php
                                    $status_classes = [
                                        'pending' => 'bg-yellow-500',
                                        'approved' => 'bg-green-500',
                                        'rejected' => 'bg-red-500',
                                        'waiting' => 'bg-orange-500',
                                        'cancelled' => 'bg-gray-500 line-through',
                                    ];
                                @endphp
                                <span
                                    class="px-2 py-1 text-xs text-white rounded-lg {{ $status_classes[$leave->display_status] }}">
                                    {{ ucfirst($leave->display_status) }}
                                </span>
                            </div>
                        </div>

                        <div class="mt-3">
                            @php $details = json_decode($leave->leave_details, true); @endphp
                            @if ($details)
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($details as $key => $value)
                                        <span class="bg-blue-100 text-blue-700 px-2 py-0.5 rounded text-xs">
                                            {{ $key }}: {{ $value }}
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div class="mt-3 text-sm text-gray-700">
                            {{ Str::limit($leave->reason ?? 'No reason provided', 50) }}
                        </div>

                        <div class="mt-3 flex justify-between items-center">
                            <span class="text-sm font-medium">{{ $leave->days_applied }} day(s)</span>

                            <!-- Mobile dropdown menu -->
                            <div x-data="{ open: false }" class="relative">
                                <button @click="open = !open" class="text-gray-600 hover:text-gray-900 focus:outline-none">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none"
                                        viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M12 6h.01M12 12h.01M12 18h.01" />
                                    </svg>
                                </button>

                                <div x-show="open" @click.away="open = false"
                                    class="absolute right-0 mt-2 w-40 bg-white border rounded-lg shadow-lg z-50">

                                    <a href="{{ route('employee.leave_show', $leave) }}"
                                        class="block text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                        View
                                    </a>

                                    @if (!now()->gte(\Carbon\Carbon::parse($leave->start_date)))
                                        @if ($leave->status !== 'approved' && $leave->status !== 'rejected')
                                            <a href="{{ route('employee.leave_edit', $leave->id) }}"
                                                class="block text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                                Edit
                                            </a>
                                        @endif
                                    @endif

                                    @if ($leave->status !== 'cancelled' && $leave->status !== 'rejected')
                                        <button type="button" onclick="openCancelLeaveModal({{ $leave->id }})"
                                            class="block w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                            Cancel
                                        </button>
                                    @endif

                                    @if ($leave->status === 'cancelled')
                                        <button type="button" onclick="openRestoreLeaveModal({{ $leave->id }})"
                                            class="block w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                            Restore
                                        </button>
                                    @endif

                                    <button type="button" onclick="openDeleteLeaveModal({{ $leave->id }})"
                                        class="block w-full text-left px-4 py-2 text-sm text-red-600 hover:bg-red-100">
                                        Delete
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            <!-- Desktop Table View -->
            <div class="hidden sm:block">
                <table class="w-full border-collapse">
                    <thead>
                        <tr class="text-gray-600 text-sm bg-gray-100 border-b">
                            <th class="p-3 text-left">Type</th>
                            <th class="p-3 text-left">Leave Details</th>
                            <th class="p-3 text-left">Reason</th>
                            <th class="p-3 text-left">Start Date</th>
                            <th class="p-3 text-left">End Date</th>
                            <th class="p-3 text-left">Status</th>
                            <th class="p-3 text-left">Days</th>
                            <th class="p-3 text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($leaves as $leave)
                            <tr class="border-b even:bg-gray-50 hover:bg-gray-100 transition">
                                <td class="p-3 font-medium text-gray-800">{{ $leave->leave_type }}</td>
                                <td class="p-3">
                                    @php $details = json_decode($leave->leave_details, true); @endphp
                                    @if ($details)
                                        <div class="flex flex-wrap gap-2">
                                            @foreach ($details as $key => $value)
                                                <span class="bg-blue-100 text-blue-700 px-2 py-1 rounded text-xs">
                                                    {{ $key }}: {{ $value }}
                                                </span>
                                            @endforeach
                                        </div>
                                    @else
                                        <span class="text-gray-500">N/A</span>
                                    @endif
                                </td>
                                <td class="p-3 text-gray-700">{{ $leave->reason ?? 'No reason provided' }}</td>
                                <td class="p-3 text-gray-700 whitespace-nowrap">
                                    {{ \Carbon\Carbon::parse($leave->start_date)->format('M d, Y') }}</td>
                                <td class="p-3 text-gray-700 whitespace-nowrap">
                                    {{ \Carbon\Carbon::parse($leave->end_date)->format('M d, Y') }}</td>
                                <td class="p-3">
                                    @php
                                        $status_classes = [
                                            'pending' => 'bg-yellow-500',
                                            'approved' => 'bg-green-500',
                                            'rejected' => 'bg-red-500',
                                            'waiting' => 'bg-orange-500',
                                            'cancelled' => 'bg-gray-500 line-through',
                                        ];
                                    @endphp

                                    <span
                                        class="px-2 py-1 text-xs text-white rounded-lg {{ $status_classes[$leave->display_status] }}">
                                        {{ ucfirst($leave->display_status) }}
                                    </span>
                                </td>

                                <td class="p-3 text-center text-gray-800">
                                    {{ $leave->days_applied }}
                                </td>
                                <td class="p-3 text-center">
                                    <!-- Three-dot menu button -->
                                    <div x-data="{ open: false }" class="relative inline-block">
                                        <button @click="open = !open"
                                            class="text-gray-600 hover:text-gray-900 focus:outline-none">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none"
                                                viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round"
                                                    d="M12 6h.01M12 12h.01M12 18h.01" />
                                            </svg>
                                        </button>

                                        <!-- Dropdown menu -->
                                        <div x-show="open" @click.away="open = false"
                                            class="absolute right-0 mt-2 w-40 bg-white border rounded-lg shadow-lg z-50">

                                            <a href="{{ route('employee.leave_show', $leave) }}"
                                                class="block text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                                View
                                            </a>

                                            @if (!now()->gte(\Carbon\Carbon::parse($leave->start_date)))
                                                @if ($leave->status !== 'approved' && $leave->status !== 'rejected')
                                                    <a href="{{ route('employee.leave_edit', $leave->id) }}"
                                                        class="block text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                                        Edit
                                                    </a>
                                                @endif
                                            @endif

                                            @if ($leave->status !== 'cancelled' && $leave->status !== 'rejected')
                                                <button type="button" onclick="openCancelLeaveModal({{ $leave->id }})"
                                                    class="block w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                                    Cancel
                                                </button>
                                            @endif

                                            @if ($leave->status === 'cancelled')
                                                <button type="button" onclick="openRestoreLeaveModal({{ $leave->id }})"
                                                    class="block w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">
                                                    Restore
                                                </button>
                                            @endif

                                            <button type="button" onclick="openDeleteLeaveModal({{ $leave->id }})"
                                                class="block w-full text-left px-4 py-2 text-sm text-red-600 hover:bg-red-100">
                                                Delete
                                            </button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Pagination -->
        <div class="mt-4 flex flex-col sm:flex-row justify-between items-center space-y-2 sm:space-y-0">
            <p class="text-gray-600 text-xs sm:text-sm">
                Showing {{ $leaves->firstItem() }} to {{ $leaves->lastItem() }} of {{ $leaves->total() }} requests
            </p>
            <div class="text-xs sm:text-sm">
                {{ $leaves->appends(request()->query())->links() }}
            </div>
        </div>
    </div>

    <script>
        function deleteLeave(id) {
            if (confirm("Are you sure you want to delete this leave request?")) {
                fetch(`/leave/delete/${id}`, {
                        method: 'DELETE',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}'
                        }
                    })
                    .then(response => response.json())
                    .then(data => {
                        alert(data.message);
                        location.reload();
                    })
                    .catch(error => console.error('Error:', error));
            }
        }

        const successMessage = document.getElementById('success-message');
        if (successMessage) {
            setTimeout(() => {
                successMessage.style.display = 'none';
            }, 3000);
        }

        const errorMessage = document.getElementById('error-message');
        if (errorMessage) {
            setTimeout(() => {
                errorMessage.style.display = 'none';
            }, 3000);
        }
    </script>

    <style>
        .animate-fade-in {
            animation: fadeIn 0.5s ease-out;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
@endsection
