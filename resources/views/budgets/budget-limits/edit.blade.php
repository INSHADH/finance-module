<div class="modal-dialog">
    <div class="modal-content">
        <div class="modal-header">
            <h5 class="modal-title">
                {{ trans('finsphere.edit_bl_notes') }}
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('finsphere.close') }}"></button>
        </div>

        <form class="inline"  action="{{ route('budget-limits.update', [$budgetLimit->id]) }}" method="POST">
            <div class="modal-body">
                <input type="hidden" name="_token" value="{{ csrf_token() }}"/>
                <input type="hidden" name="redirect" value="true"/>
                <input type="hidden" name="amount" value="{{ $budgetLimit->amount }}"/>
                <div class="form-group mb-2">
                    <textarea name="notes" class="form-control" rows="3" placeholder="{{ __('finsphere.notes') }}">{{ $notes }}</textarea>
                    <span class="help-block">{!! trans('finsphere.field_supports_markdown') !!}</span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">{{ __('finsphere.close') }}</button>
                <button type="submit" class="btn btn-primary">{{ __('finsphere.update_bl_notes') }}</button>
            </div>
        </form>
    </div>
</div>

