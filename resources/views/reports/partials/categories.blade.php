<table class="table table-valign-middle table-sm table-hover sortable">
    <thead>
    <tr>
        <th data-defaultsign="az">{{ __('finsphere.category') }}</th>
        <th data-defaultsign="_19" class="text-end">{{ __('finsphere.spent') }}</th>
        <th data-defaultsign="_19" class="text-end">{{ __('finsphere.earned') }}</th>
        <th data-defaultsign="_19" class="text-end">{{ __('finsphere.sum') }}</th>
        <th data-defaultsort="disabled">&nbsp;</th>
    </tr>
    </thead>
    <tbody>
    @foreach($report['categories'] as $category)
        @if($loop->index > $listLength)
            <tr class="overListLength">
        @else
            <tr>
        @endif
        <td data-value="{{ $category['title'] }}">
            @if(0 === $category['id'])
                <a href="{{ route('categories.no-category.all') }}">{{ $category['title'] }}</a>
            @endif
            @if(0 !== $category['id'])
                <a href="{{ route('categories.show', $category['id']) }}">{{ $category['title'] }}</a>
            @endif
        </td>
        <td data-value="{{ $category['spent'] }}" class="text-end">{!! format_amount_by_symbol($category['spent'], $category['currency_symbol'], $category['currency_decimal_places'], true) !!}</td>
        <td data-value="{{ $category['earned'] }}" class="text-end">{!! format_amount_by_symbol($category['earned'], $category['currency_symbol'], $category['currency_decimal_places'], true) !!}</td>
        <td data-value="{{ $category['sum'] }}" class="text-end">{!! format_amount_by_symbol($category['sum'], $category['currency_symbol'], $category['currency_decimal_places'], true) !!}</td>
        <td class="twenty-px">
            <span class="bi bi-info-circle text-muted finsphere-info-button" data-location="category-entry" data-category-id="{{ $category['id'] }}" data-currency-id="{{ $category['currency_id'] }}"
            ></span>
        </td>
    </tr>
    @endforeach
    </tbody>
    <tfoot>
    @if(count($report['categories']) > $listLength)
        <tr>
            <td colspan="4" class="active">
                <a href="#" class="listLengthTrigger">{{ trans('finsphere.show_full_list',['number' => $incomeTopLength]) }}</a>
            </td>
        </tr>
    @endif
    @foreach($report['sums'] as $sum)
    <tr>
        <td><em>{{ __('finsphere.sum') }} ({{ $sum['currency_name'] }})</em></td>
        <td class="text-end">
            {!! format_amount_by_symbol($sum['spent'], $sum['currency_symbol'], $sum['currency_decimal_places']) !!}
        </td>
        <td class="text-end">
            {!! format_amount_by_symbol($sum['earned'], $sum['currency_symbol'], $sum['currency_decimal_places']) !!}
        </td>
        <td class="text-end">
            {!! format_amount_by_symbol($sum['sum'], $sum['currency_symbol'], $sum['currency_decimal_places']) !!}
        </td>
    </tr>
    @endforeach
    </tfoot>
</table>
