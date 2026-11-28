<?php

/**
 * JournalServiceProvider.php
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

use FinSphere\Helpers\Collector\GroupCollector;
use FinSphere\Helpers\Collector\GroupCollectorInterface;
use FinSphere\Repositories\Journal\JournalAPIRepository;
use FinSphere\Repositories\Journal\JournalAPIRepositoryInterface;
use FinSphere\Repositories\Journal\JournalCLIRepository;
use FinSphere\Repositories\Journal\JournalCLIRepositoryInterface;
use FinSphere\Repositories\Journal\JournalRepository;
use FinSphere\Repositories\Journal\JournalRepositoryInterface;
use FinSphere\Repositories\TransactionGroup\TransactionGroupRepository;
use FinSphere\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;

/**
 * Class JournalServiceProvider.
 */
class JournalServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     */
    public function boot(): void {}

    /**
     * Register the application services.
     */
    #[Override]
    public function register(): void
    {
        $this->registerRepository();
        $this->registerGroupRepository();
        $this->registerGroupCollector();
    }

    private function registerGroupCollector(): void
    {
        $this->app->bind(static function (Application $app): GroupCollectorInterface {
            /** @var GroupCollectorInterface $collector */
            $collector = app(GroupCollector::class);
            if ($app->auth->check()) {
                $collector->setUser(auth()->user());
            }

            return $collector;
        });
    }

    /**
     * Register group repos.
     */
    private function registerGroupRepository(): void
    {
        $this->app->bind(static function (Application $app): TransactionGroupRepositoryInterface {
            /** @var TransactionGroupRepositoryInterface $repository */
            $repository = app(TransactionGroupRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });
    }

    /**
     * Register repository.
     */
    private function registerRepository(): void
    {
        $this->app->bind(static function (Application $app): JournalRepositoryInterface {
            /** @var JournalRepositoryInterface $repository */
            $repository = app(JournalRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // also bind new API repository
        $this->app->bind(static function (Application $app): JournalAPIRepositoryInterface {
            /** @var JournalAPIRepositoryInterface $repository */
            $repository = app(JournalAPIRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // also bind new CLI repository
        $this->app->bind(static function (Application $app): JournalCLIRepositoryInterface {
            /** @var JournalCLIRepositoryInterface $repository */
            $repository = app(JournalCLIRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });
    }
}
