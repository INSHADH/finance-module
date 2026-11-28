<?php

/**
 * BudgetServiceProvider.php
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

use FinSphere\Repositories\Budget\AvailableBudgetRepository;
use FinSphere\Repositories\Budget\AvailableBudgetRepositoryInterface;
use FinSphere\Repositories\Budget\BudgetLimitRepository;
use FinSphere\Repositories\Budget\BudgetLimitRepositoryInterface;
use FinSphere\Repositories\Budget\BudgetRepository;
use FinSphere\Repositories\Budget\BudgetRepositoryInterface;
use FinSphere\Repositories\Budget\NoBudgetRepository;
use FinSphere\Repositories\Budget\NoBudgetRepositoryInterface;
use FinSphere\Repositories\Budget\OperationsRepository;
use FinSphere\Repositories\Budget\OperationsRepositoryInterface;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;

/**
 * Class BudgetServiceProvider.
 */
class BudgetServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     */
    public function boot(): void {}

    /**
     * Register the application services.
     *
     * @SuppressWarnings("PHPMD.ExcessiveMethodLength")
     */
    #[Override]
    public function register(): void
    {
        // reference to auth is not understood by phpstan.
        $this->app->bind(static function (Application $app): BudgetRepositoryInterface {
            /** @var BudgetRepositoryInterface $repository */
            $repository = app(BudgetRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // available budget repos
        $this->app->bind(static function (Application $app): AvailableBudgetRepositoryInterface {
            /** @var AvailableBudgetRepositoryInterface $repository */
            $repository = app(AvailableBudgetRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // budget limit repository.
        $this->app->bind(static function (Application $app): BudgetLimitRepositoryInterface {
            /** @var BudgetLimitRepositoryInterface $repository */
            $repository = app(BudgetLimitRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // no budget repos
        $this->app->bind(static function (Application $app): NoBudgetRepositoryInterface {
            /** @var NoBudgetRepositoryInterface $repository */
            $repository = app(NoBudgetRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // operations repos
        $this->app->bind(static function (Application $app): OperationsRepositoryInterface {
            /** @var OperationsRepositoryInterface $repository */
            $repository = app(OperationsRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });
    }
}
