@extends('layout.v3.session')
@section('content')
    <form method="POST" action="{{ route('budgets.store') }}" accept-charset="UTF-8" class="form-horizontal" id="store" enctype="multipart/form-data">
        <input name="_token" type="hidden" value="{{ csrf_token() }}">
        <input name="active" type="hidden" value="1">

        <div class="row">
            <div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.mandatoryFields') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::text('name') !!}
                    </div>
                </div>
            </div>
            <div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
                {{-- panel for auto-budget --}}
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.optionalFields') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::select('auto_budget_type', $autoBudgetTypes,null, ['helpText' => trans('finsphere.auto_budget_help')]) !!}
                        {!! CurrencyForm::currencyList('auto_budget_currency_id') !!}
                        {!! ExpandedForm::amountNoCurrency('auto_budget_amount') !!}
                        {!! ExpandedForm::select('auto_budget_period', $autoBudgetPeriods, null) !!}
                        {!! ExpandedForm::file('attachments[]', ['multiple' => 'multiple','helpText' => trans('finsphere.upload_max_file_size', ['size' => print_nice_filesize($uploadSize)])]) !!}
                    </div>
                </div>
            </div>
        </div>
        <div class="row">
            <div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
                {{-- panel for options --}}
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.options') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::optionsList('create','budget') !!}
                    </div>
                    <div class="card-footer text-end">
                        <button type="submit" class="btn btn-success">{{ __('finsphere.store_new_budget') }}</button>
                    </div>
                </div>
            </div>

        </div>
    </form>


@endsection
@section('scripts')
    @vite(['js/pages/generic-nodates.js'])
     <script src="v1/js/fs/budgets/create.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
@endsection
