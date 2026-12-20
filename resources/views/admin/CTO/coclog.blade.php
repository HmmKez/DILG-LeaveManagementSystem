@extends('layouts.admin.sidebar-header')

@section('content')
    @include('admin.CTO.modal.coclog_create', ['users' => $users, 'activities' => $activities])
    @foreach ($cocLogs as $log)
        @include('admin.CTO.modal.coclog_delete', ['log' => $log])
        @include('admin.CTO.modal.coclog_update', ['log' => $log])
    @endforeach

    <div class="fixed top-4 right-4 z-[9999] sm:top-6 sm:right-6">
        <x-notify::notify />
    </div>
    @notifyJs

    <div class="container max-w-7xl mx-auto px-2 sm:px-4 lg:px-6 py-3 sm:py-5">
        <div class="bg-white rounded-lg shadow-sm sm:shadow-md overflow-hidden">
            <div class="p-3 sm:p-4 border-b border-gray-200">
                <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-3">
                    <h2 class="text-lg font-bold">COC Logs Management</h2>
                    <button type="button" onclick="opencocCreateLogsModal()" class="px-3 py-2 bg-blue-600 text-white text-sm rounded-md font-medium hover:bg-blue-700">
                        Create New COC Log
                    </button>
                </div>
                <form method="GET" action="{{ route('coc_logs.admin') }}" class="mt-5 flex flex-col sm:flex-row gap-2">
                    <input type="search" name="search" value="{{ $search }}" placeholder="Search employees or activities..." class="flex-grow border border-gray-300 rounded-md px-3 py-2 text-sm">
                    <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded-md hover:bg-blue-700 text-sm">Search</button>
                    <a href="{{ route('coc_logs.admin') }}" class="px-4 py-2 border border-gray-300 rounded-md text-sm text-center">Clear</a>
                </form>
            </div>

            <div id="coclog-content">
                @include('admin.CTO.partials.coclog_table', ['cocLogs' => $cocLogs])
            </div>
        </div>
    </div>
@endsection

@notifyCss
