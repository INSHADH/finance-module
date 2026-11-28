<table class="table table-valign-middle table-sm table-hover sortable">
    <thead>
    <tr>
        <th data-defaultsort="disabled">{{ __('finsphere.description') }}</th>
        <th data-defaultsign="month">{{ __('finsphere.date') }}</th>
        <th data-defaultsign="az">{{ __('finsphere.source_account') }}</th>
        <th data-defaultsign="az">{{ __('finsphere.destination_account') }}</th>
        <th data-defaultsign="_19" class="text-end">{{ __('finsphere.amount') }}</th>
    </tr>
    </thead>
    <tbody>
    @foreach($result as $row)
        @if($loop->index > $listLength)
            <tr class="overListLength">
        @else
            <tr>
        @endif
        <td data-sortable="false">
            <a href="{{ route('transactions.show', $row['transaction_group_id']) }}">
                {{ $row['description'] }}
            </a>
        </td>
        <td data-value="{{ $row['date_sort'] }}">
            {{ $row['date'] }}
        </td>

        <td data-sortable="false">
            <a href="{{ route('accounts.show', $row['source_account_id']) }}">
                {{ $row['source_account_name'] }}
            </a>
        </td>
        <td data-sortable="false">
            <a href="{{ route('accounts.show', $row['destination_account_id']) }}">
                {{ $row['destination_account_name'] }}
            </a>
        </td>


        <td data-value="{{ $row['amount'] }}" class="text-end">
            {!! format_amount_by_symbol($row['amount'], $row['currency_symbol'], $row['currency_decimal_places']) !!}
        </td>

        </tr>
    @endforeach
    </tbody>
    <tfoot>
    @if(count($result) > $listLength)
        <tr>
            <td colspan="5" class="active">
                <a href="#" class="listLengthTrigger">{{ trans('finsphere.show_full_list',['number' => $incomeTopLength]) }}</a>
            </td>
        </tr>
    @endif
    </tfoot>
</table>
