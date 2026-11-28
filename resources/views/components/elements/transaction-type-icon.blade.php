<!-- TODO icon helper -->
@if('Withdrawal' === $type)
    <span class="bi bi-arrow-left" title="{{ trans('finsphere.Withdrawal') }}"></span>
@endif

@if('Deposit' === $type)
    <span class="bi bi-arrow-right" title="{{ trans('finsphere.Deposit') }}"></span>
@endif

@if('Transfer' === $type)
    <span class="bi bi-arrow-left-right" title="{{ trans('finsphere.Transfer') }}"></span>
@endif

@if('Reconciliation' === $type)
    <span class="bi bi-calculator" title="{{ trans('finsphere.reconciliation_transaction') }}"></span>
@endif
@if('Opening balance' === $type)
    <span class="bi bi-star" title="{{ trans('finsphere.Opening balance') }}"></span>
@endif
@if('Liability credit' === $type)
    <span class="bi bi-star" title="{{ trans('finsphere.Liability credit') }}"></span>
@endif
