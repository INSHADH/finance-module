@extends('layout.v3.debug')
@section('content')
<p>
    {!! trans('finsphere.debug_submit_instructions') !!}
</p>
<p>
    {{ __('finsphere.debug_no_private') }}
</p>
<p>
    {{ trans('finsphere.debug_pretty_table') }}
</p>
<label for="debug_info"></label>
<textarea rows="30" class="form-control" name="debug_info" id="debug_info">
Debug information generated at {{ $now }} for Finance Module version **{{ !$FS_IS_DEVELOP ? 'v' : '' }}{{ $FS_VERSION }}**.

{{ $table }}
</textarea>
<script type="text/javascript" nonce="{{ $JS_NONCE }}">
    var textArea = document.getElementById('debug_info');
    var text = textArea.value;
    var timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    text = text.replace('[BrowserTZ]', timeZone);
    textArea.value = text;
</script>

<p>
    <a href="{{ route('index') }}">{{ trans('finsphere.back_to_index') }}</a>
</p>

<p class="text-danger">
    {!! trans('finsphere.debug_additional_data') !!}
</p>

<textarea rows="30" class="form-control" name="log_info">
```
{{ $logContent }}
```
</textarea>

<p>
    <a href="{{ route('index') }}">{{ trans('finsphere.back_to_index') }}</a>
</p>
@endsection
