@php
    $reviewDates = $leave->reviewDates();
@endphp
@if (!$leave->canBeCancelled() || (auth()->user()->role === 'admin' && $leave->admin_status !== 'pending'))
    @include('partials.leave-date-decisions')
@elseif (count($reviewDates) > 1)
    @php
        $approvedCount = count(array_filter($reviewDates, fn ($date) =>
            old('date_status.' . $date, $leave->date_decisions[$date]['status'] ?? 'approved') === 'approved'
        ));
    @endphp
    <fieldset data-leave-date-review class="space-y-2 my-3 border border-gray-200 rounded-lg p-3 w-full min-w-0">
        <legend class="font-semibold text-sm px-1">Review requested leave dates</legend>
        <p class="text-xs font-semibold text-blue-700 bg-blue-50 rounded px-2 py-1 inline-block" aria-live="polite">
            <span data-approved-count>{{ $approvedCount }}</span> of {{ count($reviewDates) }} approved
        </p>
        <p class="text-xs text-gray-600">Uncheck a date to disapprove it and restore applicable credits.</p>
        @if ($leave->admin_status === 'approved')
            <p class="text-xs text-gray-600">Leave pay fields blank to count approved dates as days with pay. Use Reject Request if all dates are unchecked.</p>
        @endif
        <div class="space-y-1.5 max-h-64 overflow-y-auto">
            @foreach ($reviewDates as $date)
                @php
                    $decision = $leave->date_decisions[$date] ?? ['status' => 'approved', 'reason' => null];
                    $approved = old('date_status.' . $date, $decision['status']) === 'approved';
                @endphp
                <div data-leave-date-row class="border border-gray-200 rounded-md">
                    <label class="flex flex-wrap items-center gap-2 cursor-pointer px-2 py-2 text-sm">
                        <input type="hidden" name="date_status[{{ $date }}]" value="disapproved">
                        <input type="checkbox" name="date_status[{{ $date }}]" value="approved"
                            data-date-checkbox @checked($approved)
                            class="w-4 h-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                        <span class="font-medium text-gray-800 flex-1">{{ \Carbon\Carbon::parse($date)->format('D, M j, Y') }}</span>
                        <span data-approved-label @class(['rounded px-1.5 py-0.5 text-xs font-semibold bg-green-100 text-green-800', 'hidden' => !$approved])>Approved</span>
                        <span data-disapproved-label @class(['rounded px-1.5 py-0.5 text-xs font-semibold bg-red-100 text-red-800', 'hidden' => $approved])>Disapproved</span>
                    </label>
                    <div data-date-reason @class(['px-2 pb-2', 'hidden' => $approved])>
                        <label class="text-xs text-gray-600">
                            Reason (optional)
                            <textarea name="date_reason[{{ $date }}]" rows="1" maxlength="2000" @disabled($approved)
                                class="block w-full rounded border-gray-300 text-sm mt-1 px-2 py-1 resize-y">{{ old('date_reason.' . $date, $decision['reason']) }}</textarea>
                        </label>
                    </div>
                </div>
            @endforeach
        </div>
    </fieldset>

    @once
        <script>
            document.addEventListener('change', function (event) {
                if (!event.target.matches('[data-date-checkbox]')) {
                    return;
                }

                const checkbox = event.target;
                const row = checkbox.closest('[data-leave-date-row]');
                const review = checkbox.closest('[data-leave-date-review]');
                const reason = row.querySelector('[data-date-reason]');

                row.querySelector('[data-approved-label]').classList.toggle('hidden', !checkbox.checked);
                row.querySelector('[data-disapproved-label]').classList.toggle('hidden', checkbox.checked);
                reason.classList.toggle('hidden', checkbox.checked);
                reason.querySelector('textarea').disabled = checkbox.checked;
                review.querySelector('[data-approved-count]').textContent =
                    review.querySelectorAll('[data-date-checkbox]:checked').length;
            });
        </script>
    @endonce
@elseif ($leave->days_applied > 1)
    <p class="text-sm text-gray-600 my-2">Individual dates cannot be reconstructed for this older application. Review the request as a whole.</p>
@endif
@error('date_status')
    <p class="text-sm text-red-600">{{ $message }}</p>
@enderror
@error('approved_days_with_pay')
    <p class="text-sm text-red-600">{{ $message }}</p>
@enderror
@error('approved_days_without_pay')
    <p class="text-sm text-red-600">{{ $message }}</p>
@enderror
@foreach ($errors->get('date_status.*') as $messages)
    @foreach ($messages as $message)
        <p class="text-sm text-red-600">{{ $message }}</p>
    @endforeach
@endforeach
@foreach ($errors->get('date_reason.*') as $messages)
    @foreach ($messages as $message)
        <p class="text-sm text-red-600">{{ $message }}</p>
    @endforeach
@endforeach
