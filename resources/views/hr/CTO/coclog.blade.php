@extends('layouts.hr.sidebar-header')

@section('content')
    @include('hr.CTO.modal.coclog_create')
    @foreach ($cocLogs as $log)
        @include('admin.CTO.modal.coclog_update', ['log' => $log])
    @endforeach

    <div class="fixed top-4 right-4 z-[9999] sm:top-6 sm:right-6">
        <x-notify::notify />
    </div>
    @notifyJs

    <div class="container max-w-7xl mx-auto px-2 sm:px-4 lg:px-6 py-3 sm:py-5 space-y-5">
        <div class="bg-white rounded-lg shadow-sm sm:shadow-md overflow-hidden">
            <div class="p-3 sm:p-4 border-b border-gray-200">
                <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-3">
                    <h2 class="text-lg font-bold">COC Activities</h2>
                    <button type="button" onclick="opencocCreateLogsModal()" class="px-3 py-2 bg-blue-600 text-white text-sm rounded-md font-medium hover:bg-blue-700">
                        Create new activity for COC
                    </button>
                </div>
                <form method="GET" action="{{ route('coc_logs.hr') }}" class="mt-5 flex flex-col sm:flex-row gap-2">
                    <input type="search" name="search" value="{{ $search }}" placeholder="Search activities or employees..." class="flex-grow border border-gray-300 rounded-md px-3 py-2 text-sm">
                    <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded-md hover:bg-blue-700 text-sm">Search</button>
                    <a href="{{ route('coc_logs.hr') }}" class="px-4 py-2 border border-gray-300 rounded-md text-sm text-center">Clear</a>
                </form>
            </div>

            <div class="overflow-x-auto p-3 sm:p-4">
                @if ($activities->isEmpty())
                    <p class="py-8 text-center text-gray-500">No COC activities found.</p>
                @else
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-4 py-3 text-left">Activity Name</th>
                                <th class="px-4 py-3 text-left">Activity Date</th>
                                <th class="px-4 py-3 text-left">Issuance Details</th>
                                <th class="px-4 py-3 text-left">Attachments</th>
                                <th class="px-4 py-3 text-left">Created By</th>
                                <th class="px-4 py-3 text-left">Employees Issued</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach ($activities as $activity)
                                <tr class="hover:bg-gray-50">
                                    <td class="px-4 py-4 font-medium text-gray-900">{{ $activity->activity_name }}</td>
                                    <td class="px-4 py-4 whitespace-nowrap">{{ $activity->activity_date->format('M d, Y') }}</td>
                                    <td class="px-4 py-4 min-w-48 whitespace-pre-wrap break-words">{{ $activity->issuance }}</td>
                                    <td class="px-4 py-4">
                                        @forelse ($activity->attachments ?? [] as $index => $attachment)
                                            <a href="{{ route('coc-activities.attachment', [$activity->id, $index]) }}" class="block text-blue-700 hover:underline break-all">{{ $attachment['name'] }}</a>
                                        @empty
                                            <span class="text-gray-500">None</span>
                                        @endforelse
                                    </td>
                                    <td class="px-4 py-4 whitespace-nowrap">{{ $activity->creator?->first_name }} {{ $activity->creator?->last_name }}</td>
                                    <td class="px-4 py-4">{{ $activity->coc_logs_count }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <div class="mt-3">{{ $activities->links() }}</div>
                @endif
            </div>
        </div>

        <div class="bg-white rounded-lg shadow-sm sm:shadow-md overflow-hidden">
            <div class="p-4 border-b border-gray-200">
                <h2 class="text-lg font-bold">Issued COC Logs</h2>
            </div>
            @include('admin.CTO.partials.coclog_table', ['cocLogs' => $cocLogs])
        </div>
    </div>
@endsection

@notifyCss
