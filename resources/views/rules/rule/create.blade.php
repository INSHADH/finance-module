@extends('layout.v3.session')
@section('content')

    <form method="POST" action="{{ route('rules.store') }}" accept-charset="UTF-8" class="form-horizontal" id="store">
        <input name="_token" type="hidden" value="{{ csrf_token() }}">
        <input type="hidden" name="rule_group_id" value="{{ $ruleGroup?->id }}"/>
        <input type="hidden" name="return_to_bill" value="@if($returnToBill??false)true @else false @endif"/>
        <input type="hidden" name="bill_id" value="@if(null !== ($bill??null)){{ $bill->id }} @else 0 @endif"/>

        <input type="hidden" name="active" value="1"/>
        @if(null !== ($bill??null))
            <div class="row">
                <div class="col-lg-12 col-md-12 col-sm-12">
                    <div class="card mb-2" id="mandatory">
                        <div class="card-header">
                            <h3 class="card-title">{{ trans('finsphere.create_rule_for_bill', ['name' => $bill->name]) }}</h3>
                        </div>
                        <div class="card-body">
                            <p class="text-info">
                                {{ trans('finsphere.create_rule_for_bill_txt', ['name' => $bill->name]) }}
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        @endif
        <div class="row">
            <div class="col-lg-6 col-md-6 col-sm-12">
                <div class="card mb-2" id="mandatory">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.mandatoryFields') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::text('title') !!}
                        {!! ExpandedForm::select('trigger', all_journal_triggers()) !!}
                        {!! RuleForm::ruleGroupList('rule_group_id', $ruleGroup?->id) !!}
                        {!! ExpandedForm::checkbox('stop_processing',1, null, ['helpText' => trans('finsphere.rule_help_stop_processing')]) !!}
                        {!! ExpandedForm::checkbox('strict',1, null,['helpText' => trans('finsphere.rule_help_strict')]) !!}
                    </div>
                </div>
            </div>
            <div class="col-lg-6 col-md-6 col-sm-12">

                {{-- optional fields --}}
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.optionalFields') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! ExpandedForm::textarea('description', null, ['helpText' => trans('finsphere.field_supports_markdown')]) !!}
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-lg-12 col-md-12 col-sm-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.rule_triggers') }}</h3>
                    </div>
                    <div class="card-body rule-trigger-box p-0">
                        <table class="table table-sm table-bordered table-striped">
                            <thead>
                            <tr>
                                <th colspan="2">{{ __('finsphere.trigger') }}</th>
                                <th>{{ __('finsphere.is_not_rule_trigger') }}</th>
                                <th>{{ __('finsphere.trigger_value') }}</th>
                                <th>{{ __('finsphere.stop_processing_other_triggers') }}</th>
                            </tr>
                            </thead>
                            <tbody class="rule-trigger-tbody">
                            @foreach($oldTriggers as $trigger)
                                {!! $trigger !!}
                            @endforeach
                            </tbody>

                        </table>
                        <p>
                            <br/>
                            <button type="button" class="btn btn-outline-secondary add_rule_trigger">{{ __('finsphere.add_rule_trigger') }}</button>
                            <a href="#testTriggerModal" data-bs-toggle="modal" data-bs-target="#testTriggerModal" class="btn btn-outline-secondary test_rule_triggers"><em class="bi bi-flask"></em> <span>{{ __('finsphere.test_rule_triggers') }}</span></a>
                        </p>
                    </div>
                </div>
            </div>
        </div>

        @include('rules.partials.test-trigger-modal')

        <div class="row">
            <div class="col-lg-12 col-md-12 col-sm-12">
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.rule_actions') }}</h3>
                    </div>
                    <div class="card-body rule-action-box">
                        <table class="table table-sm table-bordered table-striped">
                            <thead>
                            <tr>
                                <th colspan="2">{{ __('finsphere.action') }}</th>
                                <th>{{ __('finsphere.action_value') }}</th>
                                <th>{{ __('finsphere.stop_executing_other_actions') }}</th>
                            </tr>
                            </thead>
                            <tbody class="rule-action-tbody">
                            @foreach($oldActions as $action)
                                {!! $action !!}
                            @endforeach
                            </tbody>

                        </table>
                        <p>
                            <br/>
                            <a href="#" class="btn btn-outline-secondary add_rule_action">{{ __('finsphere.add_rule_action') }}</a>
                        </p>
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
                        {!! ExpandedForm::checkbox('run_after_form',1,null, ['helpText' => trans('finsphere.rule_run_after_creation')]) !!}
                        {!! ExpandedForm::optionsList('create','rule') !!}
                    </div>
                    <div class="card-footer text-end">
                        <button type="submit" class="btn btn-success">{{ __('finsphere.store_new_rule') }}</button>
                    </div>
                </div>

            </div>

        </div>
    </form>

@endsection
@section('scripts')
    @vite(['js/pages/generic-nodates.js'])
    {{-- new auto complete --}}
     <script src="v1/js/lib/bootstrap-simple-autocomplete.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
     <script nonce="{{ $JS_NONCE }}">
        var triggerCount = {{ $triggerCount }};
        var actionCount = {{ $actionCount }};
        var testRuleTriggersText = '{{ __('finsphere.test_rule_triggers') }}';
    </script>
     <script src="v1/js/fs/rules/create-edit.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>

@endsection
@section('styles')
@endsection
