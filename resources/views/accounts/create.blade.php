@extends('layout.v3.session')
@section('content')
    <!-- set location data high up -->
     <script nonce="{{ $JS_NONCE }}">
        var locations = {!! json_encode($locations) !!};
        var mapboxToken = "{{ config('finsphere.mapbox_api_key') }}";
    </script>

    <form action="{{ route('accounts.store') }}" method="post" id="store" class="form-horizontal"
          enctype="multipart/form-data" x-data="create">
        <input type="hidden" name="_token" value="{{ csrf_token() }}"/>
        <input type="hidden" name="objectType" value="{{ $objectType }}"/>
        <input type="hidden" name="active" value="1"/>
        <input type="hidden" name="_from" value="{{ $from }}" />

        <div class="row">
            <div class="col-lg-6 col-md-6 col-sm-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.mandatoryFields') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::text('name') !!}
                        @if('asset' === $objectType || 'liabilities' === $objectType)
                            {!! CurrencyForm::currencyList('currency_id', null, ['helpText' => __('finsphere.account_default_currency')]) !!}
                        @endif
                        @if('liabilities' === $objectType)
                            {!! ExpandedForm::select('liability_type_id', $liabilityTypes)  !!}
                            {!! ExpandedForm::amountNoCurrency('opening_balance', null, ['label' => __('finsphere.debt_start_amount')]) !!}
                            {!! ExpandedForm::select('liability_direction', $liabilityDirections) !!}
                            {!! ExpandedForm::date('opening_balance_date', null, ['label' => __('finsphere.debt_start_date')]) !!}
                            {!! ExpandedForm::percentage('interest') !!}
                            {!! ExpandedForm::select('interest_period', $interestPeriods, null, ['helpText' => __('finsphere.interest_period_help')]) !!}
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-lg-6 col-md-6 col-sm-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.optionalFields') }}</h3>
                    </div>
                    <div class="card-body">

                        {!! ExpandedForm::text('iban')  !!}
                        {!! ExpandedForm::text('BIC', null, ['maxlength' => 11])  !!}
                        {!! ExpandedForm::text('account_number') !!}

                        @if('asset' === $objectType)

                            {!! ExpandedForm::amountNoCurrency('opening_balance') !!}
                            {!! ExpandedForm::date('opening_balance_date') !!}
                            {!! ExpandedForm::select('account_role', $roles,null,['helpText' => __('finsphere.asset_account_role_help')]) !!}
                            {!! ExpandedForm::amountNoCurrency('virtual_balance') !!}
                        @endif
                        @if($showNetWorth)
                            {!! ExpandedForm::checkbox('include_net_worth', 1) !!}
                        @endif
                        {!! ExpandedForm::textarea('notes',null,['helpText' => trans('finsphere.field_supports_markdown')]) !!}
                        {!! ExpandedForm::file('attachments[]', ['multiple' => 'multiple','helpText' => trans('finsphere.upload_max_file_size', ['size' => $uploadSize ?? $filesize])]) !!}
                        {!! ExpandedForm::objectGroup() !!}
                    </div>
                </div>
            </div>
        </div>
        <div class="row">
            <div class="col-lg-6 col-md-6 col-sm-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.options') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::optionsList('create','account') !!}
                    </div>
                    <div class="card-footer text-end">
                        <button type="submit" class="btn btn-success">
                            {{ __('finsphere.store_new_' . $objectType . '_account') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </form>
@endsection
@section('scripts')
    @vite(['js/pages/accounts/create.js'])
    {{-- auto complete for object groups --}}
    <script src="v1/js/lib/bootstrap-simple-autocomplete.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
    <script src="v1/js/fs/object-groups/ac.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
@endsection
@section('styles')
@endsection
