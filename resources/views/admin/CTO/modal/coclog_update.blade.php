@php
    $isEditable = auth()->user()->role === 'admin' && $log->status === 'active';
    $updateErrors = $errors->getBag('updateCocLog' . $log->id);
@endphp

<div id="cocUpdateModal-{{ $log->id }}" class="{{ $updateErrors->any() ? '' : 'hidden' }} fixed inset-0 bg-gray-900/70 z-[9999] flex items-center justify-center p-4">
    <div class="w-full max-w-2xl bg-white shadow-2xl rounded-xl overflow-hidden" onclick="event.stopPropagation()">
        <div class="bg-gradient-to-r from-blue-600 to-blue-500 px-6 py-4">
            <div class="flex items-center justify-between">
                <h3 class="text-xl font-bold text-white">{{ $isEditable ? 'Edit COC Log' : 'COC Log Details' }}</h3>
                <button type="button" onclick="closecocUpdateModal(event, {{ $log->id }})" class="text-white/80 hover:text-white" aria-label="Close">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <div class="mt-3 text-white">
                <p class="font-medium">{{ $log->user->first_name }} {{ $log->user->last_name }}</p>
                <p class="text-xs text-blue-100">{{ $log->user->position }} · Expires {{ $log->expires_at?->format('M j, Y') ?? 'N/A' }}</p>
            </div>
        </div>

        <div class="p-6 max-h-[70vh] overflow-y-auto space-y-4">
            @if ($updateErrors->any())
                <ul class="list-disc pl-5 text-sm text-red-600">
                    @foreach ($updateErrors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            @if ($log->status !== 'active')
                <p class="text-sm text-yellow-800 bg-yellow-50 border border-yellow-200 p-3 rounded">This COC log cannot be modified because it is {{ $log->status }}.</p>
            @endif

            <div class="bg-gray-50 border border-gray-200 p-4 rounded-lg space-y-3">
                <h4 class="text-sm font-medium text-gray-700">Activity Information</h4>
                <div>
                    <label class="block text-xs text-gray-500 mb-1">Activity Name</label>
                    <p class="font-medium text-gray-900">{{ $log->activity_name }}</p>
                </div>
                <div>
                    <label class="block text-xs text-gray-500 mb-1">Activity Date</label>
                    <p class="text-gray-900">{{ $log->activity_date }}</p>
                </div>
                <div>
                    <label class="block text-xs text-gray-500 mb-1">Issuance Details</label>
                    <p class="text-gray-900 whitespace-pre-wrap break-words">{{ $log->issuance }}</p>
                </div>
                @if ($log->activity)
                    <div>
                        <p class="text-xs text-gray-500 mb-1">Attachments</p>
                        @forelse ($log->activity->attachments ?? [] as $index => $attachment)
                            <a href="{{ route('coc-activities.attachment', [$log->activity->id, $index]) }}" class="block text-sm text-blue-700 hover:underline break-all">{{ $attachment['name'] }}</a>
                        @empty
                            <p class="text-sm text-gray-500">No attachments.</p>
                        @endforelse
                    </div>
                @endif
            </div>

            @if ($isEditable)
                <form action="{{ route('coc-logs.update', $log->id) }}" method="POST" id="cocLogsForm-{{ $log->id }}" class="space-y-4">
                    @csrf
                    @method('PUT')
                    <div class="bg-blue-50 border border-blue-100 p-4 rounded-lg">
                        <label for="coc-earned-{{ $log->id }}" class="block text-sm font-medium text-gray-700 mb-1">COC Earned (hours)*</label>
                        <input id="coc-earned-{{ $log->id }}" type="number" name="coc_earned" value="{{ $updateErrors->any() ? old('coc_earned', $log->coc_earned) : $log->coc_earned }}"
                               min="0.5" max="40" step="0.01" required class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                    </div>
                    <div class="pt-4 border-t border-gray-200 flex flex-col sm:flex-row justify-end gap-3">
                        <button type="button" onclick="closecocUpdateModal(event, {{ $log->id }})" class="px-4 py-2 border border-gray-300 text-gray-700 rounded-md hover:bg-gray-50">Cancel</button>
                        <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">Update COC Log</button>
                    </div>
                </form>
            @else
                <div class="bg-gray-50 border border-gray-200 p-4 rounded-lg flex items-center justify-between">
                    <div>
                        <p class="text-xs text-gray-500">COC Earned</p>
                        <p class="font-medium">{{ $log->coc_earned }} hours</p>
                    </div>
                    <span class="text-sm text-gray-700">{{ ucfirst($log->status) }}</span>
                </div>
                <div class="pt-4 border-t border-gray-200 flex justify-end">
                    <button type="button" onclick="closecocUpdateModal(event, {{ $log->id }})" class="px-4 py-2 bg-gray-500 text-white rounded-md hover:bg-gray-600">Close</button>
                </div>
            @endif
        </div>
    </div>
</div>

<script>
    function opencocUpdateModal(id) {
        document.getElementById('cocUpdateModal-' + id).classList.remove('hidden');
        document.body.classList.add('overflow-hidden');
    }
    function closecocUpdateModal(event, id) {
        event.stopPropagation();
        document.getElementById('cocUpdateModal-' + id).classList.add('hidden');
        document.body.classList.remove('overflow-hidden');
    }
</script>
