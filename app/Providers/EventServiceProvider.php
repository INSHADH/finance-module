<?php

/**
 * EventServiceProvider.php
 * Copyright (c) 2019 james@firefly-iii.org
 *
 * This file is part of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
declare(strict_types=1);

namespace FinSphere\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Override;

/**
 * Class EventServiceProvider.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        // is a Transaction Journal related event.
        // StoredTransactionGroup::class          => ['FinSphere\Handlers\Events\StoredGroupEventHandler@runAllHandlers'],
        // TriggeredStoredTransactionGroup::class => ['FinSphere\Handlers\Events\StoredGroupEventHandler@triggerRulesManually'],
        // is a Transaction Journal related event.
        //            UpdatedTransactionGroup::class         => ['FinSphere\Handlers\Events\UpdatedGroupEventHandler@runAllHandlers'],
        //            DestroyedTransactionGroup::class       => ['FinSphere\Handlers\Events\DestroyedGroupEventHandler@runAllHandlers'],
        // API related events:
        //            AccessTokenCreated::class              => ['FinSphere\Handlers\Events\APIEventHandler@accessTokenCreated'],
        // account related events:
        //            StoredAccount::class                   => ['FinSphere\Handlers\Events\StoredAccountEventHandler@recalculateCredit'],
        //            UpdatedAccount::class                  => ['FinSphere\Handlers\Events\UpdatedAccountEventHandler@recalculateCredit'],
        // preferences
        //            UserGroupChangedPrimaryCurrency::class => ['FinSphere\Handlers\Events\PreferencesEventHandler@resetPrimaryCurrencyAmounts'],
    ];

    /**
     * Register any events for your application.
     */
    #[Override]
    public function boot(): void {}
}
