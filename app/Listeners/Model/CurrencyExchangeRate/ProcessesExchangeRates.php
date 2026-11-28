<?php

/*
 * ProcessesExchangeRates.php
 * Copyright (c) 2026 james@firefly-iii.org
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

namespace FinSphere\Listeners\Model\CurrencyExchangeRate;

use Carbon\Carbon;
use FinSphere\Events\Model\CurrencyExchangeRate\CreatedCurrencyExchangeRate;
use FinSphere\Events\Model\CurrencyExchangeRate\DestroyedCurrencyExchangeRate;
use FinSphere\Events\Model\CurrencyExchangeRate\UpdatedCurrencyExchangeRate;
use FinSphere\Models\TransactionCurrency;
use FinSphere\Models\UserGroup;
use FinSphere\Services\Internal\Recalculate\PrimaryAmountRecalculationService;
use FinSphere\Support\Facades\Amount;
use FinSphere\Support\Facades\Preferences;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessesExchangeRates
{
    public function handle(CreatedCurrencyExchangeRate|DestroyedCurrencyExchangeRate|UpdatedCurrencyExchangeRate $event): void
    {
        Preferences::mark();
        Cache::clear();
        if ($event instanceof DestroyedCurrencyExchangeRate) {
            $this->handleCurrency($event->userGroup, $event->from, $event->date);
            $this->handleCurrency($event->userGroup, $event->to, $event->date);

            return;
        }
        $this->handleCurrency($event->rate->userGroup, $event->rate->fromCurrency, $event->rate->date);
        $this->handleCurrency($event->rate->userGroup, $event->rate->toCurrency, $event->rate->date);
    }

    private function handleCurrency(UserGroup $userGroup, TransactionCurrency $currency, Carbon $date): void
    {
        $calculator = new PrimaryAmountRecalculationService();
        $calculator->setDate($date);
        if (Amount::convertToPrimary()) {
            $date->startOfDay();
            Log::debug(sprintf('Will now convert amounts to primary currency for currency %s after %s.', $currency->code, $date->format('Y-m-d')));

            $calculator->recalculateForGroupAndCurrency($userGroup, $currency);
            //            $calculator->recalculateForGroup($userGroup);

            return;
        }
        Log::debug('Will NOT convert to primary currency.');
    }
}
