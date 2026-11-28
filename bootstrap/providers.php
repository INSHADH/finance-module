<?php
/*
 * providers.php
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

use FinSphere\Providers\AccountServiceProvider;
use FinSphere\Providers\AdminServiceProvider;
use FinSphere\Providers\AppServiceProvider;
use FinSphere\Providers\AttachmentServiceProvider;
use FinSphere\Providers\AuthServiceProvider;
use FinSphere\Providers\BillServiceProvider;
use FinSphere\Providers\BudgetServiceProvider;
use FinSphere\Providers\CategoryServiceProvider;
use FinSphere\Providers\CurrencyServiceProvider;
use FinSphere\Providers\FinSphereServiceProvider;
use FinSphere\Providers\JournalServiceProvider;
use FinSphere\Providers\PiggyBankServiceProvider;
use FinSphere\Providers\RecurringServiceProvider;
use FinSphere\Providers\RouteServiceProvider;
use FinSphere\Providers\RuleGroupServiceProvider;
use FinSphere\Providers\RuleServiceProvider;
use FinSphere\Providers\SearchServiceProvider;
use FinSphere\Providers\TagServiceProvider;
// use TwigBridge\ServiceProvider;
use PragmaRX\Google2FALaravel\ServiceProvider;

return [
    // Package Service Providers...

    // Application Service Providers...
    AppServiceProvider::class,
    AuthServiceProvider::class,
    RouteServiceProvider::class,

    // own stuff:
    ServiceProvider::class,
    // ServiceProvider::class,

    // More service providers.
    AccountServiceProvider::class,
    AttachmentServiceProvider::class,
    BillServiceProvider::class,
    BudgetServiceProvider::class,
    CategoryServiceProvider::class,
    CurrencyServiceProvider::class,
    FinSphereServiceProvider::class,
    JournalServiceProvider::class,
    PiggyBankServiceProvider::class,
    RuleServiceProvider::class,
    RuleGroupServiceProvider::class,
    SearchServiceProvider::class,
    TagServiceProvider::class,
    AdminServiceProvider::class,
    RecurringServiceProvider::class,
];
