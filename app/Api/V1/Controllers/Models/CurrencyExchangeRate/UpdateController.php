<?php

/*
 * UpdateController.php
 * Copyright (c) 2025 james@firefly-iii.org.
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

namespace FinSphere\Api\V1\Controllers\Models\CurrencyExchangeRate;

use Carbon\Carbon;
use FinSphere\Api\V1\Controllers\Controller;
use FinSphere\Api\V1\Requests\Models\CurrencyExchangeRate\UpdateRequest;
use FinSphere\Enums\UserRoleEnum;
use FinSphere\Events\Model\CurrencyExchangeRate\UpdatedCurrencyExchangeRate;
use FinSphere\Models\CurrencyExchangeRate;
use FinSphere\Models\TransactionCurrency;
use FinSphere\Repositories\ExchangeRate\ExchangeRateRepositoryInterface;
use FinSphere\Support\Http\Api\ValidatesUserGroupTrait;
use FinSphere\Transformers\ExchangeRateTransformer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Override;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class UpdateController extends Controller
{
    use ValidatesUserGroupTrait;

    public const string RESOURCE_KEY = 'exchange-rates';

    #[Override]
    protected array $acceptedRoles   = [UserRoleEnum::OWNER];
    private ExchangeRateRepositoryInterface $repository;

    public function __construct()
    {
        parent::__construct();
        $this->middleware(function (Request $request, $next) {
            $this->repository = app(ExchangeRateRepositoryInterface::class);
            $this->repository->setUserGroup($this->validateUserGroup($request));

            return $next($request);
        });
    }

    public function updateByDate(UpdateRequest $request, TransactionCurrency $from, TransactionCurrency $to, Carbon $date): JsonResponse
    {
        $exchangeRate = $this->repository->getSpecificRateOnDate($from, $to, $date);
        if (!$exchangeRate instanceof CurrencyExchangeRate) {
            throw new NotFoundHttpException();
        }
        $date         = $request->getDate();
        $rate         = $request->getRate();
        $exchangeRate = $this->repository->updateExchangeRate($exchangeRate, $rate, $date);
        event(new UpdatedCurrencyExchangeRate($exchangeRate));
        $transformer  = new ExchangeRateTransformer();

        return response()->api($this->jsonApiObject(self::RESOURCE_KEY, $exchangeRate, $transformer))->header('Content-Type', self::CONTENT_TYPE);
    }

    public function updateById(UpdateRequest $request, CurrencyExchangeRate $exchangeRate): JsonResponse
    {
        $date         = $request->getDate();
        $rate         = $request->getRate();
        $exchangeRate = $this->repository->updateExchangeRate($exchangeRate, $rate, $date);
        event(new UpdatedCurrencyExchangeRate($exchangeRate));
        $transformer  = new ExchangeRateTransformer();
        $transformer->setParameters($this->parameters);

        return response()->api($this->jsonApiObject(self::RESOURCE_KEY, $exchangeRate, $transformer))->header('Content-Type', self::CONTENT_TYPE);
    }
}
