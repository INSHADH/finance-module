@component('mail::message')
{{ trans('email.registered_welcome') }}

{{ trans('email.registered_pw', ['address' => $address]) }} {{ trans('email.registered_help') }}

{{ trans('email.registered_closing') }}

* {{ trans('email.registered_firefly_iii_link')}} [{{$address }}]({{$address }})
* {{ trans('email.registered_pw_reset_link')}} [{{ $address }}/password/reset]({{ $address }}/password/reset)
* {{ trans('email.registered_doc_link')}} [https://github.com/INSHADH/finance-module/tree/main/docs](https://github.com/INSHADH/finance-module/tree/main/docs)

@endcomponent
