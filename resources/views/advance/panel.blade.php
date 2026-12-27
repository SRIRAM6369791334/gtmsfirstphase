@php
    $advanceModel = \App\Services\ApplicationCollections::modules()[$advanceModule][0];
    $advanceOwner = is_object($advanceRecord) ? $advanceRecord : ($advanceRecord ? $advanceModel::find($advanceRecord) : null);
    $advanceId = $advanceOwner?->getKey();
    $advanceScope = $advanceModule === 'ec' ? 'ec_certificate' : $advanceModule;
    $advanceWrite = \App\Http\Middleware\DraftAccess::canResume($advanceScope);
    $advancePay = $paymentPanel ?? false;
    $advanceRows = $advanceId ? \App\Models\AdvanceInvoice::with('creator')->where('module',$advanceModule)
        ->where('application_id',$advanceId)->latest('id')->get(['id','invoice_no','invoice_date','grand_total','created_by']) : collect();
@endphp
@if($advancePay || $advanceId)
<div class="my-3 p-3 bg-white border rounded-3 text-start w-100" data-advance-panel>
    <div class="d-flex gap-2 flex-wrap align-items-end">
        @if($advancePay)
            <label class="small fw-semibold">Payment transaction date
                <input class="form-control mt-1" type="date" name="payment_transaction_date" max="{{ today()->toDateString() }}"
                    value="{{ old('payment_transaction_date',$advanceOwner?->payment_transaction_date ?: today()->toDateString()) }}">
                <span class="error-text payment_transaction_date_error text-danger">@error('payment_transaction_date'){{ $message }}@enderror</span>
            </label>
            @if($advanceWrite)
                @if(!$advanceOwner || \App\Http\Middleware\DraftAccess::isDraft($advanceScope,$advanceOwner))
                    <button type="button" class="btn btn-outline-primary" data-advance-save>Save draft payment</button>
                @endif
                <button type="button" class="btn btn-primary" data-advance-new>Create Advance Invoice</button>
            @endif
        @elseif($advanceOwner?->payment_transaction_date)
            <span class="small">Payment date · {{ $advanceOwner->payment_transaction_date }}</span>
        @endif
        <a target="_blank" rel="noopener" class="btn btn-outline-secondary" data-advance-history
           @if($advanceId) href="{{ route('advance.history',[$advanceModule,$advanceId]) }}" @endif>Advance Invoice History ({{ $advanceRows->count() }})</a>
    </div>
    @if($advancePay)
        <small class="d-block mt-2 text-muted" role="status">Save the payment first. Creating an advance invoice does not record a payment.</small>
    @endif
    @if($advanceRows->isNotEmpty())
        <details class="mt-2"><summary>View advance invoices</summary>
            @include('advance.rows',['rows'=>$advanceRows,'params'=>[$advanceModule,$advanceId],'canWrite'=>$advanceWrite,'manage'=>false])
        </details>
    @endif
</div>
@if($advancePay && $advanceWrite)
<script>
(() => {
    const panel = document.currentScript.previousElementSibling;
    const form = panel.closest('form');
    if (!form) return;
    const type = @json($advanceModule);
    const status = panel.querySelector('[role=status]');
    const save = panel.querySelector('[data-advance-save]');
    const create = panel.querySelector('[data-advance-new]');
    const date = panel.querySelector('[name="payment_transaction_date"]');
    let savedDate = date.value;
    const paid = () => Number(form.querySelector('[name="paid_amount"]')?.value || 0);
    let saved = Number(@json($advanceOwner?->paid_amount ?? 0));
    const id = () => form.querySelector('[name="mining_app_id"],[name="resume_id"]')?.value || @json($advanceId);
    const url = () => @json(url('advance/'.$advanceModule)) + '/' + id();
    const refresh = () => {
        create.disabled = paid() <= 0 || ['free','pending'].includes(form.querySelector('[name="payment_status"]:checked,select[name="payment_status"],input[type=hidden][name="payment_status"]')?.value);
        if (id()) panel.querySelector('[data-advance-history]').href = url();
    };
    form.addEventListener('input', refresh);
    form.addEventListener('change', () => setTimeout(refresh, 0));
    form.addEventListener('click', () => setTimeout(refresh, 0));
    window.addEventListener('load', refresh);
    create.onclick = () => {
        if (!id() || saved !== paid() || (save && savedDate !== date.value)) {
            status.textContent = 'Save the payment before creating an advance invoice.';
            return;
        }
        window.open(url() + '/create', '_blank', 'noopener');
    };
    if (save) save.onclick = async () => {
        save.disabled = true;
        const value = paid();
        status.textContent = 'Saving draft payment…';
        try {
            if (!date.value || !date.checkValidity()) throw Error('Choose today or an earlier payment date.');
            if (type === 'environment') await window.saveEnvironmentPayment();
            else if (type === 'mining') await window.saveMiningPayment();
            else {
                const response = await fetch(form.action, {method:'POST', body:new FormData(form), headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
                const data = await response.json().catch(() => ({}));
                if (!response.redirected && !data.status && !data.success && !data.errors) throw Error('Could not confirm the draft save. Please reload.');
                if (!response.ok || data.status === 0 || data.success === false) throw Error(Object.values(data.errors || {}).flat()[0] || data.message || 'Check the payment fields.');
            }
            savedDate = date.value;
            saved = value;
            refresh();
            status.textContent = 'Draft payment saved.';
        } catch (e) { status.textContent = e.message || 'Payment could not be saved.'; }
        finally { save.disabled = false; }
    };
})();
</script>
@endif
@endif
