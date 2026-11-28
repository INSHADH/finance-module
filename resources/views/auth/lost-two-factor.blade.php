@extends('layout.v3.blank')
@section('status_code','')
@section('status','2FA')
@section('sub_title', __('finsphere.two_factor_lost_header'))
@section('content')
<div class="row">
    <div class="col">
        <p>
            {{ trans('finsphere.two_factor_lost_intro') }}
        </p>
        <ul>
            <li>
                {!! trans('finsphere.two_factor_lost_fix_self') !!}
            </li>
            <li>
                {!! trans('finsphere.two_factor_lost_fix_owner', ['site_owner' => $siteOwner])  !!}
            </li>
        </ul>
    </div>
</div>
@endsection
