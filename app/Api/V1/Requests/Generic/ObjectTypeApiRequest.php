<?php

/*
 * ObjectTypeApiRequest.php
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

namespace FinSphere\Api\V1\Requests\Generic;

use FinSphere\Api\V1\Requests\ApiRequest;
use FinSphere\Enums\AccountTypeEnum;
use FinSphere\Models\Account;
use FinSphere\Models\Transaction;
use FinSphere\Rules\Account\IsValidAccountTypeList;
use FinSphere\Rules\TransactionType\IsValidTransactionTypeList;
use FinSphere\Support\Http\Api\AccountFilter;
use FinSphere\Support\Http\Api\TransactionFilter;
use Illuminate\Contracts\Validation\Validator;
use Override;
use RuntimeException;

class ObjectTypeApiRequest extends ApiRequest
{
    use AccountFilter;
    use TransactionFilter;

    private ?string $objectType = null;

    #[Override]
    public function handleConfig(array $config): void
    {
        parent::handleConfig($config);

        $this->objectType = $config['object_type'] ?? null;

        if (null === $this->objectType) {
            throw new RuntimeException('ObjectTypeApiRequest requires a object_type config');
        }
    }

    public function rules(): array
    {
        $rule  = null;
        if (Account::class === $this->objectType) {
            $rule = new IsValidAccountTypeList();
        }
        if (Transaction::class === $this->objectType) {
            $rule = new IsValidTransactionTypeList();
        }
        $rules = ['types' => [$rule]];
        if ('' !== $this->required) {
            $rules['types'][] = $this->required;
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (count($validator->failed()) > 0) {
                return;
            }
            $type = $this->convertString('types', 'all');
            $this->attributes->set('type', $type);

            switch ($this->objectType) {
                default:
                    $this->attributes->set('types', []);

                    // no break
                case Account::class:
                    $types = $this->mapAccountTypes($type);

                    // remove system account types because autocomplete doesn't need them.
                    $types = array_values(array_diff($types, [
                        AccountTypeEnum::INITIAL_BALANCE->value,
                        AccountTypeEnum::RECONCILIATION->value,
                        AccountTypeEnum::LIABILITY_CREDIT->value,
                    ]));
                    $this->attributes->set('types', $types);

                    break;

                case Transaction::class:
                    $this->attributes->set('types', $this->mapTransactionTypes($type));

                    break;
            }
        });
    }
}
