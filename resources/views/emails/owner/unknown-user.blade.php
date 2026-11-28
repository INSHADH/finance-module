@component('mail::message')
{{ trans('email.unknown_user_body', ['address' => $address, 'ip' => $ip]) }}

- {{ trans('email.date_time') }}: {{ $time }}
- {{ trans('email.ip_address') }}: {{ $ip }}
- {{ trans('email.host_name') }}: {{ $host }}
- {{ trans('email.user_agent') }}: {{ $userAgent }}
- {{ trans('email.finsphere_url') }}: {{ $link }}


@endcomponent
