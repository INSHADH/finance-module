@extends('layout.v3.session')
@section('content')
    <div class="row">
        <div class="col-xl-9 col-lg-12 col-md-12 col-sm-12 col-xs-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.reconcile_range') }}</h3>
                </div>
                <div class="card-body p-0">
                    <table class="table table-hover">
                        <thead>
                        <tr>
                            <th colspan="2" class="half">{{ __('finsphere.start_balance') }}</th>
                            <th colspan="2">{{ __('finsphere.end_balance') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        <tr>
                            <td class="quarter">
                                {{ __('finsphere.date') }}
                            </td>
                            <td class="quarter">
                                {{ __('finsphere.balance') }}
                            </td>
                            <td class="quarter">
                                {{ __('finsphere.date') }}
                            </td>
                            <td class="quarter">
                                {{ __('finsphere.balance') }}
                            </td>
                        </tr>
                        <tr>
                            <td>
                                <div class="input-group">
                                    <span class="input-group-text">
                                        <span class="bi bi-calendar"></span>
                                    </span>
                                    <input type="date" value="{{ $start->format('Y-m-d') }}" name="start_date" class="form-control" spellcheck="false">
                                </div>
                            </td>
                            <td>
                                <div class="input-group">
                                    <span class="input-group-text non-selectable-currency-symbol">{{ $currency->symbol }}</span>
                                    <input type="number" value="{{ $startBalance }}" name="start_balance" class="form-control" spellcheck="false">
                                </div>
                            </td>
                            <td>
                                <div class="input-group">
                                    <span class="input-group-text">
                                        <span class="bi bi-calendar"></span>
                                    </span>
                                    <input type="date" value="{{ $end->format('Y-m-d') }}" name="end_date" class="form-control" spellcheck="false">
                                </div>
                            </td>
                            <td>
                                <div class="input-group">
                                    <span class="input-group-text non-selectable-currency-symbol">{{ $currency->symbol }}</span>
                                    <input type="number" value="{{ $endBalance }}" name="end_balance" class="form-control" spellcheck="false">
                                </div>
                            </td>
                        </tr>
                        </tbody>
                        <tfoot>
                        <tr>
                            <td colspan="3">
                                <div class="update_balance_instruction">
                                    {{ __('finsphere.update_balance_dates_instruction') }}
                                </div>
                                <div class="select_transactions_instruction d-none">
                                    {{ __('finsphere.select_transactions_instruction') }}
                                </div>
                                <div class="date_change_warning text-danger d-none">
                                    {{ __('finsphere.date_change_instruction') }}
                                </div>
                            </td>
                            <td>
                                <a href="#" class="btn btn-outline-secondary start_reconcile">{{ __('finsphere.start_reconcile') }}</a>
                                <a href="#" class="btn btn-outline-secondary change_date_button d-none">{{ __('finsphere.update_selection') }}</a>
                            </td>
                        </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-lg-12 col-md-12 col-sm-12 col-xs-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.reconcile_options') }}</h3>
                </div>
                <div class="card-body">
                    <p class="lead" id="difference"></p>

                    <div class="btn-group">
                        <button class="btn btn-outline-secondary store_reconcile" disabled><span class="bi bi-check"></span> {{ __('finsphere.store_reconcile') }}</button>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <div class="row">
        <div class="col-lg-12 col-md-12 col-sm-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.transactions') }}</h3>
                </div>
                <div class="card-body">
                    <div id="transactions_holder">
                        <p class="text-center lead">{{ __('finsphere.select_range_and_balance') }}</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('scripts')
    @vite(['js/pages/generic.js'])

     <script nonce="{{ $JS_NONCE }}">
        currencySymbol = "{{ $currency->symbol }}";
        var accountID = {{ $account->id }};
        var startBalance = {{ $startBalance }};
        var endBalance = {{ $endBalance }};
        var transactionsUrl = '{{ $transactionsUrl }}?_from={{ urlencode($FS_FROM) }}';
        var overviewUrl = '{{ $overviewUrl }}';
        var indexUrl = '{{ $indexUrl }}';
        var selectRangeAndBalance = '{{ __('finsphere.select_range_and_balance') }}';
    </script>
    <script src="v1/js/fs/accounts/reconcile.js?v={{ $FS_BUILD_TIME }}" type="text/javascript" nonce="{{ $JS_NONCE }}"></script>
@endsection
