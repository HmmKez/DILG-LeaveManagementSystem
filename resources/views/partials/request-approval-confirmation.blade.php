<dialog id="request-approval-confirmation"
    class="w-[calc(100%-2rem)] max-w-md m-auto rounded-xl border-0 p-0 shadow-2xl backdrop:bg-black/50"
    aria-labelledby="request-approval-title" aria-describedby="request-approval-description">
    <div class="p-6">
        <h2 id="request-approval-title" class="text-lg font-bold text-gray-900">
            {{ $forwardToHr ? 'Confirm submission to HR?' : 'Confirm request approval?' }}
        </h2>
        <p id="request-approval-description" class="mt-2 text-sm text-gray-600">
            @if ($forwardToHr)
                Your review of this {{ $requestType }} request will be submitted to HR for final approval.
            @else
                This {{ $requestType }} request will receive final approval.
            @endif
        </p>
        <p data-approval-date-summary class="hidden mt-3 rounded-lg bg-blue-50 px-3 py-2 text-sm font-medium text-blue-800"></p>
        <div class="mt-6 flex flex-wrap justify-end gap-2">
            <button type="button" data-approval-cancel autofocus
                class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                Go Back
            </button>
            <button type="button" data-approval-confirm
                class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                {{ $forwardToHr ? 'Confirm & Proceed to HR' : 'Confirm Approval' }}
            </button>
        </div>
    </div>
</dialog>

<script>
    (() => {
        const dialog = document.getElementById('request-approval-confirmation');
        const summary = dialog.querySelector('[data-approval-date-summary]');
        let pendingSubmitter = null;
        let confirmedSubmitter = null;

        document.addEventListener('submit', event => {
            const submitter = event.submitter;
            if (!submitter?.hasAttribute('data-approval-confirmation')) {
                return;
            }
            if (submitter === confirmedSubmitter) {
                return;
            }

            event.preventDefault();
            pendingSubmitter = submitter;

            const dates = event.target.querySelectorAll('[data-date-checkbox]');
            summary.classList.toggle('hidden', dates.length === 0);
            if (dates.length) {
                const approved = Array.from(dates).filter(date => date.checked).length;
                summary.textContent = approved + ' of ' + dates.length + ' dates approved · ' +
                    (dates.length - approved) + ' disapproved';
            }
            dialog.showModal();
        });

        dialog.querySelector('[data-approval-cancel]').addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => {
            pendingSubmitter = null;
        });
        dialog.querySelector('[data-approval-confirm]').addEventListener('click', () => {
            const submitter = pendingSubmitter;
            if (!submitter) {
                return;
            }
            pendingSubmitter = null;
            dialog.close();
            confirmedSubmitter = submitter;
            try {
                submitter.form.requestSubmit(submitter);
            } finally {
                confirmedSubmitter = null;
            }
        });
    })();
</script>
