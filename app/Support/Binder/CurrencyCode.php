<?php

/**
 * CurrencyCode.php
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

namespace FinSphere\Support\Binder;

use FinSphere\Exceptions\FinSphereException;
use FinSphere\Models\TransactionCurrency;
use FinSphere\Support\Facades\Amount;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Class CurrencyCode.
 */
class CurrencyCode implements BinderInterface
{
    /**
     * @throws NotFoundHttpException
     */
    public static function routeBinder(string $value, Route $route): TransactionCurrency
    {
        if (auth()->check()) {
            try {
                $currency = Amount::getTransactionCurrencyByCode(trim($value));
            } catch (FinSphereException) {
                throw new NotFoundHttpException();
            }

            return $currency;
        }

        throw new NotFoundHttpException();
    }
}
