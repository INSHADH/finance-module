
<template x-if="true === formBehaviour.customFields.notes">
    <div class="row mb-2">
    <label :for="'notes_' + index" class="col-sm-1 col-form-label d-none d-sm-block">
        <em title="{{ __('finsphere.notes') }}" class="bi bi-fonts"></em>
    </label>
    <div class="col-sm-10">
        <textarea class="form-control"
                  :id="'notes_' + index"
                  x-model="transaction.notes"
                  placeholder="{{ __('finsphere.notes')  }}"></textarea>
    </div>
</div>
</template>

