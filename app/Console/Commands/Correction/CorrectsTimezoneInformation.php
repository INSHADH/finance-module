<?php

/*
 * CorrectsTimezoneInformation.php
 * Copyright (c) 2024 james@firefly-iii.org.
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
 * along with this program.  If not, see https://www.gnu.org/licenses/.
 */

declare(strict_types=1);

namespace FinSphere\Console\Commands\Correction;

use FinSphere\Console\Commands\ShowsFriendlyMessages;
use FinSphere\Models\AvailableBudget;
use FinSphere\Models\Bill;
use FinSphere\Models\BudgetLimit;
use FinSphere\Models\CurrencyExchangeRate;
use FinSphere\Models\InvitedUser;
use FinSphere\Models\PiggyBank;
use FinSphere\Models\PiggyBankEvent;
use FinSphere\Models\PiggyBankRepetition;
use FinSphere\Models\Recurrence;
use FinSphere\Models\Tag;
use FinSphere\Models\TransactionJournal;
use FinSphere\Support\Facades\AppConfiguration;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

class CorrectsTimezoneInformation extends Command
{
    use ShowsFriendlyMessages;

    public static array $models = [
        AvailableBudget::class      => ['start_date', 'end_date'], // done
        Bill::class                 => ['date', 'end_date', 'extension_date'], // done
        BudgetLimit::class          => ['start_date', 'end_date'], // done
        CurrencyExchangeRate::class => ['date'], // done
        InvitedUser::class          => ['expires'],
        PiggyBankEvent::class       => ['date'],
        PiggyBankRepetition::class  => ['start_date', 'target_date'],
        PiggyBank::class            => ['start_date', 'target_date'], // done
        Recurrence::class           => ['first_date', 'repeat_until', 'latest_date'],
        Tag::class                  => ['date'],
        TransactionJournal::class   => ['date'],
    ];

    protected $description      = 'Make sure all dates have a timezone.';
    protected $signature        = 'correction:timezones';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        foreach (self::$models as $model => $fields) {
            $this->addTimezoneToModel($model, $fields);
        }
        // not yet in UTC mode
        AppConfiguration::set('utc', false);
    }

    private function addTimezoneToModel(string $model, array $fields): void
    {
        foreach ($fields as $field) {
            $this->addTimezoneToModelField($model, $field);
        }
    }

    private function addTimezoneToModelField(string $model, string $field): void
    {
        $shortModel    = str_replace('FinSphere\Models\\', '', $model);
        $timezoneField = sprintf('%s_tz', $field);
        $count         = 0;

        try {
            $count = $model::whereNull($timezoneField)->count();
        } catch (QueryException $e) {
            $this->friendlyError(sprintf('Cannot add timezone information to field "%s" of model "%s". Field does not exist.', $field, $shortModel));
            Log::error($e->getMessage());
        }
        if (0 === $count) {
            return;
        }
        $this->friendlyInfo(sprintf('Adding timezone information to field "%s" of model "%s".', $field, $shortModel));

        $model::whereNull($timezoneField)->update([$timezoneField => config('app.timezone')]);
    }
}
