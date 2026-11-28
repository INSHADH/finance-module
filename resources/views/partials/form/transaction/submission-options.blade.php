<!-- RETURN HERE AFTER CREATE TRANSACTION -->
<template x-if="true === transaction.ogReconciled">
    <div class="form-check">
        <input class="form-check-input" x-model="transaction.reconciled" type="checkbox" id="reconcileButton">
        <label class="form-check-label" for="reconcileButton">{{ __('finsphere.is_reconciled') }}</label>
    </div>
</template>
<template x-if="'create' === formBehaviour.formType">
    <div class="form-check">
        <input class="form-check-input" x-model="formStates.returnHereButton" type="checkbox" id="returnButton">
        <label class="form-check-label" for="returnButton">{{ __('finsphere.create_another') }}</label>
    </div>
</template>

<!-- RESET AFTER -->
<template x-if="'create' === formBehaviour.formType">
    <div class="form-check">
        <input class="form-check-input" x-model="formStates.resetButton" type="checkbox" id="resetButton" :disabled="!formStates.returnHereButton">
        <label class="form-check-label" for="resetButton">{{ __('finsphere.reset_after') }}</label>
    </div>
</template>
<!-- RETURN HERE AFTER EDIT TRANSACTION -->
<template x-if="'edit' === formBehaviour.formType">
    <div class="form-check">
        <input class="form-check-input" x-model="formStates.returnHereButton" type="checkbox" id="returnButton">
        <label class="form-check-label" for="returnButton">{{ __('finsphere.after_update_create_another') }}</label>
    </div>
</template>
<!-- CLONE INSTEAD OF EDIT CURRENT TRANSACTION -->
<template x-if="'edit' === formBehaviour.formType">
    <div class="form-check">
        <input class="form-check-input" x-model="formStates.saveAsNewButton" type="checkbox" id="saveAsNewButton">
        <label class="form-check-label" for="saveAsNewButton">{{ __('finsphere.store_as_new') }}</label>
    </div>
</template>

<div class="form-check">
    <input class="form-check-input" type="checkbox" id="rulesButton" x-model="formStates.rulesButton" :checked="formStates.rulesButton">
    <label class="form-check-label" for="rulesButton">{{ __('finsphere.apply_rules_checkbox') }}</label>
</div>

<div class="form-check">
    <input class="form-check-input" type="checkbox" id="webhooksButton" x-model="formStates.webhooksButton" :checked="formStates.webhooksButton">
    <label class="form-check-label" for="webhooksButton">{{ __('finsphere.fire_webhooks_checkbox') }}</label>
</div>
