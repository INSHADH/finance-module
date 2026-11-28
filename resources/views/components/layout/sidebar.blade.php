<ul
    class="nav sidebar-menu flex-column"
    data-lte-toggle="treeview"
    role="navigation"
    aria-label="Main navigation"
    data-accordion="false"
    id="navigation"
    x-data="sidebar"
>
    <li class="nav-item search-xl">
        <form action="{{ route('search.index') }}" method="get" class="pb-2">
            <div class="form-row align-items-center">
                <div class="col-auto">
                    <div class="input-group mb-2">
                    <label class="sr-only" for="searchInput">{{ trans('finsphere.searchPlaceholder') }}</label>
                    <input autocomplete="off" type="text" id="searchInput" name="search" class="form-control" placeholder="{{ trans('finsphere.searchPlaceholder') }}" value="{{ $query ?? '' }}" spellcheck="false">
                        <div class="input-group-append">
                            <button type='submit' name='go' id='search-btn' class="btn btn-outline-secondary"><span class="bi bi-search"></span></button>
                        </div>
                </div>
            </div>
            </div>
        </form>
    </li>
    <li class="nav-item search-xs" style="display:none;">
        <a title="{{ __('finsphere.search') }}" href="{{ route('search.index') }}" class="nav-link {{ menu_item_active('search.index') }}">
            <em title="{{ __('finsphere.search') }}" class="nav-icon bi bi-search"></em>
            <p>{{ __('finsphere.search') }}</p>
        </a>
    </li>
    <li class="nav-item">
        <a title="{{ __('finsphere.dashboard') }}" href="{{ route('index') }}" class="nav-link {{ menu_item_active('index') }}">
            <em title="{{ __('finsphere.dashboard') }}" class="nav-icon bi bi-speedometer"></em>
            <p>{{ __('finsphere.dashboard') }}</p>
        </a>
    </li>
    <li class="nav-header text-uppercase">{{ __('finsphere.financial_control') }}</li>
    <li class="nav-item">
        <a title="{{ __('finsphere.budgets') }}" href="{{ route('budgets.index') }}" class="nav-link {{ menu_item_active_partial('budgets.') }}">
            <em title="{{ __('finsphere.budgets') }}" class="nav-icon bi bi-pie-chart"></em>
            <p>
                {{ __('finsphere.budgets') }}
            </p>
        </a>
    </li>
    <li class="nav-item">
        <a title="{{ __('finsphere.subscriptions') }}" href="{{ route('subscriptions.index') }}" class="nav-link {{ menu_item_active_partial('subscriptions.') }}">
            <em title="{{ __('finsphere.subscriptions') }}" class="nav-icon bi bi-calendar"></em>
            <p>
                {{ __('finsphere.subscriptions') }}
            </p>
        </a>
    </li>
    <li class="nav-item">
        <a title="{{ __('finsphere.piggyBanks') }}" href="{{ route('piggy-banks.index') }}" class="nav-link {{ menu_item_active_partial('piggy-banks.') }}">
            <em title="{{ __('finsphere.piggyBanks') }}" class="nav-icon bi bi-piggy-bank"></em>
            <p>
                {{ __('finsphere.piggyBanks') }}
            </p>
        </a>
    </li>
    <li class="nav-header text-uppercase">{{ __('finsphere.accounting') }}</li>

    <li class="nav-item {{ menu_open_partial('transactions.') }}">
        <a title="{{ __('finsphere.transactions') }}" href="#" class="nav-link">
            <em title="{{ __('finsphere.transactions') }}" class="nav-icon bi bi-wallet"></em>
            <p>
                {{ __('finsphere.transactions') }}
                <em class="nav-arrow bi bi-chevron-right"></em>
            </p>
        </a>
        <ul class="nav nav-treeview">
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.expenses') }}" href="{{ route('transactions.index', ['withdrawal']) }}" class="nav-link {{ menu_sub_item_active('transactions.index','withdrawal') }}">
                    <em title="{{ __('finsphere.expenses') }}" class="nav-icon bi bi-arrow-left"></em>
                    <p>{{ __('finsphere.expenses') }}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.income') }}" href="{{ route('transactions.index', ['deposit']) }}" class="nav-link {{ menu_sub_item_active('transactions.index','deposit') }}">
                    <em title="{{ __('finsphere.income') }}" class="nav-icon bi bi-arrow-right"></em>
                    <p>{{ __('finsphere.income') }}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.transfers') }}" href="{{ route('transactions.index', ['transfers']) }}" class="nav-link {{ menu_sub_item_active('transactions.index','transfers') }}">
                    <em title="{{ __('finsphere.transfers') }}" class="nav-icon bi bi-arrow-left-right"></em>
                    <p>{{ __('finsphere.transfers') }}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.all_transactions') }}" href="{{ route('transactions.index', ['all']) }}" class="nav-link {{ menu_sub_item_active('transactions.index','all') }}">
                    <em title="{{ __('finsphere.all_transactions') }}" class="nav-icon bi bi-arrow-repeat"></em>
                    <p>{{ __('finsphere.all_transactions') }}</p>
                </a>
            </li>
        </ul>
    </li>
    <li class="nav-item {{ menu_open_partial('rules.') }} {{ menu_open_partial('rule-groups.') }} {{ menu_open_partial('webhooks.') }}  {{ menu_open_partial('recurring.') }}">
        <a href="#" class="nav-link" title="{{ __('finsphere.automation') }}">
            <em title="{{ __('finsphere.automation') }}" class="nav-icon bi bi-cpu"></em>
            <p>
                {{ __('finsphere.automation') }}
                <em class="nav-arrow bi bi-chevron-right"></em>
            </p>
        </a>
        <ul class="nav nav-treeview">
            <li class="nav-item sub-nav-item">
                <a title="{{__('finsphere.rules')}}" href="{{ route('rules.index') }}" class="nav-link {{ menu_item_active_partial('rules.') }} {{ menu_item_active_partial('rule-groups.') }}">
                    <em title="{{__('finsphere.rules')}}" class="nav-icon bi bi-shuffle"></em>
                    <p>{{__('finsphere.rules')}}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{__('finsphere.recurrences') }}" href="{{ route('recurring.index') }}" class="nav-link {{ menu_item_active_partial('recurring.') }}">
                    <em title="{{__('finsphere.recurrences') }}" class="nav-icon bi bi-paint-bucket"></em>
                    <p>{{__('finsphere.recurrences') }}</p>
                </a>
            </li>
            @if(true === $featuringWebhooks)
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.webhooks') }}" href="{{ route('webhooks.index') }}" class="nav-link {{ menu_item_active_partial('webhooks.') }}">
                    <em title="{{ __('finsphere.webhooks') }}" class="nav-icon bi bi-lightning"></em>
                    <p>{{ __('finsphere.webhooks') }}</p>
                </a>
            </li>
            @endif
            @if(false === $featuringWebhooks)
                <li class="nav-item sub-nav-item">
                    <span title="{{ __('finsphere.webhooks') }} " class="nav-link">
                        <em title="{{ __('finsphere.webhooks') }} " class="nav-icon bi bi-lightning"></em>
                        <p>{{ __('finsphere.webhooks') }} ({{ trans('finsphere.webhooks_menu_disabled') }})</p>
                    </span>
                </li>
            @endif
        </ul>
    </li>
    <li class="nav-header text-uppercase">{{ __('finsphere.organization') }}</li>
    <li class="nav-item {{ menu_open_partial('accounts.') }}">
        <a title="{{__('finsphere.accounts')}}" href="#" class="nav-link">
            <em title="{{__('finsphere.accounts')}}" class="nav-icon bi bi-credit-card"></em>
            <p>
                {{__('finsphere.accounts')}}
                <em class="nav-arrow bi bi-chevron-right"></em>
            </p>
        </a>
        <ul class="nav nav-treeview">
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.asset_accounts') }}" href="{{ route('accounts.index', ['asset']) }}" class="nav-link {{ menu_sub_item_active('accounts.index','asset') }}">
                    <em title="{{ __('finsphere.asset_accounts') }}" class="nav-icon bi bi-cash"></em>
                    <p>{{ __('finsphere.asset_accounts') }}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{trans('finsphere.expense_accounts')}}" href="{{ route('accounts.index', ['expense']) }}" class="nav-link {{ menu_sub_item_active('accounts.index','expense') }}">
                    <em title="{{trans('finsphere.expense_accounts')}}" class="nav-icon bi bi-cart"></em>
                    <p>{{trans('finsphere.expense_accounts')}}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.revenue_accounts') }}" href="{{ route('accounts.index', ['revenue']) }}" class="nav-link {{ menu_sub_item_active('accounts.index','revenue') }}">
                    <em title="{{ __('finsphere.revenue_accounts') }}" class="nav-icon bi bi-box-arrow-down"></em>
                    <p>{{ __('finsphere.revenue_accounts') }}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{ __('finsphere.liabilities_accounts') }}" href="{{ route('accounts.index', ['liabilities']) }}" class="nav-link {{ menu_sub_item_active('accounts.index','liabilities') }}">
                    <em title="{{ __('finsphere.liabilities_accounts') }}" class="nav-icon bi bi-ticket-detailed"></em>
                    <p>{{ __('finsphere.liabilities_accounts') }}</p>
                </a>
            </li>
        </ul>
    </li>

    <li class="nav-item {{ menu_open_partial('categories.') }} {{ menu_open_partial('tags.') }} {{ menu_open_partial('object-groups.') }}">
        <a title="{{trans('finsphere.classification')}}" href="#" class="nav-link">
            <em title="{{trans('finsphere.classification')}}" class="nav-icon bi bi-tags"></em>
            <p>
                {{trans('finsphere.classification')}}
                <em class="nav-arrow bi bi-chevron-right"></em>
            </p>
        </a>
        <ul class="nav nav-treeview">
            <li class="nav-item sub-nav-item">
                <a title="{{trans('finsphere.categories')}}" href="{{ route('categories.index') }}" class="nav-link {{ menu_item_active_partial('categories.') }}">
                    <em title="{{trans('finsphere.categories')}}" class="nav-icon bi bi-bookmark"></em>
                    <p>{{trans('finsphere.categories')}}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{trans('finsphere.tags')}}" href="{{ route('tags.index') }}" class="nav-link {{ menu_item_active_partial('tags.') }}">
                    <em title="{{trans('finsphere.tags')}}" class="nav-icon bi bi-tag"></em>
                    <p>{{trans('finsphere.tags')}}</p>
                </a>
            </li>
            <li class="nav-item sub-nav-item">
                <a title="{{trans('finsphere.object_groups_menu_bar')}}" href="{{ route('object-groups.index') }}" class="nav-link {{ menu_item_active_partial('object-groups.') }}">
                    <em title="{{trans('finsphere.object_groups_menu_bar')}}" class="nav-icon bi bi-envelope"></em>
                    <p>{{trans('finsphere.object_groups_menu_bar')}}</p>
                </a>
            </li>
        </ul>
    </li>


    <li class="nav-header text-uppercase">{{ __('finsphere.others') }}</li>
    <li class="nav-item">
        <a title="{{ __('finsphere.currencies') }}" href="{{ route('currencies.index') }}" class="nav-link {{ menu_item_active_partial('currencies.') }}">
            <em title="{{ __('finsphere.currencies') }}" class="nav-icon bi bi-currency-euro"></em>
            <p>{{ __('finsphere.currencies') }}</p>
        </a>
    </li>
    @if(true === $featuringCer)
    <li class="nav-item">
        <a title="{{ __('finsphere.menu_exchange_rates_index') }}" href="{{ route('exchange-rates.index') }}" class="nav-link {{ menu_item_active_partial('exchange-rates.') }}">
            <em title="{{ __('finsphere.menu_exchange_rates_index') }}" class="nav-icon bi bi-currency-exchange"></em>
            <p>{{ __('finsphere.menu_exchange_rates_index') }}</p>
        </a>
    </li>
    @endif
    @if(false === $featuringCer)
        <li class="nav-item">
            <span title="{{ __('finsphere.menu_exchange_rates_index') }}" class="nav-link {{ menu_item_active_partial('exchange-rates.') }}">
                <em title="{{ __('finsphere.menu_exchange_rates_index') }}" class="nav-icon bi bi-currency-exchange"></em>
                <p>{{ __('finsphere.menu_exchange_rates_index') }} ({{ trans('finsphere.cer_menu_disabled') }})</p>
            </span>
        </li>
    @endif
    <li class="nav-item">
        <a title="{{ __('finsphere.reports') }}" href="{{ route('reports.index') }}" class="nav-link {{ menu_item_active_partial('reports.') }}">
            <em title="{{ __('finsphere.reports') }}" class="nav-icon bi bi-bar-chart"></em>
            <p>{{ __('finsphere.reports') }}</p>
        </a>
    </li>
    <li class="nav-item">
        <a title="{{ __('finsphere.export_data_menu') }}" href="{{ route('export.index') }}" class="nav-link {{ menu_item_active_partial('export.') }}">
            <em title="{{ __('finsphere.export_data_menu') }}" class="nav-icon bi bi-upload"></em>
            <p>{{ __('finsphere.export_data_menu') }}</p>
        </a>
    </li>

    @if('web' === $authGuard)
        <li class="nav-item">
            <a title="{{ __('finsphere.logout') }}" href="{{ route('logout') }}" @click="logoutUser" class="nav-link logout-link">
                <em title="{{ __('finsphere.logout') }}" class="nav-icon bi-box-arrow-left money-negative"></em>
                <p>{{ __('finsphere.logout') }}</p>
            </a>
        </li>
    @endif
    @if('remote_user_guard' === $authGuard && '' !== $logoutUrl)
        <li class="nav-item">
            <a title="{{ __('finsphere.logout') }}" href="{{ $logoutUrl }}" class="nav-link logout-link">
                <em title="{{ __('finsphere.logout') }}" class="nav-icon bi-box-arrow-left money-negative"></em>
                <p>{{ __('finsphere.logout') }}</p>
            </a>
        </li>
    @endif
</ul>
