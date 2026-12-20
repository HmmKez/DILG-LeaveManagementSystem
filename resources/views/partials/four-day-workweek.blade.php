<fieldset class="md:col-span-2 border border-gray-200 rounded-lg p-3 sm:p-4">
    <legend class="px-1 text-sm font-medium text-gray-700">Is LGU/Office implementing four-day workweek? <span class="text-red-500">*</span></legend>
    @php($workweek = (string) old('four_day_workweek', isset($leave) ? (int) $leave->four_day_workweek : 0))
    <div class="flex flex-wrap gap-5 mt-1">
        <label class="inline-flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
            <input type="radio" name="four_day_workweek" value="1" @checked($workweek === '1') required
                   class="border-gray-300 text-blue-600 focus:ring-blue-500">
            Yes
        </label>
        <label class="inline-flex items-center gap-2 text-sm text-gray-700 cursor-pointer">
            <input type="radio" name="four_day_workweek" value="0" @checked($workweek === '0') required
                   class="border-gray-300 text-blue-600 focus:ring-blue-500">
            No
        </label>
    </div>
    <p id="leave-credit-deduction" class="mt-2 text-sm text-gray-600" aria-live="polite">Leave credit deduction: 1 per day applied.</p>
    @error('four_day_workweek')
        <p class="text-sm text-red-500 mt-1">{{ $message }}</p>
    @enderror
</fieldset>

<script>
    (() => {
        const form = document.getElementById('leave-credit-deduction').closest('form');
        const output = document.getElementById('leave-credit-deduction');
        const start = form.elements.start_date;
        const end = form.elements.end_date;
        const type = form.elements.leave_type;
        const days = form.elements.days_applied;
        const radios = form.querySelectorAll('input[name="four_day_workweek"]');
        let estimate = null;
        let sequence = 0;

        function showDeduction() {
            const fourDay = form.querySelector('input[name="four_day_workweek"]:checked')?.value === '1';
            const rate = fourDay ? '1.25' : '1';
            if (!estimate || !estimate.days_applied) {
                output.textContent = 'Leave credit deduction: ' + rate + ' per day applied.';
                return;
            }

            const credits = fourDay ? estimate.four_day_deduction : estimate.standard_deduction;
            output.textContent = 'Leave credit deduction: ' + Number(credits).toLocaleString('en', {
                maximumFractionDigits: 3,
            }) + ' day(s)';
        }

        window.refreshLeaveDays = async function () {
            const requestId = ++sequence;
            estimate = null;

            if (!start.value || !end.value || !type.value || end.value < start.value) {
                days.value = '0';
                showDeduction();
                return false;
            }

            output.textContent = 'Calculating leave credit deduction...';
            const parameters = new URLSearchParams({
                start_date: start.value,
                end_date: end.value,
                leave_type: type.value,
            });

            try {
                const response = await fetch(@json(route('leave.estimate_days')) + '?' + parameters, {
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) throw new Error('Estimate unavailable');
                const result = await response.json();

                if (requestId !== sequence) return false;
                estimate = result;
                days.value = result.days_applied;
                showDeduction();
                return true;
            } catch (error) {
                if (requestId !== sequence) return false;
                days.value = '';
                output.textContent = 'Unable to calculate the preview. Credits will be calculated when the request is submitted.';
                return false;
            }
        };

        radios.forEach(radio => radio.addEventListener('change', showDeduction));
        showDeduction();

        @if (isset($leave))
            function syncEditDates() {
                const oneDay = document.getElementById('one_day_leave');
                if (oneDay?.checked) {
                    end.value = start.value;
                    end.readOnly = true;
                } else {
                    end.readOnly = false;
                }
                refreshLeaveDays();
            }

            window.toggleEndDate = syncEditDates;
            start.addEventListener('change', syncEditDates);
            end.addEventListener('change', syncEditDates);
            type.addEventListener('change', syncEditDates);
            document.addEventListener('DOMContentLoaded', syncEditDates);
        @endif
    })();
</script>
