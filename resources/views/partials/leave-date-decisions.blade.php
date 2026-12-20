@if ($leave->date_decisions !== null && count($leave->date_decisions) > 1)
    <div class="my-3">
        <p class="font-semibold">Leave date decisions ({{ $leave->approvedDayCount() }} of {{ $leave->days_applied }} dates approved)</p>
        <ul class="text-sm space-y-1">
            @foreach ($leave->date_decisions as $date => $decision)
                <li>{{ \Carbon\Carbon::parse($date)->format('M j, Y') }} - {{ ucfirst($decision['status']) }}@if ($decision['reason']) ({{ $decision['reason'] }}) @endif</li>
            @endforeach
        </ul>
    </div>
@endif
