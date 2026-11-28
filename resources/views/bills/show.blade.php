@extends('layout.v3.session')
@section('content')
    <div class="row">
        <div class="col-lg-6 col-sm-12 col-md-12">
            <div class="card mb-2" id="billInfo">
                <div class="card-header">
                    <div class="row">
                        <div class="col">
                            <h3 class="card-title">{{ $object['data']['name'] }}</h3>
                        </div>
                        <div class="col text-end">
                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" id="card_header_menu" data-bs-toggle="dropdown" aria-expanded="false">
                                    <span class="bi bi-list"></span></button>
                            <ul class="dropdown-menu" aria-labelledby="card_header_menu">
                                        <li><a class="dropdown-item" href="{{ route('subscriptions.edit', $object['data']['id']) }}?_from={{ urlencode($FS_FROM) }}"><span class="bi bi-pencil"></span> {{ __('finsphere.edit') }}</a></li>
                                        <li><a class="dropdown-item" href="{{ route('subscriptions.delete', $object['data']['id']) }}?_from={{ urlencode($FS_FROM) }}"><span class="bi bi-trash"></span> {{ __('finsphere.delete') }}</a></li>
                                    </ul>
                        </div>
                    </div>
                </div>
                <div class="card-body p-0">
                    <table class="table table-valign-middle table-striped table-sm">
                        <tr>
                            <td colspan="2">
                                @php
                                    $lowAmount  = format_amount_by_currency($object['data']['currency'],$object['data']['amount_min']);
                                    $highAmount = format_amount_by_currency($object['data']['currency'],$object['data']['amount_max']);
                                @endphp
                                @if(null !== $object['data']['pc_amount_min']))
                                    @php
                                        $lowAmount = $lowAmount . ' (' . format_amount_by_code($object['data']['pc_amount_min'], $primaryCurrency->code) . ')';
                                    @endphp
                                @endif
                                @if(null !== $object['data']['pc_amount_max']))
                                    @php
                                        $highAmount = $highAmount . ' (' . format_amount_by_code($object['data']['pc_amount_max'], $primaryCurrency->code) . ')';
                                    @endphp
                                @endif
                                {!! trans('finsphere.match_between_amounts', ['low' => $lowAmount, 'high' => $highAmount]) !!}
                                {{ __('finsphere.repeats') }}
                                {{ trans('finsphere.repeat_freq_'  . $object['data']['repeat_freq']) }}.
                            </td>
                        </tr>

                        <tr>
                            <td class="half">{{ __('finsphere.bill_is_active') }}</td>
                            <td>
                                @if($object['data']['active'])
                                    <span class="bi bi-check" title="{{ __('finsphere.active') }}"></span> {{ __('finsphere.yes') }}
                                @else
                                    <span class="bi bi-x" title="{{ __('finsphere.inactive') }}"></span> {{ __('finsphere.no') }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td>{{ __('finsphere.next_expected_match') }}</td>
                            <td>

                                @if(count($object['data']['pay_dates']) > 0)
                                    {{ carbonize($object['data']['pay_dates'][0])->isoFormat($monthAndDayFormat) }}
                                @else
                                    {{ __('finsphere.unknown') }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td>{{ trans('finsphere.average_bill_amount_year', ['year' => $year]) }}</td>
                            <td>
                                @foreach($yearAverage as $avg)
                                    {!! format_amount_by_symbol($avg['avg'], $avg['currency_symbol'], $avg['currency_decimal_places'], true) !!}
                                @if($convertToPrimary && 0 !== $avg['pc_avg'])
                                    ({!! format_amount_by_symbol($avg['pc_avg'], $primaryCurrency->symbol, $primaryCurrency->decimal_places, true)  !!})
                                @endif
                                <br>
                                @endforeach
                            </td>
                        </tr>
                        <tr>
                            <td>{{ __('finsphere.average_bill_amount_overall') }}</td>
                            <td>
                                @foreach($overallAverage as $avg)
                                    {!! format_amount_by_symbol($avg['avg'], $avg['currency_symbol'], $avg['currency_decimal_places'], true) !!}
                                    @if($convertToPrimary && 0 !== $avg['pc_avg'])
                                        ({!! format_amount_by_symbol($avg['pc_avg'], $primaryCurrency->symbol, $primaryCurrency->decimal_places, true) !!})
                                    @endif
                                    <br>
                                @endforeach
                            </td>
                        </tr>
                    </table>
                </div>
                <div class="card-footer">
                    <div class="btn-group">
                        <a class="btn btn-outline-secondary" href="{{ route('subscriptions.edit', [$object['data']['id']]) }}?_from={{ urlencode($FS_FROM) }}">{{ __('finsphere.edit') }}</a>
                        <a class="btn btn-danger" href="{{ route('subscriptions.delete', [$object['data']['id']]) }}?_from={{ urlencode($FS_FROM) }}">{{ __('finsphere.delete') }}</a>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-6 col-sm-12 col-md-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.bill_related_rules') }}</h3>
                </div>
                <div class="card-body">
                    @if($rules->count() > 0)
                        <ul>
                            @foreach($rules as $rule)
                                <li><a href="{{ route('rules.edit', [$rule->id]) }}?_from={{ urlencode($FS_FROM) }}">{{ $rule->title }}</a>
                                    @if(!$rule->active)({{ strtolower(__('finsphere.list_inactive_rule')) }})@endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <div class="card-footer">
                    <form action="{{ route('subscriptions.rescan',$object['data']['id']) }}" method="post">
                        <input type="hidden" name="_token" value="{{ csrf_token() }}"/>
                        <p>
                            <input type="submit" name="submit" value="{{ __('finsphere.rescan_old') }}" class="btn btn-outline-secondary"/>
                        </p>
                    </form>

                    <p><small class="text-muted">
                            {{ __('finsphere.running_again_loss') }}
                        </small>

                    </p>
                </div>
            </div>
            @if($object['data']['notes'])
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.notes') }}</h3>
                    </div>
                    <div class="card-body">
                        {!! parse_markdown($object['data']['notes'] ?? '') !!}
                    </div>
                </div>
            @endif

            @if($attachments->count() > 0)
                <div class="card mb-2">
                    <div class="card-header">
                        <h3 class="card-title">{{ __('finsphere.attachments') }}</h3>
                    </div>
                    <div class="card-body p-0">
                        <x-lists.attachments :attachments="$attachments" />
                    </div>
                </div>
            @endif
        </div>
    </div>

    <div class="row">
        <div class="col-lg-12 col-sm-12 col-md-12">
            <div class="card mb-2" id="billChart">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.chart') }}</h3>
                </div>
                <div class="card-body">
                    <canvas id="bill-overview" class="wide-chart" height="400" width="100%"></canvas>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-12 col-sm-12 col-md-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.connected_journals') }}</h3>
                </div>
                <div class="card-body">
                    <x-lists.groups-large :groups="$groups" :show-category="true" :show-budget="true" />
                </div>
            </div>
        </div>
    </div>

@endsection

@section('scripts')
    @vite(['js/pages/generic.js'])
     <script nonce="{{ $JS_NONCE }}">
        var billCurrencySymbol = "{{ $convertToPrimary ? $primaryCurrency->symbol : $object['data']['currency']['symbol'] }}";
        var billUrl = '{{ route('chart.bill.single', [$object['data']['id']]) }}';
    </script>
     <script src="v1/js/lib/Chart.bundle.min.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
     <script src="v1/js/fs/charts.defaults.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
     <script src="v1/js/fs/charts.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
     <script src="v1/js/fs/bills/show.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
    {{-- required for groups.twig --}}
     <script src="v1/js/fs/list/groups.js?v={{ $FS_BUILD_TIME }}" nonce="{{ $JS_NONCE }}"></script>
@endsection
