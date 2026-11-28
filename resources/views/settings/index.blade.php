@extends('layout.v3.session')
@section('content')
    <div class="row">
        <div class="col-lg-6 col-md-12 col-sm-12 col-xs-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.instance_configuration') }}</h3>
                </div>
                <div class="card-body">
                    <ul>
                        <li>
                            <a href="{{ route('settings.configuration.index') }}">{{ __('finsphere.finsphere_instance_configuration') }}</a>
                        </li>
                        <li><a href="{{ route('settings.links.index') }}">{{ __('finsphere.journal_link_configuration') }}</a></li>
                        <li><a href="{{ route('settings.update-check') }}">{{ __('finsphere.update_check_title') }}</a></li>
                        <li><a href="{{ route('settings.notification.index') }}">{{ __('finsphere.settings_notifications') }}</a></li>
                    </ul>
                </div>
            </div>
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.user_administration') }}</h3>
                </div>
                <div class="card-body">
                    <ul>
                        <li><a href="{{ route('settings.users') }}">{{ __('finsphere.list_all_users') }}</a></li>
                    </ul>
                </div>
            </div>
        </div>
        <div class="col-lg-6 col-md-12 col-sm-12 col-xs-12">
            <div class="card mb-2">
                <div class="card-header">
                    <h3 class="card-title">{{ __('finsphere.admin_maintanance_title') }}</h3>
                </div>
                <div class="card-body">
                    <p>
                        {{ __('finsphere.admin_maintanance_expl') }}
                    </p>
                    <p>
                        <a href="{{ route('flush') }}"
                           class="btn btn-warning">{{ __('finsphere.admin_maintenance_clear_cache') }}</a>
                    </p>
                </div>
            </div>
        </div>
    </div>
@endsection
@section('scripts')
    @vite(['js/pages/generic.js'])
@endsection
