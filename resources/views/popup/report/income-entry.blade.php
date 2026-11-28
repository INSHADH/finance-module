<div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
        <div class="modal-header">
            <h5 class="modal-title"
                id="incomeEntryTitle">{{ trans('finsphere.income_entry', ['name' => $account->name, 'start' => $start->isoFormat($monthAndDayFormat), 'end' => $end->isoFormat($monthAndDayFormat)]) }}</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('finsphere.close') }}"></button>
        </div>
        <div class="modal-body">
            @php
                $hideSource = true;
                $hideBudget = true;
                $accountPerspective = $account;
                $inverseAmount = true;
            @endphp
            @include('popup.list.journals')
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">{{ __('finsphere.close') }}</button>
        </div>
    </div>
</div>
