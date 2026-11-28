<?php

/*
 * bindables.php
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

use FinSphere\Models\Account;
use FinSphere\Models\Attachment;
use FinSphere\Models\AvailableBudget;
use FinSphere\Models\Bill;
use FinSphere\Models\Budget;
use FinSphere\Models\BudgetLimit;
use FinSphere\Models\Category;
use FinSphere\Models\InvitedUser;
use FinSphere\Models\LinkType;
use FinSphere\Models\ObjectGroup;
use FinSphere\Models\PiggyBank;
use FinSphere\Models\Preference;
use FinSphere\Models\Recurrence;
use FinSphere\Models\Rule;
use FinSphere\Models\RuleGroup;
use FinSphere\Models\Tag;
use FinSphere\Models\TransactionCurrency;
use FinSphere\Models\TransactionGroup;
use FinSphere\Models\TransactionJournal;
use FinSphere\Models\TransactionJournalLink;
use FinSphere\Models\TransactionType;
use FinSphere\Models\UserGroup;
use FinSphere\Models\Webhook;
use FinSphere\Models\WebhookAttempt;
use FinSphere\Models\WebhookMessage;
use FinSphere\Support\Binder\AccountList;
use FinSphere\Support\Binder\BudgetList;
use FinSphere\Support\Binder\CategoryList;
use FinSphere\Support\Binder\CLIToken;
use FinSphere\Support\Binder\CurrencyCode;
use FinSphere\Support\Binder\Date;
use FinSphere\Support\Binder\DynamicConfigKey;
use FinSphere\Support\Binder\EitherConfigKey;
use FinSphere\Support\Binder\JournalList;
use FinSphere\Support\Binder\PreferenceList;
use FinSphere\Support\Binder\TagList;
use FinSphere\Support\Binder\TagOrId;
use FinSphere\Support\Binder\UserGroupAccount;
use FinSphere\Support\Binder\UserGroupBill;
use FinSphere\Support\Binder\UserGroupExchangeRate;
use FinSphere\Support\Binder\UserGroupTransaction;
use FinSphere\User;

return [
    'bindables' => [
        // models
        'account'                          => Account::class,
        'attachment'                       => Attachment::class,
        'availableBudget'                  => AvailableBudget::class,
        'bill'                             => Bill::class,
        'budget'                           => Budget::class,
        'budgetLimit'                      => BudgetLimit::class,
        'category'                         => Category::class,
        'linkType'                         => LinkType::class,
        'transactionType'                  => TransactionType::class,
        'journalLink'                      => TransactionJournalLink::class,
        'currency'                         => TransactionCurrency::class,
        'objectGroup'                      => ObjectGroup::class,
        'piggyBank'                        => PiggyBank::class,
        'preference'                       => Preference::class,
        'preferenceName'                   => Preference::class,
        'tj'                               => TransactionJournal::class,
        'tag'                              => Tag::class,
        'recurrence'                       => Recurrence::class,
        'rule'                             => Rule::class,
        'ruleGroup'                        => RuleGroup::class,
        'transactionGroup'                 => TransactionGroup::class,
        'user'                             => User::class,
        'webhook'                          => Webhook::class,
        'webhookMessage'                   => WebhookMessage::class,
        'webhookAttempt'                   => WebhookAttempt::class,
        'invitedUser'                      => InvitedUser::class,

        // strings
        'currency_code'                    => CurrencyCode::class,

        // dates
        'start_date'                       => Date::class,
        'end_date'                         => Date::class,
        'date'                             => Date::class,

        // lists
        'accountList'                      => AccountList::class,
        'doubleList'                       => AccountList::class,
        'budgetList'                       => BudgetList::class,
        'journalList'                      => JournalList::class,
        'categoryList'                     => CategoryList::class,
        'tagList'                          => TagList::class,
        'preferenceList'                   => PreferenceList::class,

        // others
        'fromCurrencyCode'                 => CurrencyCode::class,
        'toCurrencyCode'                   => CurrencyCode::class,
        'cliToken'                         => CLIToken::class,
        'tagOrId'                          => TagOrId::class,
        'dynamicConfigKey'                 => DynamicConfigKey::class,
        'eitherConfigKey'                  => EitherConfigKey::class,

        // V2 API endpoints:
        'userGroupAccount'                 => UserGroupAccount::class,
        'userGroupTransaction'             => UserGroupTransaction::class,
        'userGroupBill'                    => UserGroupBill::class,
        'userGroupExchangeRate'            => UserGroupExchangeRate::class,
        'userGroup'                        => UserGroup::class,
    ],
];
