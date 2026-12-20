<div id="cocCreateLogsModal" class="{{ $errors->createCocLog->any() ? '' : 'hidden' }} fixed inset-0 bg-gray-900/70 z-[9999] flex items-center justify-center p-4" onclick="closecocCreateLogsModal(event)">
    <div class="w-full max-w-2xl bg-white shadow-2xl rounded-xl overflow-hidden" onclick="event.stopPropagation()">
        <div class="bg-gradient-to-r from-blue-600 to-blue-500 px-6 py-4 flex items-center justify-between">
            <h3 class="text-xl font-bold text-white">Create New COC Log</h3>
            <button type="button" onclick="closecocCreateLogsModal(event)" class="text-white/80 hover:text-white" aria-label="Close">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <form id="cocLogsForm" action="{{ route('coc-logs.store') }}" method="POST" class="p-6 max-h-[75vh] overflow-y-auto space-y-5">
            @csrf

            @if ($errors->createCocLog->any())
                <ul class="list-disc pl-5 text-sm text-red-600">
                    @foreach ($errors->createCocLog->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            <div class="bg-blue-50 p-4 rounded-lg border border-blue-100">
                <h4 class="text-sm font-medium text-blue-800 mb-3">Employee Information</h4>
                <label for="cocEmployeeSearch" class="block text-sm font-medium text-gray-700 mb-1">Select Employees*</label>
                <input id="cocEmployeeSearch" type="search" placeholder="Search employees..."
                       class="w-full px-3 py-2 border border-gray-300 rounded-md mb-2">
                <div class="bg-white border border-gray-300 rounded-md max-h-44 overflow-y-auto divide-y divide-gray-100">
                    @foreach ($users as $user)
                        <label class="flex items-center gap-3 px-3 py-2 hover:bg-gray-50 cursor-pointer" data-coc-employee>
                            <input type="checkbox" name="user_ids[]" value="{{ $user->id }}" @checked(in_array($user->id, (array) old('user_ids', [])))
                                   class="rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                            <span class="min-w-0">
                                <span class="block text-sm font-medium text-gray-800">{{ $user->first_name }} {{ $user->last_name }}</span>
                                <span class="block text-xs text-gray-500">{{ $user->position }} {{ $user->employee_code }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
                <p id="cocSelectedCount" class="text-xs text-blue-800 mt-2" aria-live="polite">0 employees selected</p>
            </div>

            <div class="bg-blue-50 p-4 rounded-lg border border-blue-100 space-y-4">
                <h4 class="text-sm font-medium text-blue-800">Activity Information</h4>
                <div>
                    <label for="coc_activity_id" class="block text-sm font-medium text-gray-700 mb-1">Activity Name*</label>
                    <select id="coc_activity_id" name="coc_activity_id" required
                            class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                        <option value="">Select an Activity</option>
                        @foreach ($activities as $activity)
                            <option value="{{ $activity->id }}" @selected(old('coc_activity_id') == $activity->id)
                                    data-date="{{ $activity->activity_date->toDateString() }}" data-issuance="{{ $activity->issuance }}">
                                {{ $activity->activity_name }} — {{ $activity->activity_date->format('M d, Y') }}
                            </option>
                        @endforeach
                    </select>
                    @if ($activities->isEmpty())
                        <p class="text-sm text-gray-600 mt-1">No activities available. HR must create an activity first.</p>
                    @endif
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="cocActivityDate" class="block text-sm font-medium text-gray-700 mb-1">Activity Date</label>
                        <input id="cocActivityDate" type="date" readonly
                               class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-100 text-gray-700">
                    </div>
                    <div>
                        <label for="coc_earned" class="block text-sm font-medium text-gray-700 mb-1">COC Earned (hours)*</label>
                        <input id="coc_earned" type="number" name="coc_earned" value="{{ old('coc_earned') }}" min="0.5" max="40" step="0.01" required
                               class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                        <p class="text-xs text-gray-500 mt-1">These hours apply to each selected employee.</p>
                    </div>
                </div>
            </div>

            <div class="bg-gray-50 p-4 rounded-lg border border-gray-200 space-y-3">
                <div>
                    <label for="cocIssuance" class="block text-sm font-medium text-gray-700 mb-1">Issuance Details</label>
                    <textarea id="cocIssuance" rows="3" readonly
                              class="w-full px-3 py-2 border border-gray-300 rounded-md bg-gray-100 text-gray-700"></textarea>
                </div>
                <div>
                    <p class="text-sm font-medium text-gray-700 mb-1">Attachments</p>
                    <p id="cocNoActivity" class="text-sm text-gray-500">Select an activity to view its attachments.</p>
                    @foreach ($activities as $activity)
                        <div data-coc-activity-attachments="{{ $activity->id }}" class="hidden text-sm space-y-1">
                            @forelse ($activity->attachments ?? [] as $index => $attachment)
                                <a href="{{ route('coc-activities.attachment', [$activity->id, $index]) }}" class="block text-blue-700 hover:underline break-all">{{ $attachment['name'] }}</a>
                            @empty
                                <p class="text-gray-500">No attachments.</p>
                            @endforelse
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="pt-4 border-t border-gray-200 flex flex-col sm:flex-row justify-end gap-3">
                <button type="button" onclick="closecocCreateLogsModal(event)" class="px-4 py-2 border border-gray-300 text-gray-700 rounded-md hover:bg-gray-50">Cancel</button>
                <button type="submit" @disabled($activities->isEmpty() || $users->isEmpty()) class="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700 disabled:opacity-50">Issue COC</button>
            </div>
        </form>
    </div>
</div>

<script>
    function opencocCreateLogsModal() {
        document.getElementById('cocCreateLogsModal').classList.remove('hidden');
        document.body.classList.add('overflow-hidden');
    }

    function closecocCreateLogsModal(event) {
        event.stopPropagation();
        document.getElementById('cocCreateLogsModal').classList.add('hidden');
        document.body.classList.remove('overflow-hidden');
    }

    (() => {
        const form = document.getElementById('cocLogsForm');
        const search = document.getElementById('cocEmployeeSearch');
        const activity = document.getElementById('coc_activity_id');
        const employees = form.querySelectorAll('[data-coc-employee]');

        function updateCount() {
            const count = form.querySelectorAll('input[name="user_ids[]"]:checked').length;
            document.getElementById('cocSelectedCount').textContent =
                count + (count === 1 ? ' employee selected' : ' employees selected');
        }

        function updateActivity() {
            const selected = activity.selectedOptions[0];
            document.getElementById('cocActivityDate').value = selected?.dataset.date || '';
            document.getElementById('cocIssuance').value = selected?.dataset.issuance || '';
            document.getElementById('cocNoActivity').classList.toggle('hidden', Boolean(activity.value));

            form.querySelectorAll('[data-coc-activity-attachments]').forEach(section => {
                section.classList.toggle('hidden', section.dataset.cocActivityAttachments !== activity.value);
            });
        }

        search.addEventListener('input', () => {
            const term = search.value.trim().toLowerCase();
            employees.forEach(employee => {
                employee.classList.toggle('hidden', !employee.textContent.toLowerCase().includes(term));
            });
        });

        form.addEventListener('change', updateCount);
        activity.addEventListener('change', updateActivity);
        updateCount();
        updateActivity();
    })();
</script>
