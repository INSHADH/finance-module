@extends('layout.v3.session')
@section('content')
    <form method="POST" action="{{ route('piggy-banks.store') }}" accept-charset="UTF-8" class="form-horizontal" id="store" enctype="multipart/form-data">
        <input name="_token" type="hidden" value="{{ csrf_token() }}">
        <div class="row">
            <div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.mandatoryFields') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::text('name') !!}
                        {!! ExpandedForm::amountNoCurrency('target_amount') !!}
                        {!! CurrencyForm::currencyList('transaction_currency_id', $preFilled['transaction_currency_id'], ['helpText' => __('finsphere.piggy_default_currency')]) !!}
                        {!! AccountForm::assetLiabilityMultiAccountList('accounts', $preFilled['accounts'] ?? [], ['label' => __('finsphere.saveOnAccounts'), 'helpText' => __('finsphere.piggy_account_currency_match')]) !!}

                    </div>
                </div>
            </div>
            <div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.optionalFields') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::date('target_date') !!}
                        {!! ExpandedForm::textarea('notes', null, ['helpText' => trans('finsphere.field_supports_markdown')]) !!}
                        {!! ExpandedForm::file('attachments[]', ['multiple' => 'multiple','helpText' => trans('finsphere.upload_max_file_size', ['size' => print_nice_filesize($uploadSize)])]) !!}
                        {!! ExpandedForm::objectGroup() !!}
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
                        {!! ExpandedForm::optionsList('create','piggy bank') !!}
                    </div>
                    <div class="card-footer text-end">
                        <button type="submit" class="btn btn-success">
                            {{ __('finsphere.store_piggy_bank') }}
                        </button>
                    </div>
                </div>

            </div>
        </div>
    </form>
@endsection

@section('scripts')
    @vite(['js/pages/generic-nodates.js'])
     <script src="v1/js/lib/bootstrap-simple-autocomplete.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
     <script src="v1/js/fs/object-groups/ac.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
@endsection

@section('styles')
@endsection
