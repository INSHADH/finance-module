@extends('layout.v3.session')
@section('content')
    <div class="row">
        <div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.user_information') }}</h3>
                </div>
                <div class="card-body p-0">
                    <table class="table table-sm table-bordered table-responsive">
                        <tbody>
                        <tr>
                            <td>{{ trans('list.id') }}</td>
                            <td>#{{ $user->id }}</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.email') }}</td>
                            <td><a href="mailto:{{ $user->email }}">{{ $user->email }}</a></td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.created_at') }}</td>
                            <td>
                                {{ $user->created_at->isoFormat($monthAndDayFormat) }}
                                {{ $user->created_at->format('H:i') }}</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.is_admin') }}</td>
                            <td>
                                @if($information['is_admin'])
                                    <small class="text-success"><span class="bi bi-check"></span></small> {{ __('finsphere.yes') }}
                                @else
                                    <small class="text-danger"><span class="bi bi-x"></span></small> {{ __('finsphere.no') }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.has_two_factor') }}</td>
                            <td>
                                @if($information['has_2fa'])
                                    <small class="text-success"><span class="bi bi-check"></span></small> {{ __('finsphere.yes') }}
                                @else
                                    <small class="text-danger"><span class="bi bi-x"></span></small> {{ __('finsphere.no') }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.is_blocked') }}</td>
                            <td>
                                @if($information['blocked'])
                                    <small class="text-danger"><span class="bi bi-check" title="{{ __('finsphere.yes') }}"></span></small> {{ __('finsphere.yes') }}:
                                @if('' === $information['blocked_code'])
                                        <em>~</em>
                                    @else
                                        {{ $information['blocked_code'] }}
                                    @endif

                                @else
                                    <small class="text-success"><span class="bi bi-x" title="{{ __('finsphere.no') }}"></span></small> {{ __('finsphere.no') }}
                                @endif
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.user_data_information') }}</h3>
                </div>
                <div class="card-body p-0">
                    <table class="table table-sm table-bordered table-responsive">
                        <tr>
                            <td>{{ trans('list.accounts_count') }}</td>
                            <td>{{ $information['accounts'] }}</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.journals_count') }}</td>
                            <td>{{ $information['journals'] }} ({{ $information['transactions'] }} {{ trans('finsphere.transactions') }})</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.attachments_count') }}</td>
                            <td>{{ $information['attachments'] }} ({{ trans('finsphere.total_size') }}: {{ print_nice_filesize($information['attachments_size']) }})</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.bills_count') }}</td>
                            <td>{{ $information['bills'] }}</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.categories_count') }}</td>
                            <td>{{ $information['categories'] }}</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.budget_count') }}</td>
                            <td>{{ trans_choice('finsphere.budget_or_budgets', $information['budgets'] ) }},
                                {{ trans_choice('finsphere.budgets_with_limits', $information['budgets_with_limits'] ) }}</td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.rule_and_groups_count') }}</td>
                            <td>
                                {{ trans('finsphere.nr_of_rules_in_total_groups', ['count_rules' => $information['rules'], 'count_groups' => $information['rule_groups']]) }}
                            </td>
                        </tr>
                        <tr>
                            <td>{{ trans('list.tags_count') }}</td>
                            <td>{{ trans_choice('finsphere.tag_or_tags', $information['tags']) }}</td>
                        </tr>

                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
@section('scripts')
    @vite(['js/pages/generic.js'])
@endsection
