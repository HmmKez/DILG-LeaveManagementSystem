<div id="cocCreateLogsModal" class="{{ $errors->createCocActivity->any() ? '' : 'hidden' }} fixed inset-0 bg-gray-900/70 z-[9999] flex items-center justify-center p-4" onclick="closecocCreateLogsModal(event)">
    <div class="w-full max-w-2xl bg-white shadow-2xl rounded-xl overflow-hidden" onclick="event.stopPropagation()">
        <div class="bg-gradient-to-r from-blue-600 to-blue-500 px-6 py-4 flex items-center justify-between">
            <h3 class="text-xl font-bold text-white">Create new activity for COC</h3>
            <button type="button" onclick="closecocCreateLogsModal(event)" class="text-white/80 hover:text-white" aria-label="Close">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <form action="{{ route('coc-activities.store') }}" method="POST" enctype="multipart/form-data" id="cocActivityForm" class="p-6 max-h-[75vh] overflow-y-auto space-y-5">
            @csrf

            @if ($errors->createCocActivity->any())
                <ul class="list-disc pl-5 text-sm text-red-600">
                    @foreach ($errors->createCocActivity->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            <div class="bg-blue-50 p-4 rounded-lg border border-blue-100 space-y-4">
                <h4 class="text-sm font-medium text-blue-800">Activity Information</h4>
                <div>
                    <label for="activity_name" class="block text-sm font-medium text-gray-700 mb-1">Activity Name*</label>
                    <input id="activity_name" type="text" name="activity_name" value="{{ old('activity_name') }}" maxlength="255" required
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                </div>
                <div>
                    <label for="activity_date" class="block text-sm font-medium text-gray-700 mb-1">Activity Date*</label>
                    <input id="activity_date" type="date" name="activity_date" value="{{ old('activity_date') }}" required
                           class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">
                </div>
            </div>

            <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
                <label for="issuance" class="block text-sm font-medium text-gray-700 mb-2">Issuance Details*</label>
                <textarea id="issuance" name="issuance" rows="3" maxlength="255" required
                          class="w-full px-3 py-2 border border-gray-300 rounded-md focus:ring-blue-500 focus:border-blue-500">{{ old('issuance') }}</textarea>
            </div>

            <div class="bg-gray-50 p-4 rounded-lg border border-gray-200">
                <label for="attachments" class="block text-sm font-medium text-gray-700 mb-2">Attachments (optional)</label>
                <input id="attachments" type="file" name="attachments[]" multiple accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx"
                       class="block w-full text-sm text-gray-700 border border-gray-300 bg-white rounded-md p-2">
                <p class="text-xs text-gray-500 mt-2">PDF, images, Word or Excel files, up to 10 MB per file.</p>
            </div>

            <div class="pt-4 border-t border-gray-200 flex flex-col sm:flex-row justify-end gap-3">
                <button type="button" onclick="closecocCreateLogsModal(event)" class="px-4 py-2 border border-gray-300 text-gray-700 rounded-md hover:bg-gray-50">Cancel</button>
                <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">Create Activity</button>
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
</script>
